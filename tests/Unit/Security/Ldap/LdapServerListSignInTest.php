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
 * Sign-in against a space delimited LDAP server list while part of it is
 * down. A server that answered for the user (no such entry, more than one
 * entry, password refused, password accepted but required group not
 * confirmed) decides the login, and a server that could not be asked does not
 * replace that answer. A password that one server accepted is not replaced by
 * another server's refused bind, in any order of the list. The shipped
 * ldap_login_process(), domains_login_process(), their server loops and the
 * Ldap class run unchanged; only the ldap_*() calls are answered here, with
 * the libldap results a live OpenLDAP server and an unreachable address gave:
 * 49 for a refused bind and -1 when the server cannot be contacted.
 */

namespace LdapServerListSignInTest;

use CactiLdapRecorder;

require_once dirname(__DIR__, 3) . '/Helpers/LdapRecorder.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

const DENIED      = 'Access Denied!  Login Failed.';
const UNAVAILABLE = 'Access Denied!  Login is unavailable because of a directory configuration error.  Please contact support.';
const METHODS     = ['LDAP Authentication', 'LDAP Domains'];
const SEARCH_DN   = 'cn=search,dc=example,dc=test';
const ALICE_DN    = 'cn=alice,ou=users,dc=example,dc=test';

/**
 * The directory servers and what a sign-in left behind.
 */
final class Directory {
	/** @var array<string, array<string, string>> Bind names and their passwords by host; any other host is unreachable. */
	public static array $servers = [];

	/** @var array<string, int> */
	public static array $errno = [];

	public static string $list = '';

	public static string $search_password = 'search-secret';

	/** @var string 'on' when sign-in requires a group, which no server confirms for a user */
	public static string $group_require = '';

	/** @var array<string, mixed> */
	public static array $request = [];

	public static int $lockouts = 0;

	/** @var array<int, string> */
	public static array $notices = [];

	public static function reset() : void {
		$users = [
			SEARCH_DN                              => 'search-secret',
			ALICE_DN                               => 'right-password',
			'cn=twin,ou=users,dc=example,dc=test'  => 'right-password',
			'cn=twin,ou=staff,dc=example,dc=test'  => 'right-password',
		];

		// "strict" refuses the search account and "first" does not know alice;
		// "denied" refuses a user's bind for access (50) whatever the password
		// and "nogroup" fails the group comparison itself
		self::$servers = [
			'up'      => $users,
			'strict'  => array_diff_key($users, [SEARCH_DN => true]),
			'first'   => [SEARCH_DN => 'search-secret'],
			'denied'  => $users,
			'nogroup' => $users,
		];
		self::$search_password = 'search-secret';
		self::$group_require   = '';
	}

	/**
	 * Start a request against a server list.
	 */
	public static function listen(string $list, string $password = '') : void {
		self::$list     = $list;
		self::$errno    = [];
		self::$lockouts = 0;
		self::$notices  = [];
		self::$request  = ['login_password' => $password, 'realm' => '1001'];

		$GLOBALS['error']     = false;
		$GLOBALS['error_msg'] = '';

		CactiLdapRecorder::reset([
			'ldap_connect'     => static fn (string $uri) : string => $uri,
			'ldap_bind'        => static function (string $uri, ?string $dn = null, ?string $password = null) : bool {
				$host     = (string) parse_url($uri, PHP_URL_HOST);
				$accounts = self::$servers[$host] ?? null;

				if ($accounts === null) {
					self::$errno[$uri] = -1;
				} elseif ($host === 'denied' && $dn !== SEARCH_DN) {
					self::$errno[$uri] = 0x32;
				} else {
					self::$errno[$uri] = isset($accounts[$dn]) && $accounts[$dn] === $password ? 0 : 0x31;
				}

				return self::$errno[$uri] === 0;
			},
			'ldap_errno'       => static fn (string $uri) : int => self::$errno[$uri] ?? 0,
			'ldap_error'       => static fn (string $uri) : string => (self::$errno[$uri] ?? 0) === -1 ? "Can't contact LDAP server" : 'Invalid credentials',
			'ldap_search'      => static fn (string $uri, string $base, string $filter) : string => $filter,
			'ldap_compare'     => static fn (string $uri) : bool|int => parse_url($uri, PHP_URL_HOST) === 'nogroup' ? -1 : false,
			'ldap_get_entries' => static function (string $uri, string $filter) : array {
				$entries = [];

				foreach (array_keys(self::$servers[(string) parse_url($uri, PHP_URL_HOST)]) as $dn) {
					if ($filter === '(' . strtok($dn, ',') . ')') {
						$entries[] = ['dn' => $dn];
					}
				}

				return ['count' => count($entries)] + $entries;
			},
		], [
			'ldap_server'            => $list,
			'ldap_port'              => '389',
			'ldap_port_ssl'          => '636',
			'ldap_version'           => '3',
			'ldap_encryption'        => '0',
			'ldap_referrals'         => '0',
			'ldap_mode'              => '2',
			'ldap_dn'                => 'cn=<username>,ou=users,dc=example,dc=test',
			'ldap_search_base'       => 'dc=example,dc=test',
			'ldap_search_filter'     => '(cn=<username>)',
			'ldap_specific_dn'       => SEARCH_DN,
			'ldap_specific_password' => self::$search_password,
			'ldap_group_require'     => self::$group_require,
			'ldap_group_dn'          => 'cn=ops,dc=example,dc=test',
			'ldap_group_attrib'      => 'member',
			'ldap_group_member_type' => '1',
		]);
	}

