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

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

beforeAll(function () {
	$GLOBALS['automation_snmp_credentials'] = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/AutomationSnmpCredentialsProbe.php');
});

test('a device that answers no snmp option keeps no credentials from the options tried', function () {
	expect($GLOBALS['automation_snmp_credentials']['silent'])->toBe([
		'up'             => false,
		'snmp_version'   => '',
		'snmp_community' => '',
		'snmp_username'  => '',
		'snmp_password'  => '',
	]);
});

test('a device keeps the credentials of the snmp option that answered', function () {
	expect($GLOBALS['automation_snmp_credentials']['second'])->toBe([
		'up'             => true,
		'snmp_version'   => 3,
		'snmp_community' => '',
		'snmp_username'  => 'admin',
		'snmp_password'  => 'secret',
	]);
});
