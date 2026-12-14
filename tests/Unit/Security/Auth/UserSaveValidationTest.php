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
 * A user or group save that raises a validation error must not be stored.
 * tests/fixtures/Core/UserSaveValidationProbe.php runs the unchanged save
 * functions in their own process against fixture rows.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function user_save_probe(array $request, array $scenario = array()) : array {
	$scenario += array('page' => 'user', 'function' => 'form_save');

	$defaults = array(
		'user' => array(
			'save_component_user' => '1',
			'id'                  => '0',
			'realm'               => '0',
			'username'            => 'newuser',
			'password'            => 'Passw0rd!',
			'password_confirm'    => 'Passw0rd!',
			'enabled'             => 'on',
			'password_change'     => 'on',
			'login_opts'          => '1',
		),
		'group' => array(
			'save_component_group' => '1',
			'id'                   => '0',
			'name'                 => 'newgroup',
			'login_opts'           => '1',
		),
		'domain' => array(
			'save_component_domain_ldap' => '1',
			'domain_id'                  => '0',
			'type'                       => '1',
			'user_id'                    => '0',
			'domain_name'                => 'newdomain',
			'server'                     => 'ldap.example.com',
			'port'                       => '389',
			'port_ssl'                   => '636',
		),
	);

	$scenario['request'] = $request + $defaults[$scenario['page']];

	$scenario['users'] = $scenario['users'] ?? array(
		array('id' => 3, 'username' => 'taken', 'realm' => 0, 'password' => 'hash:Old-Passw0rd', 'password_history' => '-1', 'enabled' => 'on', 'locked' => ''),
	);

	return cacti_test_isolated_probe(dirname(__DIR__, 4) . '/tests/fixtures/Core/UserSaveValidationProbe.php', array(json_encode($scenario)));
}

test('a valid new user is saved', function () {
	$result = user_save_probe(array());

	expect($result['saved']['row']['username'])->toBe('newuser')
		->and($result['saved']['row']['password'])->toBe('hash:Passw0rd!')
		->and($result['errors'])->toBe(array());
});

test('a user with a username already in use is not saved', function () {
	$result = user_save_probe(array('username' => 'taken'));

	expect($result['saved'])->toBeNull()
		->and($result['errors'])->toBe(array('username'))
		->and($result['messages'])->toBe(array(12));
});

test('a user whose passwords do not match is not saved', function () {
	$result = user_save_probe(array('password_confirm' => 'Passw0rd?'));

	expect($result['saved'])->toBeNull()
		->and($result['errors'])->toBe(array('password_confirm'));
});

test('a user forced to change a password they may not change is not saved', function () {
	$result = user_save_probe(array('must_change_password' => 'on', 'password_change' => ''));

	expect($result['saved'])->toBeNull()
		->and($result['errors'])->toBe(array('must_change_password'))
		->and($result['messages'])->toBe(array('password_change'));
});

test('a group with a name already in use is not saved', function () {
	$scenario = array('page' => 'group', 'groups' => array(array('id' => 2, 'name' => 'taken')));

	$taken = user_save_probe(array('name' => 'taken'), $scenario);
	$fresh = user_save_probe(array(), $scenario);

	expect($taken['saved'])->toBeNull()
		->and($taken['errors'])->toBe(array('name'))
		->and($taken['messages'])->toBe(array('Group name already in use.'))
		->and($fresh['saved']['row']['name'])->toBe('newgroup');
});

test('a password an administrator sets must meet the password policy', function () {
	$policy = array('options' => array('secpass_minlen' => '8', 'secpass_reqnum' => 'on', 'secpass_reqmixcase' => 'on', 'secpass_reqspec' => 'on'));

	$weak   = user_save_probe(array('password' => 'a', 'password_confirm' => 'a'), $policy);
	$strong = user_save_probe(array(), $policy);

	expect($weak['saved'])->toBeNull()
		->and($weak['errors'])->toBe(array('password'))
		->and($weak['messages'])->toBe(array('Password must be at least 8 characters!'))
		->and($strong['saved']['row']['password'])->toBe('hash:Passw0rd!');
});