	/**
	 * Sign in through the shipped login process of one authentication method.
	 *
	 * @return array{signed_in: bool, message: string, lockouts: int, notices: array<int, string>, critical: int}
	 */
	public static function signIn(string $method, string $list, string $username, string $password) : array {
		self::listen($list, $password);

		$user = $method === 'LDAP Domains' ? domains_login_process($username) : ldap_login_process($username);

		return [
			'signed_in' => $user !== [],
			'message'   => (string) $GLOBALS['error_msg'],
			'lockouts'  => self::$lockouts,
			'notices'   => self::$notices,
			'critical'  => count(preg_grep('/^CRITICAL: /', CactiLdapRecorder::$log)),
		];
	}
}

/**
 * Every order of every selection of the servers, as server lists.
 *
 * @param array<int, string> $servers
 * @param array<int, string> $picked
 *
 * @return array<int, string>
 */
function list_orders(array $servers, array $picked = []) : array {
	$lists = [];

	foreach ($servers as $index => $server) {
		$next = [...$picked, $server];
		$rest = $servers;

		unset($rest[$index]);

		$lists = [...$lists, implode(' ', $next), ...list_orders($rest, $next)];
	}

	return $lists;
}

// The Ldap class swaps the error handler and the session around a directory call.
function restore_error_handler() : bool {
	return true;
}

function set_error_handler($handler) {
	return null;
}

function cacti_session_close() : void {
}

function cacti_session_start() : void {
}

function get_nfilter_request_var($name, $default = '') {
	return Directory::$request[$name] ?? $default;
}

function get_filter_request_var($name) {
	return (int) Directory::$request[$name];
}

function get_auth_realms($login = false) : array {
	return [0 => ['name' => 'Local'], 1001 => ['name' => 'Example']];
}

function get_client_addr() : string {
	return '192.0.2.1';
}

