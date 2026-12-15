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
 * Runs the unchanged recovery block of poller_recovery.php for a Remote Data
 * Collector whose database answers the reads given in order, with false as
 * db_fetch_cell() and db_fetch_assoc_prepared() answer on error. "owned" lists
 * the Data Sources the main server still assigns to the collector, or is false
 * when that could not be read. The reads also answer the check of the others'
 * data_local rows and Device collectors. Prints whether the transfer failed, how often
 * the collector was set online, and the rows sent and removed.
 *
 *   php BoostRecoveryProbe.php '{"reads":["2026-01-01 00:00:00",[...],null],"owned":[11]}'
 */

namespace BoostRecoveryProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
$reads    = $scenario['reads'];
$writes   = array();
$sent     = array();
$deleted  = array();
$log      = array();

function db_fetch_cell(...$arguments) {
	return array_shift($GLOBALS['reads']);
}

function db_fetch_assoc_prepared(...$arguments) {
	return array_shift($GLOBALS['reads']);
}

function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['writes'][] = preg_replace('/\s+/', ' ', trim($sql));

	return true;
}

function poller_push_reindex_data_to_poller(...$arguments) {
}

function admin_notifications_recover($local_conn, $main_conn, $poller_id) {
	return empty($GLOBALS['scenario']['notifications_fail']);
}

function cacti_log($message, ...$arguments) {
	$GLOBALS['log'][] = $message;
}

function cacti_sizeof($array) {
	return is_array($array) ? count($array) : 0;
}

function sleep($seconds) {
	if ($GLOBALS['reads'] === array()) {
		throw new \RuntimeException('the recovery reads the same rows forever');
	}
}

function boost_poller_owned_local_data_ids($local_data_ids, $poller_id, $conn = false) {
	$owned = $GLOBALS['scenario']['owned'] ?? array();

	return $owned === false ? false : array_values(array_intersect($local_data_ids, $owned));
}

function db_qstr($value, $conn = false) {
	return "'" . $value . "'";
}

function boost_flush_output_batch($tuples, $conn = false) {
	$GLOBALS['sent'] = array_merge($GLOBALS['sent'], $tuples);

	return true;
}

function recovery_delete_acknowledged_rows($rows, $conn) {
	if (!empty($GLOBALS['scenario']['delete_fails'])) {
		return false;
	}

	$GLOBALS['deleted'] = array_merge($GLOBALS['deleted'], array_column($rows, 'local_data_id'));

	return true;
}

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/poller_recovery.php', 'recovery_reassigned_local_data_ids', __NAMESPACE__);

$result = \cacti_fixture_source_block(
	dirname(__DIR__, 3) . '/poller_recovery.php',
	__NAMESPACE__,
	'/^(if \(\$run\) \{\n\t\$my_pid.*?^\})(?= else \{\n\tdebug\(\'Recovery process still running)/ms',
	array(
		'run'              => true,
		'poller_id'        => 2,
		'record_limit'     => 10,
		'sleep_time'       => 1,
		'transfer_failed'  => false,
		'records_inserted' => 0,
		'local_db_cnn_id'  => false,
		'remote_db_cnn_id' => false,
	)
);

print json_encode(array(
	'failed'  => $result['transfer_failed'],
	'online'  => count(preg_grep('/SET status = 2/', $writes)),
	'sent'    => $sent,
	'deleted' => $deleted,
	'log'     => $log,
));