test('a password limited to one letter case does not meet the mixed case rule', function () {
	$policy = array('options' => array('secpass_minlen' => '8', 'secpass_reqnum' => 'on', 'secpass_reqmixcase' => 'on', 'secpass_reqspec' => 'on'));

	foreach (array('passw0rd!', 'PASSW0RD!') as $password) {
		$result = user_save_probe(array('password' => $password, 'password_confirm' => $password), $policy);

		expect($result['saved'])->toBeNull()
			->and($result['errors'])->toBe(array('password'))
			->and($result['messages'])->toBe(array('Your password must contain a mix of lower case and upper case characters!'));
	}
});

test('an enabled local user cannot be saved without a password', function () {
	$blank    = array('password' => '', 'password_confirm' => '');
	$new      = user_save_probe($blank);
	$disabled = user_save_probe($blank + array('enabled' => ''));
	$existing = user_save_probe($blank + array('id' => '3', 'username' => 'taken'));

	expect($new['saved'])->toBeNull()
		->and($new['errors'])->toBe(array('password'))
		->and($new['messages'])->toBe(array('An enabled local user must have a password.'))
		->and($disabled['saved']['row']['password'])->toBe('')
		->and($existing['saved']['row']['password'])->toBe('hash:Old-Passw0rd');
});

test('a username longer than the column or an invalid e-mail address is not saved', function () {
	$long  = user_save_probe(array('username' => str_repeat('x', 51)));
	$email = user_save_probe(array('email_address' => 'not-an-email'));
	$valid = user_save_probe(array('username' => str_repeat('x', 50), 'email_address' => 'user@example.com'));

	expect($long['saved'])->toBeNull()
		->and($long['errors'])->toBe(array('username'))
		->and($email['saved'])->toBeNull()
		->and($email['errors'])->toBe(array('email_address'))
		->and($valid['saved']['row']['username'])->toBe(str_repeat('x', 50))
		->and($valid['saved']['row']['email_address'])->toBe('user@example.com');
});

test('a user copy validates the new username', function () {
	$copy = function ($username) {
		return user_save_probe(array('selected_items' => '3', 'drp_action' => '2', 'new_username' => $username, 'new_realm' => '0', 'new_fullname' => ''), array('function' => 'form_actions'));
	};

	foreach (array('', 'r2_<img src=x onerror=alert(1)>', str_repeat('x', 51)) as $invalid) {
		expect($copy($invalid))->toMatchArray(array('copied' => null, 'messages' => array('The new username is not valid.')));
	}

	expect($copy('taken'))->toMatchArray(array('copied' => null, 'messages' => array(19)))
		->and($copy('copyfail'))->toMatchArray(array('copied' => 'copyfail', 'messages' => array(2)))
		->and($copy('DOMAIN\\copy.user'))->toMatchArray(array('copied' => 'DOMAIN\\copy.user', 'messages' => array(1)));
});

test('a full name or group name longer than its column is not saved', function () {
	$full  = user_save_probe(array('full_name' => str_repeat("\u{e9}", 101)));
	$group = user_save_probe(array('name' => str_repeat('g', 21)), array('page' => 'group'));
	$fits  = user_save_probe(array('name' => str_repeat('g', 20)), array('page' => 'group'));

	expect($full['saved'])->toBeNull()
		->and($full['errors'])->toBe(array('full_name'))
		->and(user_save_probe(array('full_name' => str_repeat("\u{e9}", 100)))['saved']['row']['full_name'])->toBe(str_repeat("\u{e9}", 100))
		->and($group['saved'])->toBeNull()
		->and($group['errors'])->toBe(array('name'))
		->and($fits['saved']['row']['name'])->toBe(str_repeat('g', 20));
});

