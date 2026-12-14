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
 * The MikroTik templates poll objects that many devices do not implement, such
 * as ipCidrRouteNumber.  A device that answers "No Such Object" must read as U
 * without a WARNING in the Cacti log, while a timeout must still be logged.
 *
 * The real cacti_snmp_get() and ss_mikrotik_snmpget() run here.  Only the SNMP
 * extension functions are replaced, and only when the extension is not loaded,
 * so the extension's warning can be raised on demand.
 */

namespace CactiMikrotikSnmpgetFixture;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 2) . '/Helpers/SnmpExtensionStub.php';

/**
 * Return the device row the script reads.
 *
 * @return array The device row.
 */
function db_fetch_row_prepared() {
	return array(
		'hostname' => '192.0.2.1', 'snmp_community' => 'public', 'snmp_version' => '2',
		'snmp_username' => '', 'snmp_password' => '', 'snmp_auth_protocol' => '',
		'snmp_priv_passphrase' => '', 'snmp_priv_protocol' => '', 'snmp_context' => '',
		'snmp_port' => '161', 'snmp_timeout' => '500', 'max_oids' => '10', 'snmp_engine_id' => ''
	);
}

$root = dirname(__DIR__, 3);

(function () use ($root) {
	global $config;

	$config['include_path'] = $root . '/include';
	$config['base_path']    = $root;

	require_once $root . '/lib/snmp.php';
})();

// The script resolves db_fetch_row_prepared() in this namespace and
// cacti_snmp_get() in the real library.
\cacti_fixture_source_function($root . '/scripts/ss_mikrotik_snmpget.php', 'ss_mikrotik_snmpget', __NAMESPACE__);

/**
 * Poll one object with the device answer queued, as the data input does.
 *
 * @param mixed  $result  What the extension returns.
 * @param string $warning Warning the extension raises first.
 *
 * @return array The script output and the Cacti log text written during the poll.
 */
function mikrotik_snmpget_poll($result, $warning = '') {
	global $config;

	$log = sys_get_temp_dir() . '/cacti-mikrotik-snmpget-' . getmypid() . '.log';

	if (is_file($log)) {
		unlink($log);
	}

	$saved = array($config['php_snmp_support'], $config['config_options_array']);

	$config['php_snmp_support']    = true;
	$config['config_options_array'] = array(
		'path_cactilog'   => $log,
		'log_destination' => 1,
		'log_verbosity'   => POLLER_VERBOSITY_LOW,
		'snmp_retries'    => 0
	);

	$GLOBALS['snmp_extension_stub'] = array('result' => $result, 'warning' => $warning);

	try {
		$value = ss_mikrotik_snmpget(1, '1.3.6.1.2.1.4.24.3.0');
	} finally {
		list($config['php_snmp_support'], $config['config_options_array']) = $saved;
	}

	$logged = is_file($log) ? file_get_contents($log) : '';

	if (is_file($log)) {
		unlink($log);
	}

	return array($value, $logged);
}

test('a device without the object reads U and is not logged as a warning', function ($warning) {
	list($value, $logged) = mikrotik_snmpget_poll(false, $warning);

	expect($value)->toBe('U')
		->and($logged)->toBe('');
})->skip(function_exists('snmpget'), 'the SNMP extension is loaded, so its functions cannot be replaced')->with(array(
	'no such object'   => array("snmp2_get(): Error in packet at 'iso.3.6.1.2.1.4.24.3.0': No Such Object available on this agent at this OID"),
	'no such instance' => array('snmp2_get(): No Such Instance currently exists at this OID'),
	'end of mib'       => array('snmp2_get(): No more variables left in this MIB View (It is past the end of the MIB tree)')
));

test('a value from the device is returned unchanged', function () {
	list($value, $logged) = mikrotik_snmpget_poll('INTEGER: 42');

	expect($value)->toBe('42')
		->and($logged)->toBe('');
})->skip(function_exists('snmpget'), 'the SNMP extension is loaded, so its functions cannot be replaced');

test('a real failure still reads U and is logged as a warning', function ($warning) {
	list($value, $logged) = mikrotik_snmpget_poll(false, $warning);

	expect($value)->toBe('U')
		->and($logged)->toContain("WARNING: SNMP Error:'")
		->and($logged)->toContain("Device:'192.0.2.1', OID:'1.3.6.1.2.1.4.24.3.0'");
})->skip(function_exists('snmpget'), 'the SNMP extension is loaded, so its functions cannot be replaced')->with(array(
	'timeout'        => array('snmp2_get(): No response from 192.0.2.1:161'),
	'authentication' => array('snmp2_get(): Authentication failure (incorrect password, community or key)'),
	'no message'     => array('')
));

test('the SNMP warning handler is removed after each poll', function () {
	mikrotik_snmpget_poll(false, 'snmp2_get(): No Such Object available on this agent at this OID');

	$seen = array();

	set_error_handler(function($level, $message) use (&$seen) {
		$seen[] = $message;

		return true;
	});
	trigger_error('after', E_USER_WARNING);
	restore_error_handler();

	expect($seen)->toBe(array('after'));
})->skip(function_exists('snmpget'), 'the SNMP extension is loaded, so its functions cannot be replaced');
