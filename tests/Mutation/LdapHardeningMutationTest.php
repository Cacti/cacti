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
 * Mutation protection for the LDAP connection handling: every return closes
 * the connection it opened, a false directory result is never passed on,
 * Getcn() reads attributes by the lower-case keys ldap_get_entries() returns,
 * and ldap_connect() only ever receives one URI. The unchanged class runs
 * with its directory calls answered by CactiLdapRecorder.
 */

require_once dirname(__DIR__) . '/Helpers/LdapRecorder.php';

use CactiLdapUnderTest\LdapError;

// load the class now: the datasets below name its error constants
CactiLdapRecorder::load(CactiLdapRecorder::TEST_NAMESPACE);

beforeEach(function () {
	if (!extension_loaded('ldap')) {
		$this->markTestSkipped('the ldap extension provides the LDAP_OPT_* constants');
	}

	CactiLdapRecorder::reset();
});

function ldap_hardening_run(string $method, array $properties = []) : array {
	$ldap = CactiLdapRecorder::ldap($properties + [
		'username'          => 'user',
		'password'          => 'secret',
		'dn'                => 'uid=<username>,dc=example,dc=test',
		'host'              => 'dc.example.test',
		'port'              => '389',
		'port_ssl'          => '636',
		'encryption'        => 0,
		'version'           => '3',
		'referrals'         => '1',
		'mode'              => '1',
		'search_base'       => 'dc=example,dc=test',
		'search_filter'     => '(uid=<username>)',
		'specific_dn'       => '',
		'specific_password' => '',
		'cn'                => ['displayName', 'mail'],
	]);

	return $ldap->$method();
}

function ldap_hardening_closed() : bool {
	return CactiLdapRecorder::calls('ldap_close') === [['ldap-connection']];
}

test('every return closes the one connection it opened', function (string $method, array $properties, array $answers, int $error) {
	CactiLdapRecorder::reset($answers);

	$output = ldap_hardening_run($method, $properties);

	expect($output['error_num'])->toBe($error)
		->and(ldap_hardening_closed())->toBeTrue()
		->and(array_map('count', CactiLdapRecorder::calls('ldap_connect')))->toBe([1]);
})->with([
	'Search, bind only'                 => ['Search', ['mode' => '0'], [], LdapError::Success],
	'Search, no specific credentials'   => ['Search', ['mode' => '2'], [], LdapError::UndefinedDnOrPassword],
	'Search, search fails'              => ['Search', [], ['ldap_search' => false], LdapError::SearchFailed],
	'Search, entries fail'              => ['Search', [], ['ldap_get_entries' => false], LdapError::SearchFailed],
	'Getcn, bind only'                  => ['Getcn', ['mode' => '0'], [], LdapError::Success],
	'Getcn, no specific credentials'    => ['Getcn', ['mode' => '2'], [], LdapError::UndefinedDnOrPassword],
	'Getcn, entries fail'               => ['Getcn', [], ['ldap_get_entries' => false], LdapError::SearchFoundNoUser],
	'Authenticate, empty password'      => ['Authenticate', ['password' => ''], [], LdapError::EmptyPassword],
	'Authenticate, wrong password'      => ['Authenticate', [], ['ldap_bind' => false], LdapError::Failure],
	'Protocol version refused'          => ['Search', [], ['ldap_set_option' => false], LdapError::ProtocolErrorVersion],
]);

/**
 * The login's classifier from lib/auth.php, loaded on its own so the real
 * Search() result is judged the way a login judges it.
 */
function ldap_hardening_directory_failed(array $output) : bool {
	if (!function_exists('CactiLdapClassifier\auth_ldap_directory_failed')) {
		$src   = (string) file_get_contents(dirname(__DIR__, 2) . '/lib/auth.php');
		$start = strpos($src, 'function auth_ldap_directory_failed(');
		$end   = strpos($src, "\n}\n", (int) $start);

		// nosemgrep: php.lang.security.eval-use.eval-use -- test-only evaluation of a repository-owned function
		eval('namespace CactiLdapClassifier; ' . substr($src, (int) $start, $end - $start + 2));
	}

	return \CactiLdapClassifier\auth_ldap_directory_failed($output);
}

