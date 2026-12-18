<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

use Cacti\Csrf\Base64Url;
use Cacti\Csrf\Clock;
use Cacti\Csrf\CsrfException;
use Cacti\Csrf\InvalidTokenLifetime;
use Cacti\Csrf\SessionSecretStore;
use Cacti\Csrf\SystemClock;
use Cacti\Csrf\TokenFormat;
use Cacti\Csrf\TokenManager;

require_once CACTI_PATH_LIBRARY . '/csrf.php';

mutates(TokenManager::class, TokenFormat::class, SystemClock::class, InvalidTokenLifetime::class);

/**
 * A clock the test moves by hand.
 */
function csrf_test_clock(int $now = 1_000_000) : Clock {
	return new class($now) implements Clock {
		public function __construct(public int $now) {
		}

		public function now() : int {
			return $this->now;
		}
	};
}

function csrf_test_manager(?Clock $clock = null, ?int $maxAge = null) : TokenManager {
	return new TokenManager(new SessionSecretStore(), $maxAge, $clock ?? csrf_test_clock());
}

/**
 * Unmask a native token back to its issue time and MAC.
 *
 * @return array{0: int, 1: string}
 */
function csrf_test_unmask(string $token) : array {
	$bytes  = Base64Url::decode(substr($token, 4));
	$half   = intdiv(strlen($bytes), 2);
	$plain  = substr($bytes, 0, $half) ^ substr($bytes, $half);

	return [unpack('J', substr($plain, 0, 8))[1], substr($plain, 8)];
}

/**
 * Render a token in the layout the previous implementation put into pages:
 * a hex filler, a random key, and the stored session value XORed with that
 * key repeated to its length, the last two base64url encoded.
 */
function csrf_test_pre_upgrade_token(string $stored, string $filler = '3f9a') : string {
	$key = random_bytes(32);
	$pad = substr(str_repeat($key, intdiv(strlen($stored), strlen($key)) + 1), 0, strlen($stored));

	return $filler . '.' . Base64Url::encode($key) . '.' . Base64Url::encode($stored ^ $pad);
}

beforeEach(function () {
	$_SESSION = [];
});

test('an issued token is a versioned URL-safe string', function () {
	$token = csrf_test_manager()->issue('cacti');

	expect($token)->toStartWith('ct1.')
		->and(strlen($token))->toBe(4 + 107)
		->and($token)->toMatch('/^ct1\.[A-Za-z0-9_-]+$/')
		->and(rawurlencode($token))->toBe($token);
});

test('an issued token validates for the same intent and session', function () {
	$manager = csrf_test_manager();

	expect($manager->isValid('cacti', $manager->issue('cacti')))->toBeTrue();
});

test('every render is masked differently but carries the same signed payload', function () {
	$manager = csrf_test_manager();
	$first   = $manager->issue('cacti');
	$second  = $manager->issue('cacti');

	expect($first)->not->toBe($second)
		->and($manager->isValid('cacti', $first))->toBeTrue()
		->and($manager->isValid('cacti', $second))->toBeTrue()
		->and(csrf_test_unmask($first))->toBe(csrf_test_unmask($second));
});

test('the signed payload never appears unmasked in a rendered token', function () {
	$manager = csrf_test_manager();
	$token   = $manager->issue('cacti');

	[, $mac] = csrf_test_unmask($token);

	expect(str_contains(Base64Url::decode(substr($token, 4)), $mac))->toBeFalse()
		->and(str_contains($token, Base64Url::encode($mac)))->toBeFalse();
});

test('the payload is bound to its issue time', function () {
	$clock   = csrf_test_clock(1_234_567);
	$manager = csrf_test_manager($clock);

	[$issued] = csrf_test_unmask($manager->issue('cacti'));

	expect($issued)->toBe(1_234_567);
});

test('a token is not valid for another intent', function () {
	$manager = csrf_test_manager();

	expect($manager->isValid('other', $manager->issue('cacti')))->toBeFalse();
});

test('a token from another session is not valid', function () {
	$token = csrf_test_manager()->issue('cacti');

	$_SESSION = [];

	$other = csrf_test_manager();
	$other->issue('cacti');

	expect($other->isValid('cacti', $token))->toBeFalse();
});

test('validation without a session secret fails and creates nothing', function () {
	$token = csrf_test_manager()->issue('cacti');

	$_SESSION = [];

	expect(csrf_test_manager()->isValid('cacti', $token))->toBeFalse()
		->and($_SESSION)->toBe([]);
});

