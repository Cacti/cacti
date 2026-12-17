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

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('cacti_ldap_auth() requires the group for every documented way of asking for it', function () {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/LdapGroupRequireProbe.php');

	expect($result)->toBe([
		'string 1'     => true,
		'integer 1'    => true,
		'true'         => true,
		'on'           => true,
		'false'        => false,
		'empty string' => false,
		'integer 0'    => false,
		'string 0'     => false,
		'default'      => false,
	]);
});
