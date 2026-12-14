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
 * The User Profile stores a Full Name and Email Address only as User
 * Management would, so an administrator can still save the user; it offers
 * Logout Everywhere whether or not Authentication Cookies are on; and it
 * works for a user without any graph view.
 * tests/fixtures/Core/ProfileAccountProbe.php runs the unchanged code.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function profile_account_probe(array $scenario) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/ProfileAccountProbe.php', array(json_encode($scenario)));
}

test('a profile field is stored only when User Management accepts it', function (string $name, string $value, int $status) {
	$result = profile_account_probe(array('mode' => 'update', 'name' => $name, 'value' => $value));

	expect($result['status'])->toBe($status)
		->and(count($result['queries']))->toBe($status == 200 ? 1 : 0);
})->with(array(
	'valid email'      => array('email_address', 'user@example.com', 200),
	'empty email'      => array('email_address', '', 200),
	'invalid email'    => array('email_address', 'bad@@x', 400),
	'too long email'   => array('email_address', str_repeat('a', 120) . '@example.com', 400),
	'full name'        => array('full_name', str_repeat("\u{e9}", 100), 200),
	'long full name'   => array('full_name', str_repeat('x', 101), 400),
	'control in name'  => array('full_name', "a\nb", 400),
));

test('saving the profile with an invalid field stores neither field and marks it', function () {
	$invalid = profile_account_probe(array('mode' => 'save', 'request' => array('tab' => 'general', 'full_name' => str_repeat('x', 200), 'email_address' => 'not-an-email')));
	$valid   = profile_account_probe(array('mode' => 'save', 'request' => array('tab' => 'general', 'full_name' => 'Viewer', 'email_address' => 'viewer@example.com')));

	expect($invalid['queries'])->toBe(array())
		->and($invalid['errors'])->toBe(array('full_name', 'email_address'))
		->and($invalid['messages'])->toBe(array(35, 3, 3))
		->and($valid['queries'])->toBe(array(array('UPDATE user_auth SET full_name = ?, email_address = ? WHERE id = ?', array('Viewer', 'viewer@example.com', 5))))
		->and($valid['messages'])->toBe(array(1));
});

test('Logout Everywhere is offered while Authentication Cookies are off', function () {
	expect(profile_account_probe(array('mode' => 'fields'))['result'])->toContain('logout_everywhere');
});

test('the profile of a user without any graph view offers no default view and raises no warning', function () {
	$none = profile_account_probe(array('mode' => 'views'));
	$tree = profile_account_probe(array('mode' => 'views', 'views' => array('show_tree')));

	expect($none['result'])->toBe(array('graph_views' => array(), 'default_view_mode' => false))
		->and($none['warnings'])->toBe(array())
		->and($tree['result'])->toBe(array('graph_views' => array(1 => 'Tree View'), 'default_view_mode' => true));
});
