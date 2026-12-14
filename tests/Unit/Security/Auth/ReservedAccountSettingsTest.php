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
 * Neither the primary admin nor the signed in administrator can be chosen as
 * the Guest User or User Template, since the template account is disabled on
 * save. tests/fixtures/Core/ReservedAccountSettingsProbe.php runs the
 * unchanged code in its own process for signed in user 5.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function reserved_account_probe(array $scenario) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/ReservedAccountSettingsProbe.php', array(json_encode($scenario)));
}

test('the default primary admin is left out of the Guest User and User Template lists', function () {
	expect(reserved_account_probe(array('mode' => 'list', 'admin_user' => ''))['excluded'])->toBe('1, 5')
		->and(reserved_account_probe(array('mode' => 'list', 'admin_user' => '3'))['excluded'])->toBe('3, 5');
});

test('the primary admin or the signed in user cannot be saved as the Guest User or User Template', function () {
	$admin = reserved_account_probe(array('mode' => 'save', 'request' => array('guest_user' => '0', 'user_template' => '1')));
	$self  = reserved_account_probe(array('mode' => 'save', 'request' => array('guest_user' => '5', 'user_template' => '0')));
	$other = reserved_account_probe(array('mode' => 'save', 'request' => array('guest_user' => '3', 'user_template' => '4')));
	$moved = reserved_account_probe(array('mode' => 'save', 'request' => array('admin_user' => '4', 'guest_user' => '0', 'user_template' => '4')));

	expect($admin['errors'])->toBe(array('user_template'))
		->and($moved['errors'])->toBe(array('user_template'))
		->and($admin['queries'])->toBe(array(array('REPLACE INTO settings (name, value) VALUES (?, ?)', array('guest_user', '0'))))
		->and($self['errors'])->toBe(array('guest_user'))
		->and($other['errors'])->toBe(array())
		->and($other['queries'])->toBe(array(
			array('REPLACE INTO settings (name, value) VALUES (?, ?)', array('guest_user', '3')),
			array('REPLACE INTO settings (name, value) VALUES (?, ?)', array('user_template', '4')),
			array('UPDATE user_auth SET enabled="" WHERE id = ?', array('4')),
		));
});