test('rotation invalidates every token issued before it', function () {
	$manager = csrf_test_manager();
	$before  = $manager->issue('cacti');

	$manager->rotate();

	$after = $manager->issue('cacti');

	expect($manager->isValid('cacti', $before))->toBeFalse()
		->and($manager->isValid('cacti', $after))->toBeTrue();
});

test('without a maximum age a token stays valid for the life of the session', function () {
	$clock   = csrf_test_clock();
	$manager = csrf_test_manager($clock);
	$token   = $manager->issue('cacti');

	expect($manager->maxAge())->toBeNull();

	$clock->now += 7200;
	expect($manager->isValid('cacti', $token))->toBeTrue();

	$clock->now += TokenManager::MAX_AGE_LIMIT;
	expect($manager->isValid('cacti', $token))->toBeTrue();
});

test('a long-lived AJAX tab keeps working with the token it loaded long ago', function () {
	// A tab that navigates only by AJAX never re-renders csrfMagicToken.
	$clock   = csrf_test_clock();
	$manager = csrf_test_manager($clock);
	$loaded  = $manager->issue('cacti');

	// Other pages of the same session keep issuing fresh tokens meanwhile.
	for ($day = 0; $day < 30; $day++) {
		$clock->now += 86400;
		$manager->issue('cacti');
	}

	expect($manager->isValid('cacti', $loaded))->toBeTrue();
});

test('a configured maximum age is honoured', function () {
	$clock   = csrf_test_clock();
	$manager = csrf_test_manager($clock, 60);
	$token   = $manager->issue('cacti');

	expect($manager->maxAge())->toBe(60);

	$clock->now += 59;
	expect($manager->isValid('cacti', $token))->toBeTrue();

	$clock->now += 1;
	expect($manager->isValid('cacti', $token))->toBeFalse();
});

test('a token issued slightly ahead of this server clock is accepted', function () {
	$clock   = csrf_test_clock();
	$manager = csrf_test_manager($clock);
	$token   = $manager->issue('cacti');

	$clock->now -= 60;
	expect($manager->isValid('cacti', $token))->toBeTrue();

	$clock->now -= 1;
	expect($manager->isValid('cacti', $token))->toBeFalse();
});

test('a maximum age outside one second to one week is refused', function (int $maxAge) {
	expect(fn () => csrf_test_manager(null, $maxAge))
		->toThrow(InvalidTokenLifetime::class, 'between one second and one week');

	try {
		csrf_test_manager(null, $maxAge);
	} catch (InvalidTokenLifetime $error) {
		expect($error)->toBeInstanceOf(CsrfException::class)
			->and($error)->toBeInstanceOf(InvalidArgumentException::class);
	}
})->with([0, -1, 604801, PHP_INT_MAX]);

test('the shortest and longest maximum ages expire at the configured second', function (int $seconds) {
	$clock   = csrf_test_clock();
	$manager = csrf_test_manager($clock, $seconds);
	$token   = $manager->issue('cacti');

	$clock->now += $seconds - 1;
	expect($manager->maxAge())->toBe($seconds)
		->and($manager->isValid('cacti', $token))->toBeTrue();

	$clock->now++;
	expect($manager->isValid('cacti', $token))->toBeFalse();
})->with([1, 604800]);

test('the system clock reports the current time', function () {
	$before = time();
	$now    = (new SystemClock())->now();

	expect($now)->toBeGreaterThanOrEqual($before)
		->and($now)->toBeLessThanOrEqual(time());
});

test('the default clock is the system clock', function () {
	$manager = new TokenManager(new SessionSecretStore());
	$token   = $manager->issue('cacti');

	[$issued] = csrf_test_unmask($token);

	expect(abs($issued - time()))->toBeLessThanOrEqual(1)
		->and($manager->maxAge())->toBeNull()
		->and($manager->isValid('cacti', $token))->toBeTrue();
});

