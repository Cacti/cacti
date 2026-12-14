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
 * The change password form checks the current password before it checks the
 * new one, so the history check cannot be used to confirm a guess of the
 * current or a previous password. tests/fixtures/Core/ChangePasswordOrderProbe.php
 * runs the unchanged block in its own process.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function change_password_order_probe(string $current, string $new) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/ChangePasswordOrderProbe.php', array(json_encode(array(
		'current_password' => $current,
		'password'         => $new,
		'password_confirm' => $new,
	))));
}

test('a wrong current password is refused before the new password is checked', function () {
	$wrong = array('error' => 'Your current password is not correct. Please try again.', 'location' => '', 'revoked' => array());

	expect(change_password_order_probe('guess', 'Current-Passw0rd'))->toBe($wrong)
		->and(change_password_order_probe('guess', 'Previous-Passw0rd'))->toBe($wrong)
		->and(change_password_order_probe('guess', 'short'))->toBe($wrong);
});

test('the right current password reaches the new password checks', function () {
	expect(change_password_order_probe('Current-Passw0rd', 'Previous-Passw0rd'))
		->toBe(array('error' => 'You cannot use a previously entered password!', 'location' => '', 'revoked' => array()))
		->and(change_password_order_probe('Current-Passw0rd', 'Brand-New-Passw0rd'))
		->toBe(array('error' => '', 'location' => 'Location: logout.php', 'revoked' => array(5)));
});
