<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The Net-SNMP binaries read their options before the agent argument. Each
 * binary command ends its options with '--', so the agent reaches them as an
 * agent whatever the stored hostname looks like. A stub binary records the
 * argv the shell hands it.
 */

if (!defined('SNMP_POLLER')) {
	define('SNMP_POLLER', 'SNMP');
}

require_once dirname(__DIR__, 4) . '/lib/snmp.php';

beforeEach(function () : void {
	global $config;

	$this->snmpTargetConfig  = $config;
	$this->snmpTargetSession = array_key_exists('_SESSION', $GLOBALS) ? [$_SESSION] : [];
	unset($_SESSION);

	$this->snmpTargetDir = sys_get_temp_dir() . '/cacti-target-stub-' . getmypid();

	if (!is_dir($this->snmpTargetDir)) {
		mkdir($this->snmpTargetDir, 0700, true);
	}

	file_put_contents($this->snmpTargetDir . '/snmp', "#!/bin/sh\nprintf '%s\\n' \"\$@\" > '" . $this->snmpTargetDir . "/args'\n");
	chmod($this->snmpTargetDir . '/snmp', 0700);

	foreach (['path_snmpget', 'path_snmpgetnext', 'path_snmpwalk', 'path_snmpbulkwalk'] as $option) {
		$config['config_options_array'][$option] = $this->snmpTargetDir . '/snmp';
	}

	$config['config_options_array']['oid_increasing_check_disable'] = '';
});

afterEach(function () : void {
	global $config;

	$config = $this->snmpTargetConfig;

	if (count($this->snmpTargetSession)) {
		$_SESSION = $this->snmpTargetSession[0];
	}

	@unlink($this->snmpTargetDir . '/args');
	@unlink($this->snmpTargetDir . '/snmp');
	@rmdir($this->snmpTargetDir);
});

test('every binary operation ends its options before the agent', function (string $type) : void {
	$hostname = '-device.example';
	$oid      = $type === 'walk' || $type === 'bulkwalk' ? '.1.3.6.1.2.1.1' : '.1.3.6.1.2.1.1.3.0';

	/* a hex value is always read with the binary */
	set_error_handler(static fn () : bool => true);

	try {
		match ($type) {
			'get'      => cacti_snmp_get($hostname, 'public', $oid, 2, port: 161, timeout_ms: 500, retries: 0, value_output_format: SNMP_STRING_OUTPUT_HEX),
			'get_raw'  => cacti_snmp_get_raw($hostname, 'public', $oid, 2, port: 161, timeout_ms: 500, retries: 0, value_output_format: SNMP_STRING_OUTPUT_HEX),
			'getnext'  => cacti_snmp_getnext($hostname, 'public', $oid, 2, port: 161, timeout_ms: 500, retries: 0, value_output_format: SNMP_STRING_OUTPUT_HEX),
			'walk'     => cacti_snmp_walk($hostname, 'public', $oid, 1, port: 161, timeout_ms: 500, retries: 0, value_output_format: SNMP_STRING_OUTPUT_HEX),
			'bulkwalk' => cacti_snmp_walk($hostname, 'public', $oid, 2, port: 161, timeout_ms: 500, retries: 0, bulk_walk_size: 10, value_output_format: SNMP_STRING_OUTPUT_HEX),
		};
	} finally {
		restore_error_handler();
	}

	$args = file_exists($this->snmpTargetDir . '/args') ? file($this->snmpTargetDir . '/args', FILE_IGNORE_NEW_LINES) : null;

	expect($args)->not->toBeNull('the stub binary must have run');

	$end = array_search('--', $args, true);

	expect($end)->not->toBeFalse()
		->and(array_slice($args, $end + 1))->toBe(['-device.example:161', $oid]);
})->with(['get', 'get_raw', 'getnext', 'walk', 'bulkwalk'])
	->skip(PHP_OS_FAMILY === 'Windows', 'the stub binary is a POSIX shell script');
