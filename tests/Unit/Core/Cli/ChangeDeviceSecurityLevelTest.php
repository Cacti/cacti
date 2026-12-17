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
 * cli/change_device.php --security-level: the help text, the option value
 * conversion, and device validation, including a legacy SNMPv3 device whose
 * stored auth protocol is empty (#8594).
 */

namespace ChangeDeviceSecurityLevelTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function get_cacti_cli_version() {
	return '1.2.x';
}

function db_fetch_row_prepared($sql, $params = array()) {
	return array();
}

if (!function_exists(__NAMESPACE__ . '\\display_help')) {
	\cacti_fixture_source_functions_in_place(dirname(__DIR__, 4) . '/cli/change_device.php', __NAMESPACE__);
}

/**
 * Run a script function and keep what it printed.
 *
 * @param callable $callback The call
 *
 * @return array The returned value and the printed text
 */
function captured(callable $callback) {
	ob_start();

	try {
		$value = $callback();
	} finally {
		$output = ob_get_clean();
	}

	return array('value' => $value, 'output' => $output);
}

/**
 * Validate a stored SNMPv3 device with the script's own validation.
 *
 * @param array $device    Stored columns that differ from the default device
 * @param array $overrides The command line overrides
 *
 * @return array The validated host or false, and the printed text
 */
function validate_snmpv3_device($device, $overrides) {
	$host = array_merge(array(
		'id'                   => 5,
		'description'          => 'router',
		'hostname'             => '192.0.2.5',
		'host_template_id'     => 1,
		'snmp_version'         => 3,
		'site_id'              => 0,
		'poller_id'            => 0,
		'snmp_port'            => 161,
		'snmp_timeout'         => 500,
		'device_threads'       => 1,
		'snmp_username'        => 'monitor',
		'snmp_password'        => '',
		'snmp_auth_protocol'   => '',
		'snmp_priv_protocol'   => '',
		'snmp_priv_passphrase' => '',
	), $device);

	return captured(function () use ($host, $overrides) {
		return load_and_validate_device(5, $overrides, array(1 => 'Generic'), $host);
	});
}

test('--help documents that --security-level takes precedence over the protocols', function () {
	$help = captured(function () {
		display_help();
	})['output'];

	expect($help)->toContain('Cacti Change Device Utility, Version 1.2.x')
		->and($help)->toContain('[--security-level=] [--username= --password=] [--authproto=]')
		->and($help)->toContain("--security-level takes precedence over --authproto and --privproto:\n")
		->and($help)->toContain("noAuthNoPriv sets both protocols to [None] and clears the password and\n")
		->and($help)->toContain("the resulting settings, privacy first: a priv protocol other than [None]\n")
		->and($help)->toContain("[None] with a password is authNoPriv, and anything else is noAuthNoPriv.\n")
		->and($help)->toContain("    --security-level, or --privproto=[None].\n\n")
		->and($help)->toContain('Supported columns: id, description, ip, template, community, version, notes, location, site, poller, disable, external-id, security-level, username, password, authproto, privproto, privpass, context, engineid, port, timeout, ping_timeout, threads, avail, ping_method, ping_port, ping_retries, max_oids, bulk_walk.');
});

test('every override maps to its host column and documented range', function () {
	$definitions = device_override_definitions();

	expect($definitions['security-level'])->toBe(array('key' => 'snmp_security_level'))
		->and($definitions['authproto'])->toBe(array('key' => 'snmp_auth_protocol'))
		->and($definitions['privproto'])->toBe(array('key' => 'snmp_priv_protocol'))
		->and($definitions['port'])->toBe(array('key' => 'snmp_port', 'min' => 1, 'max' => 65534))
		->and($definitions['bulk_walk'])->toBe(array('key' => 'bulk_walk_size', 'min' => 1, 'max' => 60, 'allow' => array(-1)))
		->and($definitions)->toHaveCount(30);
});

test('--security-level values are case insensitive and unknown levels are rejected', function ($level, $expected, $output) {
	expect(captured(function () use ($level) {
		return convert_override_value('security-level', $level);
	}))->toBe(array('value' => $expected, 'output' => $output));
})->with(array(
	'noAuthNoPriv' => array('noAuthNoPriv', 'noauthnopriv', ''),
	'AUTHNOPRIV'   => array('AUTHNOPRIV', 'authnopriv', ''),
	'authPriv'     => array('authPriv', 'authpriv', ''),
	'auth'         => array('auth', false, "ERROR: Invalid security level (auth). Valid values are noAuthNoPriv, authNoPriv, or authPriv.\n"),
));

test('a legacy SNMPv3 device with an empty auth protocol and no password is explained', function () {
	expect(validate_snmpv3_device(array(), array()))->toBe(array(
		'value'  => false,
		'output' => "ERROR: The device has no SNMPv3 auth protocol.  Supply --authproto with --password, or use --security-level=noAuthNoPriv\n",
	));
});

test('--security-level=noAuthNoPriv repairs a legacy device with an empty auth protocol', function () {
	$result = validate_snmpv3_device(array(), array('snmp_security_level' => 'noauthnopriv'));

	expect($result['output'])->toBe('')
		->and($result['value']['snmp_auth_protocol'])->toBe('[None]')
		->and($result['value']['snmp_priv_protocol'])->toBe('[None]')
		->and($result['value']['snmp_password'])->toBe('')
		->and($result['value']['snmp_priv_passphrase'])->toBe('')
		->and($result['value'])->not->toHaveKey('snmp_security_level');
});

test('--authproto with --password repairs a legacy device with an empty auth protocol', function () {
	$result = validate_snmpv3_device(array(), array('snmp_auth_protocol' => 'SHA', 'snmp_password' => 'authSecret1', 'snmp_priv_protocol' => '[None]'));

	expect($result['output'])->toBe('')
		->and($result['value']['snmp_auth_protocol'])->toBe('SHA')
		->and($result['value']['snmp_password'])->toBe('authSecret1');
});

test('--security-level=authNoPriv requires an auth protocol and clears privacy', function () {
	$missing = validate_snmpv3_device(array(), array('snmp_security_level' => 'authnopriv'));
	$valid   = validate_snmpv3_device(
		array('snmp_priv_protocol' => 'AES128', 'snmp_priv_passphrase' => 'privSecret1'),
		array('snmp_security_level' => 'authnopriv', 'snmp_auth_protocol' => 'SHA', 'snmp_password' => 'authSecret1')
	);

	expect($missing)->toBe(array('value' => false, 'output' => "ERROR: For SNMP security level authNoPriv, you must supply an auth protocol other than [None]\n"))
		->and($valid['output'])->toBe('')
		->and($valid['value']['snmp_auth_protocol'])->toBe('SHA')
		->and($valid['value']['snmp_priv_protocol'])->toBe('[None]')
		->and($valid['value']['snmp_priv_passphrase'])->toBe('');
});

test('--security-level is rejected below SNMP version 3', function () {
	expect(validate_snmpv3_device(array('snmp_version' => 2), array('snmp_security_level' => 'authpriv')))->toBe(array(
		'value'  => false,
		'output' => "ERROR: --security-level is only valid with SNMP version 3\n",
	));
});
