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
 * A page can give up the user of its session without destroying the session:
 * the Change Password page does before it sends the browser to sign out, and
 * so does a request of a disabled account or of a session ended by Logout
 * Everywhere.  With database sessions a session without a user has no row,
 * so the row it had must go, or the next request reads the signed-in data
 * back and is sent away again, without end.  The probe runs real PHP
 * sessions through the unchanged handlers of include/session.php.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

beforeAll(function () {
	$GLOBALS['session_signed_out_row'] = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/SessionSignedOutRowProbe.php');
});

test('a session that gave up its user has no row and its next request has no user', function (string $scenario) {
	$report = $GLOBALS['session_signed_out_row'][$scenario];

	expect($report['row'])->toBeFalse()
		->and($report['resumes_as'])->toBe(0)
		->and($report['rows'])->toBe(0)
		->and($report['statements'])->toContain('delete of the user');
})->with(array(
	'the forced password change of a new installation' => array('forced_change'),
	'a password change from the user menu'             => array('own_change'),
	'a user withdrawn during the request'              => array('user_withdrawn'),
));

test('a request that was still running when the password changed does not store the row again', function () {
	$report = $GLOBALS['session_signed_out_row']['held_request'];

	expect($report['row'])->toBeFalse()
		->and($report['resumes_as'])->toBe(0);
});

test('the row another user has stored under the same id since is kept', function () {
	$report = $GLOBALS['session_signed_out_row']['other_user'];

	expect($report['row_user'])->toBe(9)
		->and($report['resumes_as'])->toBe(9);
});

test('another session of the same user keeps its row', function () {
	$report = $GLOBALS['session_signed_out_row']['other_session'];

	expect($report['row_user'])->toBe(7)
		->and($report['resumes_as'])->toBe(7)
		->and($report['rows'])->toBe(1);
});

test('a session that moves to a new id keeps its user there', function (string $scenario) {
	$report = $GLOBALS['session_signed_out_row'][$scenario];

	expect($report['new_id'])->toBeTrue()
		->and($report['old'])->toBeFalse()
		->and($report['row_user'])->toBe(7)
		->and($report['resumes_as'])->toBe(7)
		->and($report['statements'])->not->toContain('delete of the user');
})->with(array(
	'sign-in'                                 => array('sign_in'),
	'a refused form token while signed in'    => array('refused_token'),
));

test('a signed-in session that keeps its user is updated in place', function () {
	$report = $GLOBALS['session_signed_out_row']['signed_in'];

	expect($report['row_user'])->toBe(7)
		->and($report['transactions'])->toBe(2)
		->and($report['statements'])->not->toContain('delete of the user');
});

test('a session that never had a user stores no row and removes none', function () {
	$report = $GLOBALS['session_signed_out_row']['anonymous'];

	expect($report['row'])->toBeFalse()
		->and($report['statements'])->toBe(array());
});