function html_escape($value) : string {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function auth_checkclear_lockout($username, $realm) : void {
}

function auth_process_lockout_check($username, $realm) : bool {
	return false;
}

function auth_process_lockout($username, $realm) : void {
	Directory::$lockouts++;
}

function admin_email($subject, $message) : void {
	Directory::$notices[] = $subject;
}

function debounce_run_notification($id, $frequency = 7200) : bool {
	return true;
}

function db_fetch_row_prepared($sql, $params = []) : array {
	if (str_contains($sql, 'user_domains_ldap')) {
		return [
			'server'            => Directory::$list,
			'port'              => '389',
			'port_ssl'          => '636',
			'proto_version'     => '3',
			'encryption'        => '0',
			'referrals'         => '0',
			'mode'              => '2',
			'dn'                => 'cn=<username>,ou=users,dc=example,dc=test',
			'search_base'       => 'dc=example,dc=test',
			'search_filter'     => '(cn=<username>)',
			'specific_dn'       => SEARCH_DN,
			'specific_password' => Directory::$search_password,
			'group_require'     => Directory::$group_require,
			'group_dn'          => 'cn=ops,dc=example,dc=test',
			'group_attrib'      => 'member',
			'group_member_type' => '1',
		];
	}

	return ['id' => 7, 'username' => $params[0]];
}

function db_fetch_cell_prepared($sql, $params = []) {
	return str_contains($sql, 'domain_name') ? 'Example' : 0;
}

CactiLdapRecorder::load(__NAMESPACE__);

foreach (['auth_ldap_search_account_failed', 'auth_ldap_search_account_rejected', 'auth_ldap_directory_failed', 'auth_ldap_directory_error', 'ldap_login_process', 'domains_login_process', 'domains_ldap_auth', 'domains_ldap_search_dn', 'domains_ldap_search_cn'] as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', $function, __NAMESPACE__);
}

beforeEach(function () : void {
	if (!extension_loaded('ldap')) {
		$this->markTestSkipped('the ldap extension provides ldap_escape() and the LDAP_OPT_* constants');
	}

	Directory::reset();
});

afterEach(function () : void {
	// the login processes report through these globals
	unset($GLOBALS['error'], $GLOBALS['error_msg'], $GLOBALS['realm']);
});

test('an unknown name is an ordinary failed login while another server of the list is unreachable', function (string $method, string $list) : void {
	expect(Directory::signIn($method, $list, 'nobody', 'any-password'))
		->toBe(['signed_in' => false, 'message' => DENIED, 'lockouts' => 0, 'notices' => [], 'critical' => 0]);
})->with(METHODS)->with(['unreachable server last' => 'up down', 'unreachable server first' => 'down up']);

test('a refused password counts toward the lockout while another server of the list is unreachable', function (string $method, string $list) : void {
	expect(Directory::signIn($method, $list, 'alice', 'wrong-password'))
		->toBe(['signed_in' => false, 'message' => DENIED, 'lockouts' => 1, 'notices' => [], 'critical' => 0]);
})->with(METHODS)->with(['unreachable server last' => 'up down', 'unreachable server first' => 'down up']);

test('an unknown name and a refused password are told the same during a partial outage', function (string $method) : void {
	expect(Directory::signIn($method, 'up down', 'nobody', 'wrong-password')['message'])
		->toBe(Directory::signIn($method, 'up down', 'alice', 'wrong-password')['message']);
})->with(METHODS);

test('the right password signs in while another server of the list is unreachable', function (string $method, string $list) : void {
	expect(Directory::signIn($method, $list, 'alice', 'right-password'))
		->toBe(['signed_in' => true, 'message' => '', 'lockouts' => 0, 'notices' => [], 'critical' => 0]);
})->with(METHODS)->with(['up down', 'down up']);

test('a later server that knows the user still decides the login', function (string $method) : void {
	expect(Directory::signIn($method, 'first up', 'alice', 'right-password')['signed_in'])->toBeTrue()
		->and(Directory::signIn($method, 'first up', 'alice', 'wrong-password')['lockouts'])->toBe(1);
})->with(METHODS);

test('a password that a server accepted is not counted when the required group is not confirmed', function (string $method, string $list) : void {
	Directory::$group_require = 'on';

	expect(Directory::signIn($method, $list, 'alice', 'right-password'))
		->toBe(['signed_in' => false, 'message' => DENIED, 'lockouts' => 0, 'notices' => [], 'critical' => 0]);
})->with(METHODS)->with([
	'the only server'                             => 'up',
	'after a server that does not know the user'  => 'first up',
	'before a server that does not know the user' => 'up first',
	'before a server that is unreachable'         => 'up down',
	'first of three, the last one unreachable'    => 'up first down',
	'second of three, the last one unreachable'   => 'first up down',
	'the group could not be compared'             => 'nogroup first',
]);

test('a bind that a server refused for access is not taken for an accepted password', function (string $method) : void {
	Directory::$group_require = 'on';

	expect(Directory::signIn($method, 'denied first', 'alice', 'wrong-password')['lockouts'])->toBe(1);
})->with(METHODS);

test('a list with no reachable server is a directory error that notifies the administrator', function (string $method, string $username) : void {
	expect(Directory::signIn($method, 'down gone', $username, 'wrong-password'))
		->toBe(['signed_in' => false, 'message' => UNAVAILABLE, 'lockouts' => 0, 'notices' => ['Cacti LDAP Directory Error'], 'critical' => 1]);
})->with(METHODS)->with(['alice', 'nobody']);

test('a search account refused by every server that was reached notifies the administrator', function (string $method, string $list, string $notice) : void {
	expect(Directory::signIn($method, $list, 'alice', 'wrong-password'))
		->toBe(['signed_in' => false, 'message' => UNAVAILABLE, 'lockouts' => 0, 'notices' => [$notice], 'critical' => 1]);
})->with(METHODS)->with([
	'refused by the only server'       => ['strict', 'Cacti LDAP Search Account Error'],
	'refused, then unreachable'        => ['strict down', 'Cacti LDAP Directory Error'],
	'unreachable, then refused'        => ['down strict', 'Cacti LDAP Search Account Error'],
]);

test('the DN search returns the answer of a server that was reached', function (string $list, string $username, int $error_num) : void {
	Directory::listen($list);

	expect(cacti_ldap_search_dn($username)['error_num'])->toBe($error_num)
		->and(domains_ldap_search_dn($username, 1001)['error_num'])->toBe($error_num);
})->with([
	'no entry, then unreachable'               => ['up down', 'nobody', 15],
	'unreachable, then no entry'               => ['down up', 'nobody', 15],
	'two entries, then unreachable'            => ['up down', 'twin', 13],
	'no entry, then two entries'               => ['first up', 'twin', 13],
	'no entry, then search account refused'    => ['up strict', 'nobody', 15],
	'search account refused, then unreachable' => ['strict down', 'nobody', 11],
	'no server reachable'                      => ['down gone', 'nobody', 11],
]);

test('authentication returns the refusal of a server that was reached', function (string $list, int $error_num) : void {
	Directory::listen($list);

	expect(cacti_ldap_auth('alice', 'wrong-password', ALICE_DN)['error_num'])->toBe($error_num)
		->and(domains_ldap_auth('alice', 'wrong-password', ALICE_DN, 1001)['error_num'])->toBe($error_num);
})->with([
	'refused, then unreachable' => ['up down', 1],
	'unreachable, then refused' => ['down up', 1],
	'no server reachable'       => ['down gone', 11],
]);

test('authentication returns the answer of the server that accepted the password', function (string $list, int $error_num) : void {
	Directory::$group_require = 'on';
	Directory::listen($list);

	expect(cacti_ldap_auth('alice', 'right-password', ALICE_DN)['error_num'])->toBe($error_num)
		->and(domains_ldap_auth('alice', 'right-password', ALICE_DN, 1001)['error_num'])->toBe($error_num);
})->with([
	'bind refused, then accepted'                   => ['first up', 8],
	'accepted, then unreachable'                    => ['up down', 8],
	'accepted, then bind refused'                   => ['up first', 8],
	'accepted, then bind refused, then unreachable' => ['up first down', 8],
	'bind refused, then accepted, then unreachable' => ['first up down', 8],
	'accepted, then bind refused for access'        => ['nogroup denied', 12],
	'group not compared, then bind refused'         => ['nogroup first', 12],
	'bind refused for access, then bind refused'    => ['denied first', 1],
	'bind refused, then bind refused for access'    => ['first denied', 8],
]);

test('an accepted password decides authentication in every order of the list', function () : void {
	Directory::$group_require = 'on';

	$other = [];

	foreach (list_orders(['up', 'first', 'denied', 'down']) as $list) {
		if (!str_contains($list, 'up')) {
			continue;
		}

		Directory::listen($list);

		$found = [cacti_ldap_auth('alice', 'right-password', ALICE_DN)['error_num'], domains_ldap_auth('alice', 'right-password', ALICE_DN, 1001)['error_num']];

		if ($found !== [8, 8]) {
			$other[$list] = $found;
		}
	}

	expect($other)->toBe([]);
});

test('a password that no server accepts is refused in every order of the list', function () : void {
	Directory::$group_require = 'on';

	$other = [];

	foreach (list_orders(['up', 'first', 'nogroup', 'down']) as $list) {
		if ($list === 'down') {
			continue;
		}

		Directory::listen($list);

		$found = [cacti_ldap_auth('alice', 'wrong-password', ALICE_DN)['error_num'], domains_ldap_auth('alice', 'wrong-password', ALICE_DN, 1001)['error_num']];

		if ($found !== [1, 1]) {
			$other[$list] = $found;
		}
	}

	expect($other)->toBe([]);
});

test('every server of a list is given the passwords as the first server got them', function (string $method) : void {
	// an attempt decodes HTML entities once; the first server is unreachable, so the second one is asked
	Directory::$servers['up']   = [SEARCH_DN => 's&lt;x', ALICE_DN => 'p&lt;w'];
	Directory::$search_password = 's&amp;lt;x';

	$result = Directory::signIn($method, 'down up', 'alice', 'p&amp;lt;w');
	$binds  = array_map(static fn (array $bind) : array => [(string) parse_url($bind[0], PHP_URL_HOST), $bind[2]], CactiLdapRecorder::calls('ldap_bind'));

	expect($binds)->toBe([['down', 's&lt;x'], ['up', 's&lt;x'], ['down', 'p&lt;w'], ['up', 'p&lt;w']])
		->and($result)->toBe(['signed_in' => true, 'message' => '', 'lockouts' => 0, 'notices' => [], 'critical' => 0]);
})->with(METHODS);

test('the name and email lookup of a domain gives every server the search password as the first server got it', function () : void {
	Directory::$servers['up']   = [SEARCH_DN => 's&lt;x', ALICE_DN => 'right-password'];
	Directory::$search_password = 's&amp;lt;x';
	Directory::listen('down up');

	$response = domains_ldap_search_cn('alice', ['displayName', 'mail'], 1001);
	$binds    = array_map(static fn (array $bind) : array => [(string) parse_url($bind[0], PHP_URL_HOST), $bind[2]], CactiLdapRecorder::calls('ldap_bind'));

	expect($binds)->toBe([['down', 's&lt;x'], ['up', 's&lt;x']])
		->and($response['error_num'])->toBe(0);
});
