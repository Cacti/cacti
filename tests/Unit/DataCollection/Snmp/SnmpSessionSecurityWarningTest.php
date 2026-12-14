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
 * cacti_snmp_session() captures the warning SNMP::setSecurity() raises when it rejects the
 * settings, so the Cacti error handler never receives it and the caller gets false with
 * a fixed message. The real extension runs here; a recording handler stands in for
 * CactiErrorHandler().
 */

$root = dirname(__DIR__, 4);

(function () use ($root) {
	global $config;

	// lib/snmp.php declares the native session class only when this is set at first include
	$config['php_snmp_support'] = true;
	$config['include_path']     = $root . '/include';
	$config['base_path']    = $root;

	require_once $root . '/lib/snmp.php';
})();

/**
 * Opens an SNMPv3 session with the given settings and records every message
 * that reaches the error handler installed before the call.
 *
 * @param string $auth_pass The authentication setting.
 * @param string $priv_pass The privacy setting.
 *
 * @return array The session returned, the messages the handler saw and $snmp_error.
 */
function snmp_security_session($auth_pass, $priv_pass) {
	global $config, $snmp_error;

	$saved = array($config['php_snmp_support'] ?? null, $config['config_options_array'] ?? null);

	$config['php_snmp_support']     = true;
	$config['config_options_array'] = array('oid_increasing_check_disable' => '');

	$seen       = array();
	$snmp_error = '';

	set_error_handler(function($level, $message) use (&$seen) {
		$seen[] = $message;

		return true;
	});

	try {
		$session = cacti_snmp_session('192.0.2.1', '', 3, 'probe', $auth_pass, 'SHA', $priv_pass, 'AES', '', '', 161, 100, 0);
	} finally {
		restore_error_handler();

		list($config['php_snmp_support'], $config['config_options_array']) = $saved;
	}

	return array($session, $seen, $snmp_error);
}

test('an SNMPv3 session that cannot be secured returns false with a fixed message', function ($auth_pass, $priv_pass, $input) {
	list($session, $seen, $error) = snmp_security_session($auth_pass, $priv_pass);

	expect($session)->toBeFalse()
		->and($seen)->toBe(array())
		->and($error)->not->toContain($input)
		->and($error)->toContain('were rejected');
})->with(array(
	'authentication' => array('aShort7', 'privpass1', 'aShort7'),
	'privacy'        => array('authpass1', 'pShort7', 'pShort7')
))->skip(!class_exists('SNMP') || !class_exists('CactiSnmpNativeSession'), 'the native SNMP session class is not available');

test('a valid SNMPv3 configuration still opens a session without a warning', function () {
	list($session, $seen, $error) = snmp_security_session('authpass1', 'privpass1');

	expect($session)->toBeObject()
		->and($seen)->toBe(array())
		->and($error)->toBe('');
})->skip(!class_exists('SNMP') || !class_exists('CactiSnmpNativeSession'), 'the native SNMP session class is not available');