test('altered and malformed native tokens are rejected', function (Closure $alter) {
	$manager = csrf_test_manager();
	$token   = $manager->issue('cacti');

	expect($manager->isValid('cacti', $alter($token)))->toBeFalse();
})->with([
	'empty'            => [fn (string $t) => ''],
	'prefix only'      => [fn (string $t) => 'ct1.'],
	'other version'    => [fn (string $t) => 'ct2.' . substr($t, 4)],
	'extra segment'    => [fn (string $t) => $t . '.AAAA'],
	'one byte short'   => [fn (string $t) => 'ct1.' . Base64Url::encode(substr(Base64Url::decode(substr($t, 4)), 0, -1))],
	'one byte long'    => [fn (string $t) => 'ct1.' . Base64Url::encode(Base64Url::decode(substr($t, 4)) . 'A')],
	'not base64url'    => [fn (string $t) => substr($t, 0, -1) . '+'],
	'last bit flipped' => [fn (string $t) => 'ct1.' . Base64Url::encode(substr_replace(Base64Url::decode(substr($t, 4)), chr(ord(substr(Base64Url::decode(substr($t, 4)), -1)) ^ 1), -1))],
	'time flipped'     => [fn (string $t) => 'ct1.' . Base64Url::encode(substr_replace(Base64Url::decode(substr($t, 4)), chr(ord(substr(Base64Url::decode(substr($t, 4)), 47, 1)) ^ 1), 47, 1))],
	'reversed'         => [fn (string $t) => strrev($t)],
]);

test('a token with a forged issue time and no valid MAC is rejected', function () {
	$manager = csrf_test_manager();
	$manager->issue('cacti');

	$plain = pack('J', 1_000_000) . str_repeat("\0", 32);
	$mask  = str_repeat("\0", 40);

	expect($manager->isValid('cacti', 'ct1.' . Base64Url::encode($mask . ($plain ^ $mask))))->toBeFalse();
});

test('format detection recognises each token generation', function () {
	expect(TokenFormat::detect('ct1.' . str_repeat('A', 107)))->toBe(TokenFormat::Native)
		->and(TokenFormat::detect('ct1.AAAA.BBBB'))->toBe(TokenFormat::Unknown)
		->and(TokenFormat::detect('sid:abc,123'))->toBe(TokenFormat::CsrfMagic)
		->and(TokenFormat::detect('3f.AAAA.BBBB'))->toBe(TokenFormat::PreUpgrade)
		->and(TokenFormat::detect('.AAAA.BBBB'))->toBe(TokenFormat::PreUpgrade)
		->and(TokenFormat::detect('3g.AAAA.BBBB'))->toBe(TokenFormat::Unknown)
		->and(TokenFormat::detect('3F.AAAA.BBBB'))->toBe(TokenFormat::Unknown)
		->and(TokenFormat::detect('AAAA.BBBB'))->toBe(TokenFormat::Unknown)
		->and(TokenFormat::detect('3f.AAAA.BBBB.CCCC'))->toBe(TokenFormat::Unknown)
		->and(TokenFormat::detect(''))->toBe(TokenFormat::Unknown)
		->and(TokenFormat::detect('not-a-token'))->toBe(TokenFormat::Unknown);
});

/*
 * Captured from the previous implementation before it was removed: the value
 * it kept in $_SESSION['_csrf']['cacti'] and two tokens it rendered into one
 * page for that value.  An open page holds exactly these strings.
 */
const CSRF_TEST_CAPTURED_STORED = 'AEXyxw4I0mea587gJxpo6xQq8Gf5by7a9FncKvRDLCs';
const CSRF_TEST_CAPTURED_TOKENS = [
	'457.IvDW6QvALinnbSa5LP6SZVhkhxO9u5-gtYKf3zt0D7k.Y7WOkHO3GmDXAEPYGcalAhIc93yLw87RjcX56lkNONgbtriKQLZ8basuVQ',
	'e8f2d84492f85a158dd77f0ee57a.m8fvmDoXC4pODLjr6evQ7L7NJHlmZPSEAgq4mkeluCA.2oK34UJgP8N-Yd2K3NPni_S1VBZQHKX1Ok3eryXcj0GigYH7cWFZzgJPyw',
];

test('tokens rendered before the upgrade validate during the window', function () {
	$_SESSION[SessionSecretStore::PRE_UPGRADE_KEY] = ['cacti' => CSRF_TEST_CAPTURED_STORED];

	$manager = csrf_test_manager();

	foreach (CSRF_TEST_CAPTURED_TOKENS as $token) {
		expect($manager->isValid('cacti', $token))->toBeTrue();
	}

	expect($manager->isValid('cacti', csrf_test_pre_upgrade_token(CSRF_TEST_CAPTURED_STORED, '')))->toBeTrue()
		->and($manager->isValid('other', CSRF_TEST_CAPTURED_TOKENS[0]))->toBeFalse();
});

test('a pre-upgrade token for a different stored value is rejected', function () {
	$_SESSION[SessionSecretStore::PRE_UPGRADE_KEY] = ['cacti' => strrev(CSRF_TEST_CAPTURED_STORED)];

	$manager = csrf_test_manager();

	expect($manager->isValid('cacti', CSRF_TEST_CAPTURED_TOKENS[0]))->toBeFalse()
		->and($manager->isValid('cacti', csrf_test_pre_upgrade_token(CSRF_TEST_CAPTURED_STORED . 'x')))->toBeFalse()
		->and($manager->isValid('cacti', csrf_test_pre_upgrade_token(substr(CSRF_TEST_CAPTURED_STORED, 1))))->toBeFalse();
});