test('a search that could not run notifies as a directory error, a search that found nobody does not (#7458)', function (array $answers, int $error, bool $directory) {
	CactiLdapRecorder::reset($answers + ['ldap_errno' => 0x20, 'ldap_error' => 'No such object']);

	$output = ldap_hardening_run('Search');

	expect($output['error_num'])->toBe($error)
		->and(ldap_hardening_directory_failed($output))->toBe($directory)
		->and(ldap_hardening_closed())->toBeTrue();

	if ($error === LdapError::SearchFailed) {
		expect($output['error_text'])->toBe('Unable to search the directory (No such object) on Server (dc.example.test)');
	}
})->with([
	'invalid search base or denied search' => [['ldap_search' => false], LdapError::SearchFailed, true],
	'results that cannot be read'          => [['ldap_get_entries' => false], LdapError::SearchFailed, true],
	'no matching entry'                    => [['ldap_get_entries' => ['count' => 0]], LdapError::SearchFoundNoUserDN, false],
	'more than one entry'                  => [['ldap_get_entries' => ['count' => 2]], LdapError::SearchFoundMultiUser, false],
	'one entry'                            => [[], LdapError::Success, false],
]);

test('a failed search is not read as entries', function () {
	CactiLdapRecorder::reset(['ldap_search' => false]);

	ldap_hardening_run('Search');

	expect(CactiLdapRecorder::sequence())->not->toContain('ldap_get_entries');
});

test('a group lookup by user name does not read a failed search or a missing DN', function (array $answers, array $compared, int $error) {
	CactiLdapRecorder::reset($answers + ['ldap_errno' => 0]);

	// a bind name that is not a DN is the one that needs the lookup
	$output = ldap_hardening_run('Authenticate', [
		'dn'                => '<username>@example.test',
		'group_require'     => 1,
		'group_member_type' => 2,
		'group_dn'          => 'cn=cacti,dc=example,dc=test',
		'group_attrib'      => 'member',
	]);

	expect($output['error_num'])->toBe($error)
		->and(array_column(CactiLdapRecorder::calls('ldap_compare'), 3))->toBe($compared)
		->and(ldap_hardening_closed())->toBeTrue();
})->with([
	'DN found'       => [[], ['uid=user,dc=example,dc=test'], LdapError::Success],
	'search fails'   => [['ldap_search' => false], [], LdapError::InsufficientAccess],
	'no entry'       => [['ldap_count_entries' => 0], ['user'], LdapError::Success],
	'no first entry' => [['ldap_first_entry' => false], [], LdapError::InsufficientAccess],
	'no DN'          => [['ldap_get_dn' => false], [], LdapError::InsufficientAccess],
]);

test('a failed search never reaches ldap_first_entry()', function () {
	CactiLdapRecorder::reset(['ldap_search' => false]);

	ldap_hardening_run('Authenticate', ['dn' => '<username>@example.test', 'group_require' => 1, 'group_member_type' => 2]);

	expect(CactiLdapRecorder::sequence())->toContain('ldap_search')
		->not->toContain('ldap_first_entry');
});

test('Getcn() reads each configured attribute by its lower-case key', function (array $cn, array $expected) {
	CactiLdapRecorder::reset(['ldap_get_entries' => [
		'count' => 1,
		0       => ['displayname' => ['count' => 1, 0 => 'A User'], 'mail' => ['count' => 1, 0 => 'user@example.test']],
	]]);

	$output = ldap_hardening_run('Getcn', ['cn' => $cn]);

	expect($output['error_num'])->toBe(LdapError::Success)
		->and($output['cn'])->toBe($expected);
})->with([
	'mixed-case names'       => [['displayName', 'Mail'], ['displayName' => 'A User', 'Mail' => 'user@example.test']],
	'second name left empty' => [['displayName', ''], ['displayName' => 'A User']],
	'attribute not returned' => [['givenName', 'mail'], ['givenName' => '', 'mail' => 'user@example.test']],
]);