test('an LDAP domain is saved only when both its domain and LDAP settings are valid', function () {
	$domain = array('page' => 'domain');
	$valid  = user_save_probe(array(), $domain);

	expect($valid['tables'])->toBe(array('user_domains', 'user_domains_ldap'))
		->and($valid['saved']['row']['domain_id'])->toBe(99)
		->and($valid['saved']['row']['server'])->toBe('ldap.example.com');

	foreach (array(
		'server'      => array('server' => ''),
		'port'        => array('port' => 'abc'),
		'port_ssl'    => array('port_ssl' => '70000'),
		'domain_name' => array('domain_name' => str_repeat('d', 21)),
	) as $field => $request) {
		expect(user_save_probe($request, $domain))->toMatchArray(array('tables' => array(), 'errors' => array($field)));
	}

	expect(user_save_probe(array('save_component_domain_ldap' => null, 'save_component_domain' => '1', 'domain_name' => str_repeat('d', 21)), $domain))
		->toMatchArray(array('tables' => array(), 'errors' => array('domain_name')));
});

test('locking a user, setting a new password or forcing a password change ends the sessions the user has open', function () {
	$user = array('id' => 3, 'username' => 'taken', 'realm' => 0, 'password' => 'hash:Old-Passw0rd', 'password_history' => '-1', 'enabled' => 'on', 'locked' => '', 'must_change_password' => '');
	$edit = array('id' => '3', 'username' => 'taken', 'password' => '', 'password_confirm' => '');

	$revoked = function (array $request, array $stored = array()) use ($user) {
		return user_save_probe($request, array('users' => array($stored + $user)))['revoked'];
	};

	expect($revoked($edit + array('locked' => 'on')))->toBe(array(99))
		->and($revoked(array('id' => '3', 'username' => 'taken')))->toBe(array(99))
		->and($revoked($edit + array('must_change_password' => 'on')))->toBe(array(99))
		->and($revoked($edit))->toBe(array())
		->and($revoked($edit + array('locked' => 'on'), array('locked' => 'on')))->toBe(array())
		->and($revoked($edit + array('must_change_password' => 'on'), array('must_change_password' => 'on')))->toBe(array());
});

test('a batch copy does not overwrite the current login account or the primary admin account', function () {
	$users = array(
		array('id' => 1, 'username' => 'me', 'realm' => 0),
		array('id' => 2, 'username' => 'primary', 'realm' => 0),
		array('id' => 3, 'username' => 'taken', 'realm' => 0),
		array('id' => 4, 'username' => 'template', 'realm' => 0),
	);
	$refused = 'You are not allowed to Batch Copy over the current login account or the Primary Admin account';

	$result = user_save_probe(array('selected_items' => '3,1,2', 'drp_action' => '5', 'template_user' => '4'),
		array('function' => 'form_actions', 'users' => $users, 'options' => array('admin_user' => '2')));

	expect($result['copied'])->toBe('taken')
		->and($result['messages'])->toBe(array($refused, $refused, 1));
});

test('a group copy needs a prefix that leaves a valid group name', function () {
	$copy = function ($prefix) {
		return user_save_probe(array('selected_items' => '3', 'drp_action' => '2', 'group_prefix' => $prefix), array('page' => 'group', 'function' => 'form_actions'));
	};

	foreach (array('', 'r3p_<i>x</i>"quote', str_repeat('g', 19)) as $invalid) {
		expect($copy($invalid))->toMatchArray(array('copied' => null, 'messages' => array('The Group Prefix is not valid.')));
	}

	expect($copy(' Operators '))->toMatchArray(array('copied' => 'Operators', 'messages' => array()))
		->and($copy('copyfail'))->toMatchArray(array('copied' => 'copyfail', 'messages' => array(2)));
});

test('a new user or group opens on the General tab, whichever tab was viewed last', function (string $page) {
	$tab = function ($id) use ($page) {
		return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/AccountEditTabProbe.php', array(json_encode(array('page' => $page, 'id' => $id, 'last_tab' => 'settings'))));
	};

	expect($tab(''))->toBe(array('current_tab' => 'general', 'tab' => 'general'))
		->and($tab('3'))->toBe(array('current_tab' => 'settings', 'tab' => 'settings'));
})->with(array('user', 'group'));
