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
 * @param array<string, mixed> $config  Settings of the recorder.
 * @param string               $user    The user name that was typed.
 *
 * @return array The error number, the compared values, and the group messages logged.
 */
function ldap_group_login(string $dn, array $answers, array $members, array $config = [], string $user = 'jane') : array {
	CactiLdapRecorder::reset($answers + [
		'ldap_errno'   => 0,
		'ldap_compare' => static fn ($conn, $group, $attribute, $value) => $members[$value] ?? false,
	], $config);

	$output = CactiLdapRecorder::ldap([
		'username'          => $user,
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
	'no match and no listed username'          => [[0, 0], [0, 0], [], 8, 'no directory entry was found for the bind name'],
]);

test('a match without a readable DN is refused', function () : void {
	[$result, , $logged] = ldap_group_login('<username>@example.test', ['ldap_get_dn' => false], ['jane' => true]);

	expect($result)->toBe(8)->and($logged)->toContain('the entry has no readable DN');
});

/**
 * Answer as an Active Directory forest with the domains CORP and OTHER.
 *
 * @param string|false          $identity The answer to who is bound.
 * @param array<int, string>    $accounts The DNs found for the account name.
 * @param int                   $errno    The LDAP error of that search.
 * @param array<string, string> $domains  The domain DNs by short name.
 * @param array<int, string>    $names    The DNs found for the principal name.
 * @param array<int, string>    $own      The attributes of the bound entry that hold the user name.
 * @param array<int, string>    $taken    The attributes of another entry that hold the user name.
 * @param int                   $failed   The LDAP error of the search for another entry.
 *
 * @return array<string, mixed> Directory answers by function name.
 */
function ldap_group_forest($identity, array $accounts, int $errno = 0, array $domains = ['CORP' => 'DC=corp,DC=test', 'OTHER' => 'DC=other,DC=corp,DC=test'], array $names = [], array $own = [], array $taken = [], int $failed = 0) : array {
	$filter  = static function () : string {
		$calls = CactiLdapRecorder::calls('ldap_search');

		return $calls === [] ? '' : (string) end($calls)[2];
	};
	$holds   = static function (string $filter, array $attributes) : string {
		return preg_match('/\((' . implode('|', $attributes) . ')=jane\)/', $filter) === 1 ? 'name-result' : 'empty-result';
	};
	// the bound entry is read before the search for another entry with the user name
	$checked = static function () : bool {
		return array_filter(array_column(CactiLdapRecorder::calls('ldap_read'), 1)) !== [];
	};
	$entries = static function (array $dns) : array {
		return ['count' => count($dns)] + array_map(static fn (string $dn) : array => ['dn' => $dn], $dns);
	};

	return [
		'ldap_exop_whoami' => $identity,
		'ldap_read'        => static fn ($conn, $base, $query) => $base === '' ? 'root-result' : $holds($query, $own),
		'ldap_search'      => static fn ($conn, $base, $query) => $checked() ? ($failed === 1 ? false : $holds($query, $taken)) : ($accounts === [] && $errno === 1 && strpos($filter(), '(sAMAccountName') === 0 ? false : 'ldap-result'),
		'ldap_errno'       => static fn () => $checked() ? $failed : (strpos($filter(), '(sAMAccountName') === 0 ? $errno : 0),
		'ldap_get_entries' => static function ($conn, $result) use ($filter, $entries, $accounts, $domains) : array {
			if ($result === 'root-result') {
				return ['count' => 1, 0 => ['configurationnamingcontext' => ['count' => 1, 0 => 'CN=Configuration,DC=corp,DC=test']]];
			}

			if (preg_match('/nETBIOSName=(\w+)/', $filter(), $matches) === 1) {
				return isset($domains[$matches[1]]) ? ['count' => 1, 0 => ['ncname' => ['count' => 1, 0 => $domains[$matches[1]]]]] : ['count' => 0];
			}

			return $entries($accounts);
		},
		'ldap_count_entries' => static fn ($conn, $result) => ['name-result' => 1, 'empty-result' => 0][$result] ?? count($names),
		'ldap_get_dn'        => $names[0] ?? false,
	];
}

test('the account that the server names decides', function (string $name, array $forest, array $members, int $error, string $reason) : void {
	[$result, , $logged] = ldap_group_login($name, ldap_group_forest(...$forest), $members);

	expect([$result, CactiLdapRecorder::sequence()[array_search('ldap_bind', CactiLdapRecorder::sequence(), true) + 1]])->toBe([$error, 'ldap_exop_whoami']);

	if ($reason === '') {
		expect($logged)->toBe('');
	} else {
		expect($logged)->toContain($reason);
	}
})->with(static function () : array {
	$jane   = 'CN=jane,OU=People,DC=corp,DC=test';
	$other  = 'CN=jane,OU=People,DC=other,DC=corp,DC=test';
	$member = [$jane => true];
	$none   = 'no directory entry was found for the bind name';
	$cases  = [];

	foreach (['<username>@example.test', 'CORP\<username>', '<username>'] as $name) {
		$cases += [
			"$name, a member"                                => [$name, ['u:CORP\jane', [$jane]], $member, 0, ''],
			"$name, not a member"                            => [$name, ['u:CORP\jane', [$jane]], [], 8, ''],
			"$name, the same name in another domain"         => [$name, ['u:CORP\jane', [$other, $jane]], [$other => true], 8, ''],
			"$name, a member beside another domain"          => [$name, ['u:CORP\jane', [$other, $jane]], $member, 0, ''],
			"$name, only the other domain is found"          => [$name, ['u:CORP\jane', [$other]], [$other => true], 8, $none],
			"$name, bound in the other domain"               => [$name, ['u:OTHER\jane', [$jane]], $member, 8, $none],
			"$name, one entry from a partial search"         => [$name, ['u:CORP\jane', [$jane], 4], $member, 0, ''],
			"$name, two entries in the domain"               => [$name, ['u:CORP\jane', [$jane, 'CN=x,DC=corp,DC=test']], $member, 8, 'more than one directory entry matches'],
			"$name, a failed search"                         => [$name, ['u:CORP\jane', [], 1], $member, 8, 'the search did not complete, LDAP error 1'],
			"$name, a failed search and a listed username"   => [$name, ['u:CORP\jane', [], 1], ['jane' => true], 0, ''],
			"$name, no entry and a listed username"          => [$name, ['u:CORP\jane', []], ['jane' => true], 0, ''],
			"$name, an unknown domain"                       => [$name, ['u:FAR\jane', [$jane]], $member, 8, $none],
			"$name, an unknown domain and a principal name"  => [$name, ['u:FAR\jane', [$other], 0, [], [$jane]], $member, 0, ''],
			"$name, a DN"                                    => [$name, ['dn:' . $jane, [], 0, [], [], ['sAMAccountName']], $member, 0, ''],
			"$name, a DN outside the group"                  => [$name, ['dn:' . $other, [$jane], 0, [], [], ['sAMAccountName']], $member, 8, ''],
			"$name, an empty answer and a principal name"    => [$name, ['', [], 0, [], [$jane]], $member, 0, ''],
			"$name, an empty DN and a principal name"        => [$name, ['dn:', [], 0, [], [$jane]], $member, 0, ''],
			"$name, a name without a domain"                 => [$name, ['u:jane', [$jane]], $member, 8, $none],
			"$name, the operation is refused"                => [$name, [false, [$jane]], $member, 8, $none],
		];
	}

	return $cases + [
		'a bare name of another account, listed by name'      => ['<username>', ['u:CORP\mallory', ['CN=mallory,DC=corp,DC=test']], ['jane' => true], 8, 'the user name is not a name of the entry that signed in'],
		'a bare name of another account that is not found'    => ['<username>', ['u:CORP\mallory', []], ['jane' => true], 8, $none],
		'a principal name of an account with another name'    => ['<username>@example.test', ['u:CORP\jdoe', ['CN=jdoe,DC=corp,DC=test']], ['CN=jdoe,DC=corp,DC=test' => true], 0, ''],
	];
});

test('a bare name of another account counts when it names the bound entry', function (string $identity, array $own, array $taken, int $failed, array $members, int $error) : void {
	$bound  = 'CN=mallory,DC=corp,DC=test';
	$forest = ldap_group_forest($identity, [$bound], 0, ['CORP' => 'DC=corp,DC=test'], [], $own, $taken, $failed);

	[$result, $compared, $logged] = ldap_group_login('<username>', $forest, $members);

	expect($result)->toBe($error);

	if ($error === 0) {
		expect($logged)->toBe('');
	} else {
		expect($compared)->toBe([])->and($logged)->toContain('the user name is not a name of the entry that signed in');
	}
})->with(['u:CORP\mallory', 'dn:CN=mallory,DC=corp,DC=test'])->with(static function () : array {
	$member = ['CN=mallory,DC=corp,DC=test' => true];

	return [
		'another attribute, such as a display name'        => [[], [], 0, $member + ['jane' => true], 8],
		'its account name in another spelling'             => [['sAMAccountName'], ['sAMAccountName'], 0, $member, 0],
		'its uid'                                          => [['uid'], ['uid'], 0, $member, 0],
		'its uid, the account name of another entry'       => [['uid'], ['sAMAccountName'], 0, $member, 8],
		'its cn'                                           => [['cn'], ['cn'], 0, $member, 0],
		'its cn, with the group listing the user name'     => [['cn'], [], 0, ['jane' => true], 0],
		'its cn, the account name of another entry'        => [['cn'], ['sAMAccountName'], 0, $member, 8],
		'its cn, the uid of another entry'                 => [['cn'], ['uid'], 0, $member, 8],
		'its cn, with a partial search for another entry'  => [['cn'], [], 4, $member, 8],
		'its cn, with a failed search for another entry'   => [['cn'], [], 1, $member, 8],
	];
});

test('a name counts as bare when only its escaping added a backslash', function (string $user) : void {
	$bound = 'CN=mallory,DC=corp,DC=test';

	[$result, , $logged] = ldap_group_login('<username>', ldap_group_forest('u:CORP\mallory', [$bound]), [$bound => true], [], $user);

	expect($result)->toBe(8)->and($logged)->toContain('the user name is not a name of the entry that signed in');
})->with(['Doe, Jane', 'jane ', ' jane', 'ja(ne)*']);

test('a qualified name is not compared with the bound entry', function (string $dn, string $user) : void {
	$bound = 'CN=mallory,DC=corp,DC=test';

	[$result] = ldap_group_login($dn, ldap_group_forest('u:CORP\mallory', [$bound]), [$bound => true], [], $user);

	expect($result)->toBe(0)->and(array_filter(array_column(CactiLdapRecorder::calls('ldap_read'), 1)))->toBe([]);
})->with([['<username>', 'jane@example.test'], ['<username>', 'CORP\jane'], ['<username>@example.test', 'jane'], ['CORP\<username>', 'jane']]);

test('the user name is escaped when it is compared with the bound entry', function () : void {
	ldap_group_login('<username>', ldap_group_forest('u:CORP\mallory', ['CN=mallory,DC=corp,DC=test']), [], [], 'ja(ne)*');

	expect(array_column(CactiLdapRecorder::calls('ldap_read'), 2))->toBe([
		'(objectClass=*)',
		'(sAMAccountName=ja\28ne\29\2a)',
		'(uid=ja\28ne\29\2a)',
		'(cn=ja\28ne\29\2a)',
	]);
});

test('the account and domain names are escaped in the filters', function () : void {
	ldap_group_login('CORP\<username>', ldap_group_forest('u:CO*P\ja(ne)*', []), []);

	expect(array_column(CactiLdapRecorder::calls('ldap_search'), 2))->toBe([
		'(&(objectClass=crossRef)(nETBIOSName=CO\2aP))',
		'(&(userPrincipalName=CORP\5cjane)(sAMAccountName=ja\28ne\29\2a))',
	]);
});

test('the bind name is looked up when PHP cannot ask who is bound', function () : void {
	$jane = 'CN=jane,OU=People,DC=corp,DC=test';

	[$result] = ldap_group_login('<username>@example.test', ldap_group_forest('u:CORP\other', [], 0, [], [$jane]), [$jane => true], ['missing' => 'ldap_exop_whoami']);

	expect($result)->toBe(0)->and(CactiLdapRecorder::calls('ldap_exop_whoami'))->toBe([]);
});
