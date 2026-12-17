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

/*
 * Confirming a code turns the second factor on. Without an enrolled secret
 * there is nothing to check the code against, so it must be refused before
 * the code is looked at.
 */

namespace SecondFactorEnrolmentTest;

require_once dirname(__DIR__, 4) . '/lib/auth.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', 'verify_2fa', __NAMESPACE__);

function __(string $text) : string {
	return $text;
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return ['id' => $params[0], 'username' => 'alice', 'realm' => 0, 'tfa_secret' => $GLOBALS['enrolment_secret']];
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	$GLOBALS['enrolment_writes'][] = $params;

	return true;
}

function auth_checkclear_lockout(string $username, int $realm) : void {
}

function auth_process_lockout_check(string $username, int $realm) : bool {
	return false;
}

function auth_process_lockout(string $username, int $realm) : void {
}

function auth_realm_token(int $realm) : string {
	return 'local';
}

function auth_throttle_attempt(string $action, string $account, string $realm, ?int $userId = null) : ?object {
	return null;
}

function auth_throttle_clear(string $action, string $account, string $realm, ?int $userId = null) : void {
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('enrolment_secret', 'enrolment_writes');
});

beforeEach(function () : void {
	$GLOBALS['enrolment_writes'] = [];
});

test('a code is refused for an account without an enrolled secret', function () : void {
	$GLOBALS['enrolment_secret'] = '';

	$code = (new \Sonata\GoogleAuthenticator\GoogleAuthenticator())->getCode('');

	expect(json_decode(verify_2fa(7, $code), true)['status'])->toBe(301)
		->and($GLOBALS['enrolment_writes'])->toBe([]);
});

test('a code for the enrolled secret turns the second factor on', function () : void {
	$GLOBALS['enrolment_secret'] = 'JBSWY3DPEHPK3PXP';

	$code = (new \Sonata\GoogleAuthenticator\GoogleAuthenticator())->getCode('JBSWY3DPEHPK3PXP');

	expect(json_decode(verify_2fa(7, $code), true)['status'])->toBe(200)
		->and($GLOBALS['enrolment_writes'])->toBe([['on', 7]]);
});

afterEach(function () : void {
	$this->restoreGlobals();
});
