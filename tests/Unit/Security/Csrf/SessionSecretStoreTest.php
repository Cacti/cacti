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
use Cacti\Csrf\SessionSecretStore;

require_once CACTI_PATH_LIBRARY . '/csrf.php';

mutates(SessionSecretStore::class);

beforeEach(function () {
	$_SESSION = [];
	unset($_SERVER['HTTPS']);
});

afterEach(function () {
	unset($_SERVER['HTTPS']);
});

test('the first request mints a 32 byte secret and keeps it in the session', function () {
	$store  = new SessionSecretStore();
	$secret = $store->secret();

	expect(strlen($secret))->toBe(32)
		->and($_SESSION[SessionSecretStore::SECRET_KEY])->toBe(Base64Url::encode($secret))
		->and($store->secret())->toBe($secret)
		->and((new SessionSecretStore())->existingSecret())->toBe($secret);
});

test('reading an absent secret does not create one', function () {
	expect((new SessionSecretStore())->existingSecret())->toBeNull()
		->and($_SESSION)->toBe([]);
});

test('a stored value that is not a 32 byte secret is ignored and replaced', function (mixed $stored) {
	$_SESSION[SessionSecretStore::SECRET_KEY] = $stored;

	$store = new SessionSecretStore();

	expect($store->existingSecret())->toBeNull();

	$secret = $store->secret();

	expect(strlen($secret))->toBe(32)
		->and($_SESSION[SessionSecretStore::SECRET_KEY])->toBe(Base64Url::encode($secret));
})->with([
	'short'        => [rtrim(strtr(base64_encode(str_repeat('a', 31)), '+/', '-_'), '=')],
	'long'         => [rtrim(strtr(base64_encode(str_repeat('a', 33)), '+/', '-_'), '=')],
	'not encoded'  => ['!!!!'],
	'not a string' => [[1, 2, 3]],
]);

test('two sessions get different secrets', function () {
	$first = (new SessionSecretStore())->secret();

	$_SESSION = [];

	expect((new SessionSecretStore())->secret())->not->toBe($first);
});

test('rotation replaces the secret and ends the pre-upgrade window', function () {
	$store = new SessionSecretStore();
	$old   = $store->secret();

	$_SESSION[SessionSecretStore::PRE_UPGRADE_KEY] = ['cacti' => 'previous-value'];
	$store->preUpgradeValue('cacti', 1000, 7200);

	$store->rotate();

	expect($store->existingSecret())->not->toBeNull()
		->and($store->existingSecret())->not->toBe($old)
		->and($_SESSION)->not->toHaveKey(SessionSecretStore::PRE_UPGRADE_KEY)
		->and($_SESSION)->not->toHaveKey(SessionSecretStore::UPGRADE_UNTIL_KEY);
});

test('a session without a pre-upgrade token has nothing to accept', function () {
	$store = new SessionSecretStore();

	expect($store->preUpgradeValue('cacti', 1000, 7200))->toBeNull()
		->and($_SESSION)->toBe([]);
});

test('the pre-upgrade window opens on first use and closes after the lifetime', function () {
	$_SESSION[SessionSecretStore::PRE_UPGRADE_KEY] = ['cacti' => 'previous-value', 'other' => 'x'];

	$store = new SessionSecretStore();

	expect($store->preUpgradeValue('cacti', 1000, 7200))->toBe('previous-value')
		->and($_SESSION[SessionSecretStore::UPGRADE_UNTIL_KEY])->toBe(8200)
		->and($store->preUpgradeValue('cacti', 8199, 7200))->toBe('previous-value')
		->and($store->preUpgradeValue('other', 8199, 7200))->toBe('x')
		// a later call must not push the deadline out
		->and($_SESSION[SessionSecretStore::UPGRADE_UNTIL_KEY])->toBe(8200)
		->and($store->preUpgradeValue('cacti', 8200, 7200))->toBeNull()
		->and($_SESSION)->not->toHaveKey(SessionSecretStore::PRE_UPGRADE_KEY)
		->and($_SESSION)->not->toHaveKey(SessionSecretStore::UPGRADE_UNTIL_KEY);
});

test('a pre-upgrade entry for another intent is not used', function () {
	$_SESSION[SessionSecretStore::PRE_UPGRADE_KEY] = ['other' => 'previous-value'];

	expect((new SessionSecretStore())->preUpgradeValue('cacti', 1000, 7200))->toBeNull();
});

test('a request over HTTPS reads the entry the replaced implementation kept for HTTPS', function (mixed $https) {
	$_SERVER['HTTPS']                              = $https;
	$_SESSION[SessionSecretStore::PRE_UPGRADE_KEY] = ['cacti' => 'plain-value', 'https-cacti' => 'secure-value'];

	expect((new SessionSecretStore())->preUpgradeValue('cacti', 1000, 7200))->toBe('secure-value');
})->with([
	'on'        => ['on'],
	'uppercase' => ['ON'],
	'one'       => ['1'],
	// a server API may hand over a non-string, which strtolower() refuses
	'integer'   => [1],
]);

test('a request without HTTPS reads the unprefixed entry', function (?string $https) {
	if ($https !== null) {
		$_SERVER['HTTPS'] = $https;
	}

	$_SESSION[SessionSecretStore::PRE_UPGRADE_KEY] = ['cacti' => 'plain-value', 'https-cacti' => 'secure-value'];

	expect((new SessionSecretStore())->preUpgradeValue('cacti', 1000, 7200))->toBe('plain-value');
})->with([
	'unset'         => [null],
	'empty'         => [''],
	'zero'          => ['0'],
	'off'           => ['off'],
	'uppercase off' => ['OFF'],
]);

test('a session that only ever used HTTPS has no unprefixed entry to fall back on', function () {
	$_SESSION[SessionSecretStore::PRE_UPGRADE_KEY] = ['https-cacti' => 'secure-value'];

	$store = new SessionSecretStore();

	expect($store->preUpgradeValue('cacti', 1000, 7200))->toBeNull();

	$_SERVER['HTTPS'] = 'on';

	expect($store->preUpgradeValue('cacti', 1000, 7200))->toBe('secure-value');
});

test('a malformed pre-upgrade entry is not used', function (mixed $entry) {
	$_SESSION[SessionSecretStore::PRE_UPGRADE_KEY] = $entry;

	expect((new SessionSecretStore())->preUpgradeValue('cacti', 1000, 7200))->toBeNull();
})->with([
	'scalar'     => ['previous-value'],
	'non-string' => [['cacti' => 42]],
	'empty'      => [['cacti' => '']],
]);

test('a malformed window deadline closes the window', function (mixed $until) {
	$_SESSION[SessionSecretStore::PRE_UPGRADE_KEY]   = ['cacti' => 'previous-value'];
	$_SESSION[SessionSecretStore::UPGRADE_UNTIL_KEY] = $until;

	expect((new SessionSecretStore())->preUpgradeValue('cacti', 1000, 60))->toBeNull()
		->and($_SESSION)->not->toHaveKey(SessionSecretStore::PRE_UPGRADE_KEY)
		->and($_SESSION)->not->toHaveKey(SessionSecretStore::UPGRADE_UNTIL_KEY);
})->with([
	'numeric string' => ['999999'],
	'float'          => [1.0e30],
	'null'           => [null],
	'array'          => [[1]],
]);
