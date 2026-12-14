<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the checked-in ss_netsnmp_lmsensors() query path with SNMP answers that
 * are not numbers and checks that each reading is left empty, so no arithmetic
 * is attempted on it (which throws a TypeError on PHP 8). The SNMP calls are
 * intercepted inside this namespace; nothing else is replaced.
 *
 *   php LmSensorsFailedReading.php
 */

namespace CactiLmSensorsFailedReadingFixture;

if (PHP_SAPI !== 'cli') {
	exit;
}

$root = dirname(__DIR__, 3);

require $root . '/tests/Helpers/RequestCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return array_fill_keys([
		'hostname', 'snmp_community', 'snmp_version', 'snmp_username',
		'snmp_password', 'snmp_auth_protocol', 'snmp_priv_passphrase',
		'snmp_priv_protocol', 'snmp_context', 'snmp_port', 'snmp_timeout',
		'snmp_retries', 'snmp_engine_id', 'max_oids'
	], '1');
}

function read_config_option(string $name) : string {
	return '';
}

function cacti_log(string $message, bool $output = false, string $facility = 'SYSTEM', int $level = 2) : void {
}

function ss_netsnmp_lmsensors_is_vhost() : bool {
	return false;
}

function call_user_func_array(callable|string $callback, array $args) : mixed {
	if ($callback === 'cacti_snmp_walk') {
		return [['oid' => $args[2] . '.1', 'value' => '1']];
	}

	return $GLOBALS['lmsensors_raw'];
}

\cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_sizeof', __NAMESPACE__);
\cacti_fixture_source_function($root . '/scripts/ss_netsnmp_lmsensors.php', 'ss_netsnmp_lmsensors', __NAMESPACE__);

$checked = 0;

foreach (['voltage', 'temperature', 'fan'] as $type) {
	foreach (['', 'No Such Instance currently exists at this OID', 'not numeric'] as $raw) {
		$GLOBALS['lmsensors_raw'] = $raw;

		ob_start();

		try {
			ss_netsnmp_lmsensors(1, $type, 'query', 'sensorreading');
			$output = ob_get_contents();
		} finally {
			ob_end_clean();
		}

		if ($output !== '1:' . PHP_EOL) {
			throw new \RuntimeException("A failed $type reading '$raw' printed " . json_encode($output));
		}
		$checked++;
	}
}

print json_encode(['failed_readings' => $checked]);
