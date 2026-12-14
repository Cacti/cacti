<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Loads dsstats_poller_output() of lib/dsstats.php with a database that answers
 * from $GLOBALS['dsstats_output_sources'] and records each statement that writes
 * in $GLOBALS['dsstats_output_writes'].
 */

namespace DsstatsPollerOutputFixture;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/dsstats.php', 'dsstats_format_sql_numeric', __NAMESPACE__);

function db_qstr($value) {
	return "'" . addslashes($value) . "'";
}

function read_config_option($name, $force = false) {
	return ($name == 'dsstats_enable' ? 'on' : 300);
}

function read_poller_interval($force = false) {
	return 300;
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function cacti_log($message, $output = false, $environ = 'CMDPHP') {
	$GLOBALS['dsstats_output_log'][] = $message;
}

function dsstats_error_handler($errno, $errmsg, $filename, $linenum, $vars = array()) {
	throw new \ErrorException($errmsg, 0, $errno, $filename, $linenum);
}

function db_fetch_assoc($sql) {
	$lasts = strpos($sql, 'data_source_stats_hourly_last') !== false;

	if (strpos($sql, 'data_source_type_id') === false && !$lasts) {
		return array();
	}

	$rows = array();
	$ids  = preg_match('/WHERE (?:dtr\.)?local_data_id IN \(([0-9, ]+)\)/', $sql, $match) === 1 ? array_flip(explode(', ', $match[1])) : null;

	foreach ($GLOBALS['dsstats_output_sources'] as $row) {
		if ($ids === null || isset($ids[$row['local_data_id']])) {
			$rows[] = $lasts ? array('local_data_id' => $row['local_data_id'], 'rrd_name' => $row['data_source_name'], 'value' => $row['last_value']) : $row;
		}
	}

	return $rows;
}

function db_fetch_row_prepared($sql, $params = array()) {
	foreach ($GLOBALS['dsstats_output_sources'] as $row) {
		if ($row['local_data_id'] == $params[0] && (!isset($params[1]) || strcasecmp($row['data_source_name'], $params[1]) == 0)) {
			return $row;
		}
	}

	return array();
}

function db_fetch_cell_prepared($sql, $params = array()) {
	foreach ($GLOBALS['dsstats_output_sources'] as $row) {
		if ($row['local_data_id'] == $params[0] && (!isset($params[1]) || $row['data_source_name'] == $params[1])) {
			if (strpos($sql, 'rrd_step') !== false) {
				return $row['rrd_step'];
			}

			return strpos($sql, 'data_source_type_id') !== false ? $row['data_source_type_id'] : $row['last_value'];
		}
	}

	return '';
}

function db_execute($sql) {
	$GLOBALS['dsstats_output_writes'][] = $sql;

	return true;
}

$source = file_get_contents(dirname(__DIR__, 3) . '/lib/dsstats.php');

if ($source === false || preg_match('/^function dsstats_poller_output\(.*?^}\R/ms', $source, $matches) !== 1) {
	throw new \RuntimeException('Unable to extract dsstats_poller_output().');
}

$temporary = tempnam(sys_get_temp_dir(), 'dsstats-source-');
file_put_contents($temporary, '<?php namespace DsstatsPollerOutputFixture;' . str_replace("set_error_handler('dsstats_error_handler')", "set_error_handler('DsstatsPollerOutputFixture\\\\dsstats_error_handler')", $matches[0]));

try {
	require $temporary;
} finally {
	unlink($temporary);
}
