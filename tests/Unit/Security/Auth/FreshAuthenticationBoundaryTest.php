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

declare(strict_types = 1);

namespace Cacti\Auth;

// Freeze the provider and server clocks independently, including the exact
// second a proof expires. Other auth tests keep the system clock.
function time() : int {
	return $GLOBALS['fresh_auth_test_now'] ?? \time();
}

beforeEach(function () {
	$this->session = $_SESSION ?? null;

	$_SESSION                       = [SESS_USER_ID => '1'];
	$GLOBALS['fresh_auth_test_now'] = 1_800_000_000;
});

afterEach(function () {
	unset($GLOBALS['fresh_auth_test_now']);

	if ($this->session === null) {
		unset($_SESSION);
	} else {
		$_SESSION = $this->session;
	}
});

test('a proof expires five minutes after authentication even without another login', function () {
	FreshAuthentication::record(1, time());
	$GLOBALS['fresh_auth_test_now'] += 299;
	expect(FreshAuthentication::isFresh(1))->toBeTrue();

	$GLOBALS['fresh_auth_test_now']++;
	expect(FreshAuthentication::isFresh(1))->toBeFalse();
});

test('invalid evidence cannot replace a fresh proof', function () {
	FreshAuthentication::record(1, time() - 1);
	FreshAuthentication::record(0, time());
	FreshAuthentication::record(2, time() - 300);
	FreshAuthentication::record(3, time() + FreshAuthentication::CLOCK_SKEW + 1);

	expect($_SESSION['sess_fresh_auth'])->toBe(['user' => 1, 'time' => time() - 1])
		->and(FreshAuthentication::isFresh(1))->toBeTrue();
});

test('a sign-in stamped by a provider whose clock is ahead counts from now', function (int $ahead) {
	FreshAuthentication::record(1, time() + $ahead);
	expect($_SESSION['sess_fresh_auth'])->toBe(['user' => 1, 'time' => time()])
		->and(FreshAuthentication::isFresh(1))->toBeTrue();

	$GLOBALS['fresh_auth_test_now'] += FreshAuthentication::WINDOW;
	expect(FreshAuthentication::isFresh(1))->toBeFalse();
})->with([1, FreshAuthentication::CLOCK_SKEW]);

test('session data of another shape is refused instead of ending the request', function (mixed $stored) {
	$_SESSION['sess_fresh_auth']    = $stored;
	$_SESSION['sess_mfa_challenge'] = $stored;

	expect(FreshAuthentication::isFresh(1))->toBeFalse()
		->and(FreshAuthentication::complete('a', 1, 1001, time()))->toBeFalse();
})->with(['text' => ['text'], 'list' => [['a']], 'numeric id' => [['id' => 5, 'user' => 1]]]);

test('a matching challenge whose other fields have another shape is refused', function (array $fields) {
	$_SESSION['sess_mfa_challenge'] = ['id' => 'a'] + $fields;

	expect(FreshAuthentication::complete('a', 1, 1001, time()))->toBeFalse()
		->and($_SESSION)->not->toHaveKey('sess_fresh_auth')
		->and($_SESSION)->not->toHaveKey('sess_mfa_challenge');
})->with([
	'missing start' => [['user' => 1, 'realm' => 1001]],
	'text start'    => [['user' => 1, 'realm' => 1001, 'start' => '1800000000']],
	'float start'   => [['user' => 1, 'realm' => 1001, 'start' => 1_800_000_000.0]],
	'list start'    => [['user' => 1, 'realm' => 1001, 'start' => [1_800_000_000]]],
	'missing user'  => [['realm' => 1001, 'start' => 1_800_000_000]],
	'text user'     => [['user' => '1', 'realm' => 1001, 'start' => 1_800_000_000]],
	'missing realm' => [['user' => 1, 'start' => 1_800_000_000]],
	'text realm'    => [['user' => 1, 'realm' => '1001', 'start' => 1_800_000_000]],
]);

test('a proof whose time has another shape is refused', function (mixed $time) {
	$_SESSION['sess_fresh_auth'] = ['user' => 1, 'time' => $time];

	expect(FreshAuthentication::isFresh(1))->toBeFalse();
})->with(['text' => ['1800000000'], 'float' => [1_800_000_000.0], 'list' => [[1_800_000_000]], 'null' => [null]]);

