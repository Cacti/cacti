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
 * PHP 8.3 deprecates ldap_connect($host, $port). Ldap::Connect() must open
 * every Server(s) entry with the one-argument URI form, log the URI and set
 * its options on the connection it opened. The unchanged class runs with its
 * directory calls answered by CactiLdapRecorder.
 */

require_once dirname(__DIR__, 2) . '/Helpers/LdapRecorder.php';

beforeEach(function () {
	if (!extension_loaded('ldap')) {
		$this->markTestSkipped('the ldap extension provides the LDAP_OPT_* constants');
	}

	CactiLdapRecorder::reset([], ['ldap_network_timeout' => '7', 'ldap_bind_timeout' => '9']);
});

function ldap_connect_uri_open(string $host, int $encryption) : array {
	$ldap = CactiLdapRecorder::ldap([
		'username'   => 'user',
		'host'       => $host,
		'port'       => '389',
		'port_ssl'   => '636',
		'encryption' => $encryption,
		'version'    => '3',
		'referrals'  => '0',
	]);

	return $ldap->Connect();
}

test('each Server(s) entry is opened with one URI argument', function (string $host, int $encryption, string $uri) {
	$result = ldap_connect_uri_open($host, $encryption);

	expect($result['output'])->toBe([])
		->and(CactiLdapRecorder::calls('ldap_connect'))->toBe([[$uri]])
		->and(CactiLdapRecorder::$log)->toContain('LDAP: Connect using ' . $uri);
})->with([
	'host name, None'     => ['dc.example.test', 0, 'ldap://dc.example.test:389'], // NOSONAR plain ldap:// is the admin-selected None transport
	'host name, SSL'      => ['dc.example.test', 1, 'ldaps://dc.example.test:636'],
	'IPv6, StartTLS'      => ['2001:db8::10', 2, 'ldap://[2001:db8::10]:389'], // NOSONAR StartTLS upgrades the plain connection
	'ldap URI, SSL'       => ['ldap://dc.example.test:3269', 1, 'ldaps://dc.example.test:3269'],
	'host with its port'  => ['dc.example.test:3389', 0, 'ldap://dc.example.test:3389'], // NOSONAR plain ldap:// is the admin-selected None transport
]);

test('the timeouts reach the connection as integers', function () {
	ldap_connect_uri_open('dc.example.test', 0);

	$options = array_column(CactiLdapRecorder::calls('ldap_set_option'), 2, 1);

	expect($options[LDAP_OPT_NETWORK_TIMEOUT])->toBe(7)
		->and($options[LDAP_OPT_TIMEOUT])->toBe(9)
		->and($options[LDAP_OPT_PROTOCOL_VERSION])->toBe('3');
});

test('StartTLS runs on the opened connection and a failure closes it', function () {
	CactiLdapRecorder::reset(['ldap_start_tls' => false]);

	$result = ldap_connect_uri_open('dc.example.test', 2);

	expect($result['output']['error_num'])->toBeGreaterThan(0)
		->and(CactiLdapRecorder::calls('ldap_start_tls'))->toBe([['ldap-connection']])
		->and(CactiLdapRecorder::calls('ldap_close'))->toBe([['ldap-connection']]);
});
