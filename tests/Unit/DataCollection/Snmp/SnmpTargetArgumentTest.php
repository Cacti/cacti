<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The Net-SNMP binaries read their options before the agent argument. Each
 * binary run ends its options with '--', so the agent reaches them as an
 * agent whatever the stored hostname looks like. A stub binary records the
 * argv it receives.
 */

if (!defined('SNMP_POLLER')) {
	define('SNMP_POLLER', 'SNMP');
}

if (!function_exists('cacti_snmp_validate_oid')) {
	$config['php_snmp_support'] = false;
	$config['include_path']     = dirname(__DIR__, 4) . '/include';

	require_once dirname(__DIR__, 4) . '/lib/snmp.php';
}

beforeEach(function () {
	global $config;

	$this->snmpTargetConfig  = $config;
	$this->snmpTargetSession = array_key_exists('_SESSION', $GLOBALS) ? array($_SESSION) : array();
	unset($_SESSION);

	$this->snmpTargetDir = sys_get_temp_dir() . '/cacti-target-stub-' . getmypid();

	if (!is_dir($this->snmpTargetDir)) {
		mkdir($this->snmpTargetDir, 0700, true);
	}

	file_put_contents($this->snmpTargetDir . '/snmp', "#!/bin/sh\nprintf '%s\\n' \"\$@\" > '" . $this->snmpTargetDir . "/args'\n");
	chmod($this->snmpTargetDir . '/snmp', 0700);

	$config['is_web']           = false;
	$config['php_snmp_support'] = false;

	foreach (array('path_snmpget', 'path_snmpgetnext', 'path_snmpwalk', 'path_snmpbulkwalk') as $option) {
		$config['config_options_array'][$option] = $this->snmpTargetDir . '/snmp';
	}

	$config['config_options_array']['oid_increasing_check_disable'] = '';
	$config['config_options_array']['log_verbosity']                = POLLER_VERBOSITY_NONE;
});

afterEach(function () {
	global $config;

	$config = $this->snmpTargetConfig;

	if (count($this->snmpTargetSession)) {
		$_SESSION = $this->snmpTargetSession[0];
	}

	@unlink($this->snmpTargetDir . '/args');
	@unlink($this->snmpTargetDir . '/snmp');
	@rmdir($this->snmpTargetDir);
});

test('every binary operation ends its options before the agent', function ($type) {
	$hostname = '-device.example';

	switch ($type) {
		case 'get':
			cacti_snmp_get($hostname, 'public', '.1.3.6.1.2.1.1.3.0', 2, '', '', '', '', '', '', 161, 500, 0);
			break;
		case 'getnext':
			cacti_snmp_getnext($hostname, 'public', '.1.3.6.1.2.1.1.3.0', 2, '', '', '', '', '', '', 161, 500, 0);
			break;
		case 'walk':
			cacti_snmp_walk($hostname, 'public', '.1.3.6.1.2.1.1', 1, '', '', '', '', '', '', 161, 500, 0);
			break;
		case 'bulkwalk':
			cacti_snmp_walk($hostname, 'public', '.1.3.6.1.2.1.1', 2, '', '', '', '', '', '', 161, 500, 0, 10);
			break;
	}

	$args = file_exists($this->snmpTargetDir . '/args') ? file($this->snmpTargetDir . '/args', FILE_IGNORE_NEW_LINES) : null;

	expect($args)->not->toBeNull('the stub binary must have run');

	$end = array_search('--', $args, true);

	expect($end)->not->toBeFalse()
		->and(array_slice($args, $end + 1))->toBe(array('-device.example:161', $type == 'get' || $type == 'getnext' ? '.1.3.6.1.2.1.1.3.0' : '.1.3.6.1.2.1.1'));
})->with(array('get', 'getnext', 'walk', 'bulkwalk'))
	->skip(PHP_OS_FAMILY === 'Windows', 'the stub binary is a POSIX shell script');