test('a partial or anonymous session proof cannot authorize an account', function () {
	$_SESSION['sess_fresh_auth'] = ['user' => 0, 'time' => time()];
	expect(FreshAuthentication::isFresh(0))->toBeFalse();

	$_SESSION['sess_fresh_auth'] = ['user' => '1', 'time' => time()];
	expect(FreshAuthentication::isFresh(1))->toBeFalse();

	$_SESSION['sess_fresh_auth'] = ['time' => time()];
	expect(FreshAuthentication::isFresh(1))->toBeFalse()
		->and(FreshAuthentication::isFresh(0))->toBeFalse();

	$_SESSION['sess_fresh_auth'] = ['user' => 1];
	expect(FreshAuthentication::isFresh(1))->toBeFalse();
});

test('a clock reset cannot turn a missing timestamp into fresh evidence', function () {
	$GLOBALS['fresh_auth_test_now'] = 1;
	$_SESSION['sess_fresh_auth']    = ['user' => 1];
	expect(FreshAuthentication::isFresh(1))->toBeFalse();

	FreshAuthentication::record(1, 0);
	expect($_SESSION['sess_fresh_auth'])->not->toHaveKey('time');

	FreshAuthentication::record(1, 1);
	expect(FreshAuthentication::isFresh(1))->toBeTrue();
});

test('server confirmation requires both a positive session id and a nonempty identity', function () {
	expect(FreshAuthentication::confirmServerAuthenticated(1, '', ''))->toBeFalse();

	$_SESSION[SESS_USER_ID] = '0';
	expect(FreshAuthentication::confirmServerAuthenticated(0, 'alice', 'alice'))->toBeFalse()
		->and($_SESSION)->not->toHaveKey('sess_fresh_auth');

	unset($_SESSION[SESS_USER_ID]);
	expect(FreshAuthentication::confirmServerAuthenticated(1, 'alice', 'alice'))->toBeFalse()
		->and(FreshAuthentication::confirmServerAuthenticated(0, 'alice', 'alice'))->toBeFalse()
		->and($_SESSION)->not->toHaveKey('sess_fresh_auth');

	$_SESSION[SESS_USER_ID] = '1';
	expect(FreshAuthentication::confirmServerAuthenticated(1, 'alice', 'alice'))->toBeTrue()
		->and(FreshAuthentication::isFresh(1))->toBeTrue();
});

test('a missing code is denied cleanly even with a damaged authenticator secret', function () {
	// A padding-only Base32 value cannot be decoded. An empty submission
	// must still produce a normal denial without a decoder warning.
	$warnings = [];
	set_error_handler(function (int $level, string $message) use (&$warnings) : bool {
		$warnings[] = $message;

		return true;
	}, E_WARNING);

	try {
		$allowed = FreshAuthentication::confirmServerAuthenticated(1, 'alice', 'alice', '====');
	} finally {
		restore_error_handler();
	}

	expect($allowed)->toBeFalse()
		->and($warnings)->toBe([])
		->and(FreshAuthentication::isFresh(1))->toBeFalse();
});

test('a challenge invalidates prior proof and cannot follow a session change', function () {
	FreshAuthentication::record(1, time());
	$id = FreshAuthentication::begin(1, 1001);

	expect($id)->toMatch('/^[0-9a-f]{32}$/D')
		->and(FreshAuthentication::isFresh(1))->toBeFalse();

	unset($_SESSION[SESS_USER_ID]);
	expect(FreshAuthentication::complete($id, 1, 1001, time()))->toBeFalse()
		->and($_SESSION)->not->toHaveKey('sess_mfa_challenge')
		->and(FreshAuthentication::isFresh(1))->toBeFalse();
});

test('a signed out session cannot complete a challenge for an invalid account', function () {
	$id = FreshAuthentication::begin(-1, 1001);
	unset($_SESSION[SESS_USER_ID]);

	expect(FreshAuthentication::complete($id, -1, 1001, time()))->toBeFalse()
		->and($_SESSION)->not->toHaveKey('sess_fresh_auth');
});

test('provider skew is measured from the start and completion of a live challenge', function (int $elapsed, int $offset, ?int $recorded) {
	$start = time();
	$id    = FreshAuthentication::begin(1, 1001);
	$GLOBALS['fresh_auth_test_now'] += $elapsed;

	expect(FreshAuthentication::complete($id, 1, 1001, $start + $offset))->toBe($recorded !== null)
		->and($_SESSION['sess_fresh_auth']['time'] ?? null)->toBe($recorded === null ? null : $start + $recorded)
		->and(FreshAuthentication::isFresh(1))->toBe($recorded !== null);
})->with([
	'one minute behind'     => [10, -60, 0],
	'too early'             => [10, -61, null],
	'one minute ahead'      => [10, 70, 10],
	'too late'              => [10, 71, null],
	'last live second'      => [299, 25, 25],
	'expired challenge'     => [300, 300, null],
]);
