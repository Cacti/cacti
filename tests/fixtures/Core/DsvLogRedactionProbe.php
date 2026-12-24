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
 * Runs the unchanged dsv_log() for each [message, data] pair in the JSON argument, with
 * the Data Source trace on, and prints the lines it hands to cacti_log().
 *
 *   php DsvLogRedactionProbe.php '[["host",{"snmp_password":"secret"}]]'
 */

namespace CactiDsvLogRedaction;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

define('POLLER_VERBOSITY_LOW', 2);

foreach (array('dsv_log', 'dsv_log_secret_fields', 'dsv_log_secrets', 'dsv_log_redact', 'dsv_log_mask', 'dsv_log_mask_values', 'cacti_is_sensitive_key') as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/functions.php', $function, __NAMESPACE__);
}

function read_config_option($name) {
	return $name == 'data_source_trace' ? 'on' : '';
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = 0) {
	$GLOBALS['dsv_lines'][] = $environ . ' ' . $message;
}

$GLOBALS['dsv_lines'] = array();

foreach (json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR) as $call) {
	dsv_log($call[0], $call[1]);
}

print json_encode($GLOBALS['dsv_lines']);
