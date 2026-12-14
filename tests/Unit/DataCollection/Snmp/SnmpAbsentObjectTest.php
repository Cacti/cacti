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
 * as ipCidrRouteNumber.  When the SNMP extension reports "No Such Object" for
 * one, cacti_snmp_get() must return U without a WARNING in the Cacti log, while
 * a timeout or any other failure is still logged.  The real function runs here;
 * only the extension call is replaced through its native_get parameter.
 */

$root = dirname(__DIR__, 4);

(function () use ($root) {
	global $config;

	$config['include_path'] = $root . '/include';
	$config['base_path']    = $root;

	require_once $root . '/lib/snmp.php';
})();

/**
 * Path of the log file the poll writes to.
 *
 * @return string The path.
 */
function snmp_absent_log_path() {
	return sys_get_temp_dir() . '/cacti-snmp-absent-' . getmypid() . '.log';
}

/**
 * Poll one object with the extension answer queued, and read back the log.
 *
 * @param mixed  $result  What the extension returns.
 * @param string $warning Warning the extension raises first.
 *
 * @return array The value returned and the Cacti log text written during the poll.
 */
function snmp_absent_poll($result, $warning = '') {
	global $config;

	$log = snmp_absent_log_path();

	if (is_file($log)) {
		unlink($log);
	}

	$GLOBALS['snmp_absent_saved'] = array($config['php_snmp_support'], $config['config_options_array']);

	$config['php_snmp_support']     = true;
	$config['config_options_array'] = array(
		'path_cactilog'   => $log,
		'log_destination' => 1,
		'log_verbosity'   => POLLER_VERBOSITY_LOW,
		'snmp_retries'    => 0
	);

	$value = cacti_snmp_get('192.0.2.1', 'public', '1.3.6.1.2.1.4.24.3.0', 2, '', '', '', '', '', '', 161, 500, 0, 'SNMP', '', SNMP_STRING_OUTPUT_GUESS,
		function() use ($result, $warning) {
			if ($warning !== '') {
				trigger_error($warning, E_USER_WARNING);
			}

			return $result;
		});

	return array($value, is_file($log) ? file_get_contents($log) : '');
}

afterEach(function () {
	global $config;

	if (isset($GLOBALS['snmp_absent_saved'])) {
		list($config['php_snmp_support'], $config['config_options_array']) = $GLOBALS['snmp_absent_saved'];

		unset($GLOBALS['snmp_absent_saved']);
	}

	if (is_file(snmp_absent_log_path())) {
		unlink(snmp_absent_log_path());
	}
});

test('a device without the object reads U and is not logged as a warning', function ($warning) {
	list($value, $logged) = snmp_absent_poll(false, $warning);

	expect($value)->toBe('U')
		->and($logged)->toBe('');
})->with(array(
	'no such object'   => array("snmp2_get(): Error in packet at 'iso.3.6.1.2.1.4.24.3.0': No Such Object available on this agent at this OID"),
	'no such instance' => array('snmp2_get(): No Such Instance currently exists at this OID'),
	'end of mib'       => array('snmp2_get(): Error in packet at \'iso.3.6.1.2.1.4.24.3.0\': No more variables left in this MIB View (It is past the end of the MIB tree)')
));

test('a value from the device is returned unchanged', function () {
	list($value, $logged) = snmp_absent_poll('INTEGER: 42');

	expect($value)->toBe('42')
		->and($logged)->toBe('');
});

test('a real failure still reads U and is logged as a warning with its reason', function ($warning, $reason) {
	list($value, $logged) = snmp_absent_poll(false, $warning);

	expect($value)->toBe('U')
		->and($logged)->toContain("WARNING: SNMP Error:'" . $reason . "', Device:'192.0.2.1', OID:'1.3.6.1.2.1.4.24.3.0'");
})->with(array(
	'timeout'        => array('snmp2_get(): No response from 192.0.2.1:161', 'snmp2_get(): No response from 192.0.2.1:161'),
	'authentication' => array('snmp2_get(): Authentication failure (incorrect password, community or key)', 'snmp2_get(): Authentication failure (incorrect password, community or key)'),
	'no message'     => array('', '')
));

test('the SNMP warning handler is removed after each poll', function () {
	snmp_absent_poll(false, 'snmp2_get(): No Such Object available on this agent at this OID');

	$seen = array();

	set_error_handler(function($level, $message) use (&$seen) {
		$seen[] = $message;

		return true;
	});
	trigger_error('after', E_USER_WARNING);
	restore_error_handler();

	expect($seen)->toBe(array('after'));
});
