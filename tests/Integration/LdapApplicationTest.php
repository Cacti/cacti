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
 * From the LDAP settings to the connection: an Ldap object built from the
 * saved Server(s), port and encryption settings opens the URI that
 * cacti_ldap_server_uri() gives for them. The unchanged class runs with its
 * directory calls answered by CactiLdapRecorder.
 */

require_once dirname(__DIR__) . '/Helpers/LdapRecorder.php';

test('the saved LDAP settings open the URI cacti_ldap_server_uri() builds', function (string $server, string $encryption, string $uri) {
	if (!extension_loaded('ldap')) {
		$this->markTestSkipped('the ldap extension provides the LDAP_OPT_* constants');
	}

	CactiLdapRecorder::load(CactiLdapRecorder::TEST_NAMESPACE);
	CactiLdapRecorder::reset([], [
		'ldap_server'     => $server,
		'ldap_port'       => '389',
		'ldap_port_ssl'   => '636',
		'ldap_encryption' => $encryption,
		'ldap_version'    => '3',
		'ldap_referrals'  => '0',
	]);

	$ldap           = new \CactiLdapUnderTest\Ldap();
	$ldap->username = 'user';
	$result         = $ldap->Connect();

	expect(\CactiLdapUnderTest\cacti_ldap_server_uri($server, 389, 636, (int) $encryption))->toBe($uri)
		->and($result['output'])->toBe([])
		->and(CactiLdapRecorder::calls('ldap_connect'))->toBe([[$uri]]);
})->with([
	'IPv6 address, SSL'           => ['2001:db8::10', '1', 'ldaps://[2001:db8::10]:636'],
	'two-server list entry, None' => ['ldap://dc1.example.test ldap://dc2.example.test', '0', 'ldap://dc1.example.test ldap://dc2.example.test'], // NOSONAR a configured URI is passed through unchanged
	'ldaps URI, None'             => ['ldaps://dc.example.test:3269', '0', 'ldaps://dc.example.test:3269'],
]);
