<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The login page must not show the directory server's error text, which can
 * name the distinguished name that was looked up.  The same text stays in the
 * Cacti log for the administrator.  The probe loads the production
 * ldap_login_process() and replaces only its I/O boundaries.
 */

function ldapLoginMessageProbe() {
	$root = dirname(__DIR__, 4);
	$out  = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tests/fixtures/Core/LdapLoginMessageProbe.php') . ' 2>&1');
	$data = json_decode($out, true);

	expect($data)->toBeArray($out);

	return $data;
}

test('a failed directory search shows a generic message and logs the server error', function () {
	$case = ldapLoginMessageProbe()['search_error'];

	expect($case['error'])->toBeTrue();
	expect($case['message'])->toBe('Access Denied!  Login Failed.');
	expect($case['message'])->not->toContain('uid=ghost');
	expect($case['log'][0])->toContain('No such object: uid=ghost');
	expect($case['lockouts'])->toBe(1);
	expect($case['user'])->toBe(array());
});

test('a rejected bind shows a generic message, logs the server error and counts the failure', function () {
	$case = ldapLoginMessageProbe()['bind_error'];

	expect($case['error'])->toBeTrue();
	expect($case['message'])->toBe('Access Denied!  Login Failed.');
	expect($case['message'])->not->toContain('uid=real');
	expect($case['log'][0])->toContain('Invalid credentials for uid=real');
	expect($case['lockouts'])->toBe(1);
});

test('a successful directory login still returns the stored user', function () {
	$case = ldapLoginMessageProbe()['success'];

	expect($case['error'])->toBeFalse();
	expect($case['user'])->toBe(array('username' => 'someone'));
});

test('a failed domain realm search shows a generic message and logs the server error', function () {
	$case = ldapLoginMessageProbe()['domain_search_error'];

	expect($case['error'])->toBeTrue();
	expect($case['message'])->toBe('Access Denied!  Login Failed.');
	expect($case['message'])->not->toContain('uid=ghost');
	expect($case['log'][0])->toContain('No such object: uid=ghost');
	expect($case['lockouts'])->toBe(1);
	expect($case['user'])->toBe(array());
});

test('a rejected domain realm bind shows a generic message, logs the server error and counts the failure', function () {
	$case = ldapLoginMessageProbe()['domain_bind_error'];

	expect($case['error'])->toBeTrue();
	expect($case['message'])->toBe('Access Denied!  Login Failed.');
	expect($case['message'])->not->toContain('uid=real');
	expect($case['log'][0])->toContain('Invalid credentials for uid=real');
	expect($case['lockouts'])->toBe(1);
});
