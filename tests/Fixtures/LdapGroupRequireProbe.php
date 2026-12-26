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
 * Calls the unchanged cacti_ldap_auth() of lib/ldap.php with each documented
 * and legacy spelling of $group_require, with the Ldap class replaced by a
 * recorder, and prints whether the group check was requested.
 */

namespace {
	if (PHP_SAPI !== 'cli') {
		http_response_code(404);

		exit;
	}

	// Started before the source slice loads, so a run for the changed-line gates credits it to lib/ldap.php.
	require dirname(__DIR__, 2) . '/tests/Helpers/RequestCoverage.php';
	require dirname(__DIR__, 2) . '/tests/Helpers/SourceSlice.php';
}

namespace Cacti\Tests\LdapGroupRequire {
	final class Ldap {
		public string $username          = '';
		public string $password          = '';
		public string $dn                = '';
		public string $host              = '';
		public int $port                 = 389;
		public int $port_ssl             = 636;
		public int $version              = 3;
		public int $encryption           = 0;
		public int $referrals            = 0;
		public bool $group_require       = false;
		public string $group_dn          = '';
		public string $group_attrib      = '';
		public int $group_member_type    = 1;

		/** @return array<string, mixed> */
		public function Authenticate() : array {
			return ['error_num' => 0, 'group_require' => $this->group_require];
		}
	}

	\cacti_fixture_source_function(dirname(__DIR__, 2) . '/lib/ldap.php', 'cacti_ldap_auth', __NAMESPACE__);

	$result = [];

	foreach (['string 1' => '1', 'integer 1' => 1, 'true' => true, 'on' => 'on', 'false' => false, 'empty string' => '', 'integer 0' => 0, 'string 0' => '0'] as $label => $value) {
		$result[$label] = cacti_ldap_auth('alice', 'secret', '', 'ldap.example.org', 389, 636, 3, 0, 0, $value, 'cn=staff,dc=example,dc=org', 'member', 1)['group_require'];
	}

	// The default leaves the group out.
	$result['default'] = cacti_ldap_auth('alice', 'secret', '', 'ldap.example.org')['group_require'];

	print json_encode($result, JSON_THROW_ON_ERROR) . "\n";
}
