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
 * Group membership by login name decides whether a directory user may sign in.
 * It has to be read for the entry that signed in. The unchanged class runs
 * with its directory calls answered by CactiLdapRecorder.
 */

require_once dirname(__DIR__, 3) . '/Helpers/LdapRecorder.php';

beforeEach(function () : void {
	if (!extension_loaded('ldap')) {
		$this->markTestSkipped('the ldap extension provides ldap_escape() and the LDAP_OPT_* constants');
	}
});

/**
 * Sign in a user whose group membership is required.
 *
 * @param string               $dn      The bind name, with the user name placeholder.
 * @param array<string, mixed> $answers Directory answers by function name.
 * @param array<string, mixed> $members Comparison results by compared value.
 *
 * @return array The error number, the compared values, and the group messages logged.
 */
function ldap_group_login(string $dn, array $answers, array $members) : array {
	CactiLdapRecorder::reset($answers + [
		'ldap_errno'   => 0,
		'ldap_compare' => static fn ($conn, $group, $attribute, $value) => $members[$value] ?? false,
	]);

	$output = CactiLdapRecorder::ldap([
		'username'          => 'jane',
		'password'          => 'secret',
		'dn'                => $dn,
		'host'              => 'dc.example.test',
		'port'              => '389',
		'port_ssl'          => '636',
		'encryption'        => 0,
		'version'           => '3',
		'referrals'         => '1',
		'search_base'       => 'dc=example,dc=test',
		'group_require'     => 1,
		'group_member_type' => 2,
		'group_dn'          => 'cn=ops,dc=example,dc=test',
		'group_attrib'      => 'member',
	])->Authenticate();

	return [
		$output['error_num'],
		array_column(CactiLdapRecorder::calls('ldap_compare'), 3),
		implode("\n", preg_grep('/group membership/', CactiLdapRecorder::$log)),
	];
}

test('a user who bound with a DN is checked as that DN', function (array $members, int $error, array $compared) : void {
	// the search would name somebody else
	$other = ['ldap_get_dn' => 'uid=other,dc=example,dc=test'];

	expect(ldap_group_login('uid=<username>,dc=example,dc=test', $other, $members))->toBe([$error, $compared, '']);
})->with([
	'membership of the bound entry' => [['uid=jane,dc=example,dc=test' => true], 0, ['uid=jane,dc=example,dc=test']],
	'membership of another entry'   => [['uid=other,dc=example,dc=test' => true], 8, ['uid=jane,dc=example,dc=test', 'jane']],
	'listed username'               => [['jane' => true], 0, ['uid=jane,dc=example,dc=test', 'jane']],
	'username refused as a DN'      => [['jane' => -1], 8, ['uid=jane,dc=example,dc=test', 'jane']],
	'directory error on the DN'     => [['uid=jane,dc=example,dc=test' => -1], 12, ['uid=jane,dc=example,dc=test']],
]);

test('another bind name is looked up as it was bound', function (string $name, array $principal, ?array $names, array $members, int $error, string $reason) : void {
	// each step answers [matches, LDAP error]
	$step = static fn () : array => count(CactiLdapRecorder::calls('ldap_search')) === 1 ? $principal : $names;

	[$result, , $logged] = ldap_group_login($name, [
		'ldap_search'        => static fn () => $step()[0] === null ? false : 'ldap-result',
		'ldap_count_entries' => static fn () => (int) $step()[0],
		'ldap_errno'         => static fn () => $step()[1],
		'ldap_get_dn'        => 'cn=Jane Doe,dc=example,dc=test',
	], $members);

	$bound   = str_replace(array('<username>', '\\'), array('jane', '\\5c'), $name);
	$filters = array("(userPrincipalName=$bound)", "(|(uid=$bound)(cn=$bound))");

	expect($result)->toBe($error)
		->and(array_column(CactiLdapRecorder::calls('ldap_search'), 2))->toBe($names === null ? array_slice($filters, 0, 1) : $filters);

	if ($reason === '') {
		expect($logged)->toBe('');
	} else {
		expect($logged)->toContain($reason);
	}
})->with(['<username>@example.test', 'CORP\<username>'])->with([
	'one principal name'                       => [[1, 0], null, ['cn=Jane Doe,dc=example,dc=test' => true], 0, ''],
	'one principal name from a partial search' => [[1, 4], null, ['cn=Jane Doe,dc=example,dc=test' => true], 0, ''],
	'a principal name outside the group'       => [[1, 0], null, [], 8, ''],
	'a principal name and a listed username'   => [[1, 0], null, ['jane' => true], 0, ''],
	'several principal names'                  => [[2, 0], null, ['cn=Jane Doe,dc=example,dc=test' => true, 'jane' => true], 8, 'more than one directory entry matches'],
	'a search that stopped early'              => [[0, 4], null, ['cn=Jane Doe,dc=example,dc=test' => true, 'jane' => true], 8, 'the search did not complete'],
	'a failed search'                          => [[null, 32], null, ['jane' => true], 8, 'the search did not complete'],
	'one name'                                 => [[0, 0], [1, 0], ['cn=Jane Doe,dc=example,dc=test' => true], 0, ''],
	'several names'                            => [[0, 0], [2, 0], ['cn=Jane Doe,dc=example,dc=test' => true, 'jane' => true], 8, 'more than one directory entry matches'],
	'one name from a partial search'           => [[0, 0], [1, 4], ['cn=Jane Doe,dc=example,dc=test' => true, 'jane' => true], 8, 'the search did not complete'],
	'no match and a listed username'           => [[0, 0], [0, 0], ['jane' => true], 0, ''],
	'no match and no listed username'          => [[0, 0], [0, 0], [], 8, ''],
]);

test('a match without a readable DN is refused', function () : void {
	[$result, , $logged] = ldap_group_login('<username>@example.test', ['ldap_get_dn' => false], ['jane' => true]);

	expect($result)->toBe(8)->and($logged)->toContain('the entry has no readable DN');
});