test('a pre-upgrade token is rejected when the session never held one', function () {
	expect(csrf_test_manager()->isValid('cacti', CSRF_TEST_CAPTURED_TOKENS[0]))->toBeFalse();
});

test('malformed pre-upgrade tokens are rejected', function (string $token) {
	$_SESSION[SessionSecretStore::PRE_UPGRADE_KEY] = ['cacti' => CSRF_TEST_CAPTURED_STORED];

	expect(csrf_test_manager()->isValid('cacti', $token))->toBeFalse();
})->with([
	'empty key'      => ['3f..AEXyxw4I0mea587gJxpo6xQq8Gf5by7a9FncKvRDLCs'],
	'empty value'    => ['3f.IvDW6QvALinnbSa5LP6SZVhkhxO9u5-gtYKf3zt0D7k.'],
	'bad key text'   => ['3f.+AAA.Y7WOkHO3GmDXAEPYGcalAhIc93yLw87RjcX56lkNONgbtriKQLZ8basuVQ'],
	'bad value text' => ['3f.IvDW6QvALinnbSa5LP6SZVhkhxO9u5-gtYKf3zt0D7k.+AAA'],
]);

test('the pre-upgrade window opens on the first token of the session and then closes', function () {
	$_SESSION[SessionSecretStore::PRE_UPGRADE_KEY] = ['cacti' => CSRF_TEST_CAPTURED_STORED];

	$clock   = csrf_test_clock();
	$manager = csrf_test_manager($clock);

	// rendering the first page after the upgrade starts the window
	$manager->issue('cacti');

	$clock->now += TokenManager::UPGRADE_WINDOW - 1;
	expect($manager->isValid('cacti', CSRF_TEST_CAPTURED_TOKENS[1]))->toBeTrue();

	$clock->now += 1;
	expect($manager->isValid('cacti', CSRF_TEST_CAPTURED_TOKENS[1]))->toBeFalse()
		->and($_SESSION)->not->toHaveKey(SessionSecretStore::PRE_UPGRADE_KEY);
});

test('the pre-upgrade window lasts two hours whatever the maximum age', function () {
	$_SESSION[SessionSecretStore::PRE_UPGRADE_KEY] = ['cacti' => CSRF_TEST_CAPTURED_STORED];

	$clock   = csrf_test_clock();
	$manager = csrf_test_manager($clock, 60);
	$manager->issue('cacti');

	$clock->now += 7199;
	expect($manager->isValid('cacti', CSRF_TEST_CAPTURED_TOKENS[0]))->toBeTrue();

	$clock->now += 1;
	expect($manager->isValid('cacti', CSRF_TEST_CAPTURED_TOKENS[0]))->toBeFalse();
});

test('rotation also ends the pre-upgrade window', function () {
	$_SESSION[SessionSecretStore::PRE_UPGRADE_KEY] = ['cacti' => CSRF_TEST_CAPTURED_STORED];

	$manager = csrf_test_manager();
	$manager->rotate();

	expect($manager->isValid('cacti', CSRF_TEST_CAPTURED_TOKENS[0]))->toBeFalse();
});

test('csrf-magic tokens are not handled by the token manager', function () {
	$manager = csrf_test_manager();
	$manager->issue('cacti');

	expect($manager->isValid('cacti', 'sid:' . str_repeat('a', 40) . ',' . time()))->toBeFalse();
});

test('the payload signs the intent and issue time with the session secret', function () {
	$clock   = csrf_test_clock(1_700_000_000);
	$manager = csrf_test_manager($clock);
	$token   = $manager->issue('cacti');
	$secret  = (new SessionSecretStore())->existingSecret();

	[$issued, $mac] = csrf_test_unmask($token);

	expect($issued)->toBe(1_700_000_000)
		->and($mac)->toBe(hash_hmac('sha256', "cacti\0" . pack('J', 1_700_000_000), $secret, true));
});

test('the documented defaults hold', function () {
	expect(TokenManager::UPGRADE_WINDOW)->toBe(7200)
		->and(TokenManager::CLOCK_SKEW)->toBe(60)
		->and(TokenManager::MAX_AGE_LIMIT)->toBe(604800)
		->and(TokenManager::VERSION)->toBe('ct1');
});
