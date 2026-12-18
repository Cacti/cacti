<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * A device whose SNMP version has no argument vector (an unknown version
 * number) must read as the failure sentinel 'U' from every single-object
 * call, as other failures do, and not as null.
 */

if (!defined('SNMP_POLLER')) {
	define('SNMP_POLLER', 'SNMP');
}

(function () {
	global $config;

	$root = dirname(__DIR__, 4);

	$config['include_path'] = $root . '/include';
	$config['base_path']    = $root;

	require_once $root . '/lib/snmp.php';
})();

test('a get on an unsupported SNMP version reads U', function (string $function) {
	global $config;

	$config['php_snmp_support']     = false;
	$config['is_web']               = false;
	$config['config_options_array'] = array('snmp_retries' => 0, 'path_snmpget' => '/nonexistent/snmpget', 'path_snmpgetnext' => '/nonexistent/snmpgetnext', 'log_verbosity' => POLLER_VERBOSITY_NONE);

	expect($function('192.0.2.1', 'public', '.1.3.6.1.2.1.1.3.0', '4', '', '', '', '', '', '', 161, 500, 0))->toBe('U');
})->with(array('cacti_snmp_get', 'cacti_snmp_get_raw', 'cacti_snmp_getnext'));

test('a walk on an unsupported SNMP version reads an empty array', function () {
	global $config;

	$config['php_snmp_support']     = false;
	$config['config_options_array'] = array('snmp_retries' => 0, 'path_snmpbulkwalk' => '/nonexistent/snmpbulkwalk', 'path_snmpwalk' => '/nonexistent/snmpwalk', 'log_verbosity' => POLLER_VERBOSITY_NONE);

	expect(cacti_snmp_walk('192.0.2.1', 'public', '.1.3.6.1.2.1.2.2.1.1', '4', '', '', '', '', '', '', 161, 500, 0, 10))->toBe(array());
});
