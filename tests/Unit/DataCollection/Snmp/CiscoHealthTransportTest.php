<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The Cisco health collector reads with its own copy of the get. A device that
 * names its transport, such as tcp:192.0.2.1, must reach the Net-SNMP binary
 * there as it does in cacti_snmp_get(), not the procedural ext-snmp call.
 */

namespace Cacti\Test\CiscoHealthTransport;

if (!defined('SNMP_POLLER')) {
	define('SNMP_POLLER', 'SNMP');
}

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

(function () {
	global $config;

	$root = dirname(__DIR__, 4);

	$config['php_snmp_support'] = true;
	$config['include_path']     = $root . '/include';
	$config['base_path']        = $root;

	require_once $root . '/lib/snmp.php';
})();

\cacti_fixture_source_function(dirname(__DIR__, 4) . '/scripts/ss_cisco_health.php', 'cisco_health_snmp_get_raw', __NAMESPACE__);

/* the binary run is replaced by a recorder */
function cisco_health_binary_get($command, $timeout, $version, $numeric) {
	$GLOBALS['cisco_health_binary_calls'][] = $command;

	return '42';
}

/* the binary transport writes a debug line into the session when one is open, which needs the
 * localization helpers; another test can leave $_SESSION set, so these run without one */
beforeEach(function () {
	$this->snmpTransportSession = array_key_exists('_SESSION', $GLOBALS) ? array($_SESSION) : array();
	unset($_SESSION);
});

afterEach(function () {
	if (count($this->snmpTransportSession)) {
		$_SESSION = $this->snmpTransportSession[0];
	}
});

beforeEach(function () {
	global $config;

	$GLOBALS['cisco_health_binary_calls'] = array();
	$config['php_snmp_support']           = true;
	$config['config_options_array']       = array('path_snmpget' => '/usr/bin/snmpget', 'path_snmpbulkwalk' => '/nonexistent', 'snmp_retries' => 0, 'log_verbosity' => POLLER_VERBOSITY_NONE);
});

test('a hostname with a transport is read with the binary', function ($hostname) {
	set_error_handler(static fn () => true);

	try {
		$value = cisco_health_snmp_get_raw($hostname, 'public', '.1.3.6.1.2.1.1.3.0', 2, '', '', '', '', '', '', 161, 200, 1);
	} finally {
		restore_error_handler();
	}

	expect($value)->toBe('42')
		->and($GLOBALS['cisco_health_binary_calls'])->toHaveCount(1);
})->with(array('tcp:192.0.2.1', 'udp6:[2001:db8::1]', 'TCP:device.example'));

test('a hostname without a transport stays on the extension', function () {
	/* the extension warns that nothing answered */
	set_error_handler(static fn () => true);

	try {
		cisco_health_snmp_get_raw('127.0.0.1', 'public', '.1.3.6.1.2.1.1.3.0', 2, '', '', '', '', '', '', 1, 200, 0);
	} finally {
		restore_error_handler();
	}

	expect($GLOBALS['cisco_health_binary_calls'])->toBe(array());
})->skip(!function_exists('snmp2_get'), 'ext-snmp is not loaded');

test('the binary read ends its options before the agent', function ($hostname, $target) {
	global $config;

	$config['php_snmp_support'] = false;

	cisco_health_snmp_get_raw($hostname, 'public', '.1.3.6.1.2.1.1.3.0', 2, '', '', '', '', '', '', 161, 200, 1);

	$command = $GLOBALS['cisco_health_binary_calls'][0] ?? array();
	$agent   = array_search($target, $command, true);

	expect($agent)->not->toBeFalse()
		->and($command[$agent - 1])->toBe('--');
})->with(array(
	'IPv4'         => array('192.0.2.1', '192.0.2.1:161'),
	'leading dash' => array('-device.example', '-device.example:161'),
	'tcp'          => array('tcp:192.0.2.1', 'tcp:192.0.2.1:161'),
));
