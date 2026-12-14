<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Reads device statistics through the script server function for a device
 * with an uptime, one that never reported one and one with no failed polls,
 * and prints each value as JSON.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';

$root = dirname(__DIR__, 3);

$called_by_script_server = true;

$GLOBALS['probe_hosts'] = array(
	1 => array('snmp_sysUpTimeInstance' => '0', 'failed_polls' => '0'),
	2 => array('snmp_sysUpTimeInstance' => '122203300', 'failed_polls' => '3'),
);

function db_fetch_cell_prepared($sql, $params = array()) {
	preg_match('/SELECT (\w+)/', $sql, $match);

	return $GLOBALS['probe_hosts'][$params[0]][$match[1]] ?? '';
}

require $root . '/scripts/ss_hstats.php';

print json_encode(array(
	'no_uptime'     => ss_hstats(1, 'uptime'),
	'uptime'        => ss_hstats(2, 'uptime'),
	'no_failures'   => ss_hstats(1, 'failed_polls'),
	'missing_host'  => ss_hstats(9, 'uptime'),
));
