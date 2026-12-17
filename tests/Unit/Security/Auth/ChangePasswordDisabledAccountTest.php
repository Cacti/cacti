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
 * An account disabled while one of its sessions is still open cannot set a
 * new password from that session, whatever the password history setting.
 * tests/fixtures/Core/ChangePasswordDisabledProbe.php runs the unchanged page
 * in its own process.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function change_password_disabled_probe(string $enabled, string $history) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/ChangePasswordDisabledProbe.php', array($enabled, $history));
}

test('a disabled account is refused a password change', function (string $history) : void {
	expect(change_password_disabled_probe('', $history))
		->toBe(array('messages' => array('nopassword'), 'location' => '/cacti/graph_view.php', 'stored' => false));
})->with([
	'without history' => ['0'],
	'with history'    => ['3'],
]);

test('an enabled account still changes its password', function (string $history) : void {
	expect(change_password_disabled_probe('on', $history))
		->toBe(array('messages' => array('password_success'), 'location' => 'Location: logout.php', 'stored' => true));
})->with([
	'without history' => ['0'],
	'with history'    => ['3'],
]);
