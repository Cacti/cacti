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
 * cacti_ldap_auth() and cacti_ldap_search_dn() walk a space delimited server
 * list. An attempt changes the object it runs on: the credentials are decoded
 * in place and a connection that failed to start is kept. Each server must
 * therefore start from the values the caller supplied, or a later server is
 * given altered credentials or is never contacted.
 */

namespace LdapServerFailoverStateTest;

/**
 * Stands in for the Ldap class and changes itself the way an attempt does.
 */
#[\AllowDynamicProperties]
class Ldap {
	public string $host     = '';
	public string $username = '';
	public string $password = '';
	public bool $connected  = false;

	public function Authenticate() : array {
		return $this->attempt();
	}

	public function Search() : array {
		return $this->attempt();
	}

	private function attempt() : array {
		// a connection kept from an earlier attempt answers for this one
		$host = $this->connected ? 'kept connection' : $this->host;

		$this->connected = true;
		$this->username  = html_entity_decode($this->username);
		$this->password  = html_entity_decode($this->password);

		$GLOBALS['ldap_failover_attempts'][] = [$host, $this->username, $this->password];

		return ['error_num' => in_array($host, $GLOBALS['ldap_failover_up'], true) ? 0 : 9, 'dn' => ''];
	}
}

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/ldap.php', 'cacti_ldap_auth', __NAMESPACE__);
cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/ldap.php', 'cacti_ldap_search_dn', __NAMESPACE__);

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('ldap_failover_attempts', 'ldap_failover_up');
});

beforeEach(function () : void {
	$GLOBALS['ldap_failover_attempts'] = [];
	$GLOBALS['ldap_failover_up']       = ['second'];
});

test('authentication gives every server the credentials the caller supplied', function () : void {
	$response = cacti_ldap_auth('a&amp;amp;b', 'p&amp;lt;w', 'cn=<username>', 'first second');

	expect($response['error_num'])->toBe(0)
		->and($GLOBALS['ldap_failover_attempts'])->toBe([
			['first', 'a&amp;b', 'p&lt;w'],
			['second', 'a&amp;b', 'p&lt;w'],
		]);
});

test('the DN search gives every server the username the caller supplied', function () : void {
	$response = cacti_ldap_search_dn('a&amp;amp;b', 'cn=<username>', 'first second');

	expect($response['error_num'])->toBe(0)
		->and($GLOBALS['ldap_failover_attempts'])->toBe([
			['first', 'a&amp;b', ''],
			['second', 'a&amp;b', ''],
		]);
});

test('the last error is returned when no server answers', function () : void {
	$GLOBALS['ldap_failover_up'] = [];

	expect(cacti_ldap_auth('user', 'secret', 'cn=<username>', 'first second')['error_num'])->toBe(9)
		->and(array_column($GLOBALS['ldap_failover_attempts'], 0))->toBe(['first', 'second']);
});

afterEach(function () : void {
	$this->restoreGlobals();
});
