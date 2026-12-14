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
 */

namespace CactiMikrotikSnmpgetFixture;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

foreach (['SNMP_METHOD_PHP' => 1, 'SNMP_POLLER' => 'SNMP', 'SNMP_STRING_OUTPUT_GUESS' => 1, 'POLLER_VERBOSITY_DEBUG' => 5] as $name => $value) {
	if (!defined($name)) {
		define($name, $value);
	}
}

$GLOBALS['banned_snmp_strings'] = array('End of MIB', 'No Such', 'No more');

/**
 * Stand-in for the SNMP extension: emit the queued warning like the extension
 * does, then return the queued result.
 *
 * @return mixed The queued result.
 */
function mikrotik_snmp_native() {
	$native = $GLOBALS['mikrotik_snmp_native'];

	if ($native['warning'] !== '') {
		trigger_error($native['warning'], E_USER_WARNING);
	}

	return $native['result'];
}

function snmp2_get() {
	return mikrotik_snmp_native();
}

function cacti_snmp_options_sanitize() {
	return true;
}

function snmp_get_method() {
	return SNMP_METHOD_PHP;
}

function snmp_set_quick_print() {
}

function snmp_format_agent($hostname) {
	return $hostname;
}

function format_snmp_string($string) {
	return trim($string);
}

function cacti_log($message, $output = false, $environ = '', $level = '') {
	$GLOBALS['mikrotik_snmp_logs'][] = array($message, $level);
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function read_config_option() {
	return 0;
}

function db_fetch_row_prepared() {
	return array(
		'hostname' => '192.0.2.1', 'snmp_community' => 'public', 'snmp_version' => '2',
		'snmp_username' => '', 'snmp_password' => '', 'snmp_auth_protocol' => '',
		'snmp_priv_passphrase' => '', 'snmp_priv_protocol' => '', 'snmp_context' => '',
		'snmp_port' => '161', 'snmp_timeout' => '500', 'max_oids' => '10', 'snmp_engine_id' => ''
	);
}

$root = dirname(__DIR__, 3);

\cacti_fixture_source_function($root . '/lib/snmp.php', 'cacti_snmp_get', __NAMESPACE__);
\cacti_fixture_source_function($root . '/scripts/ss_mikrotik_snmpget.php', 'ss_mikrotik_snmpget', __NAMESPACE__);

/**
 * Poll one object with the device answer queued, as the data input does.
 *
 * @param mixed  $result  What the extension returns.
 * @param string $warning Warning the extension raises first.
 *
 * @return string What the script prints for the data source.
 */
function mikrotik_snmpget_poll($result, $warning = '') {
	global $config;

	$directory = sys_get_temp_dir() . '/cacti-mikrotik-snmpget-' . getmypid();

	if (!is_dir($directory . '/lib')) {
		mkdir($directory . '/lib', 0777, true);
		file_put_contents($directory . '/lib/snmp.php', '<?php');
	}

	$config['base_path']                = $directory;
	$GLOBALS['mikrotik_snmp_logs']      = array();
	$GLOBALS['mikrotik_snmp_native']    = array('result' => $result, 'warning' => $warning);

	return ss_mikrotik_snmpget(1, '1.3.6.1.2.1.4.24.3.0');
}

/**
 * Collect the logged messages that Cacti would show at the default verbosity.
 *
 * @return array The messages.
 */
function mikrotik_snmpget_visible_logs() {
	$visible = array();

	foreach ($GLOBALS['mikrotik_snmp_logs'] as $entry) {
		if ($entry[1] === '') {
			$visible[] = $entry[0];
		}
	}

	return $visible;
}

test('a device without the object reads U and is not logged as a warning', function (string $warning) {
	expect(mikrotik_snmpget_poll(false, $warning))->toBe('U')
		->and(mikrotik_snmpget_visible_logs())->toBe(array());
})->with(array(
	'no such object'   => array("snmp2_get(): Error in packet at 'iso.3.6.1.2.1.4.24.3.0': No Such Object available on this agent at this OID"),
	'no such instance' => array('snmp2_get(): No Such Instance currently exists at this OID'),
	'end of mib'       => array('snmp2_get(): No more variables left in this MIB View (It is past the end of the MIB tree)')
));

test('the skipped absent-object reading is kept at debug verbosity', function () {
	mikrotik_snmpget_poll(false, 'snmp2_get(): No Such Object available on this agent at this OID');

	expect($GLOBALS['mikrotik_snmp_logs'])->toHaveCount(1)
		->and($GLOBALS['mikrotik_snmp_logs'][0][1])->toBe(POLLER_VERBOSITY_DEBUG);
});

test('a value from the device is returned unchanged', function () {
	expect(mikrotik_snmpget_poll('42'))->toBe('42')
		->and(mikrotik_snmpget_poll('0'))->toBe('0')
		->and($GLOBALS['mikrotik_snmp_logs'])->toBe(array());
});

test('a real failure still reads U and is logged as a warning', function (string $warning) {
	expect(mikrotik_snmpget_poll(false, $warning))->toBe('U')
		->and(mikrotik_snmpget_visible_logs())->toHaveCount(1)
		->and(mikrotik_snmpget_visible_logs()[0])->toStartWith('WARNING: SNMP Error:')
		->and(mikrotik_snmpget_visible_logs()[0])->toContain("Device:'192.0.2.1', OID:'1.3.6.1.2.1.4.24.3.0'");
})->with(array(
	'timeout'        => array('snmp2_get(): No response from 192.0.2.1:161'),
	'authentication' => array('snmp2_get(): Authentication failure (incorrect password, community or key)'),
	'no message'     => array('')
));

test('the SNMP warning handler is removed after each request', function () {
	mikrotik_snmpget_poll(false, 'snmp2_get(): No Such Object available on this agent at this OID');

	$seen    = array();
	$handler = set_error_handler(function($level, $message) use (&$seen) {
		$seen[] = $message;

		return true;
	});
	trigger_error('after', E_USER_WARNING);
	restore_error_handler();

	expect($seen)->toBe(array('after'));
});
