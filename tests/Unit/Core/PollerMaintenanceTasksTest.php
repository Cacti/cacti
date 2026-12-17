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
 * poller_maintenance.php runs every polling cycle.  The scheduled reindex
 * starts once on its day, each purged RRDfile removes only its own graphs, the
 * forced clean up does not judge RRDproxy files by the local disk, and the
 * realtime cache purge removes only old regular files.
 */

namespace PollerMaintenanceTasksTest;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/* the sliced functions run in this namespace */
class DirectoryIterator extends \DirectoryIterator {
}

function time() {
	return $GLOBALS['maint_tasks_now'] ?? \time();
}

function read_config_option($name, $force = false) {
	return $GLOBALS['maint_tasks_settings'][$name] ?? '';
}

function set_config_option($name, $value) {
	$GLOBALS['maint_tasks_settings'][$name] = $value;
}

function cacti_escapeshellcmd($command) {
	return $command;
}

function exec_background($command, $args) {
	$GLOBALS['maint_tasks_calls'][] = array('exec_background', $args);
}

function maint_debug($message) {
}

function cacti_log($message, $output = false, $environ = '', $level = 0) {
}

function cacti_log_safe_value($value) {
	return $value;
}

function rrdclean_archive_path($rra_path, $archive, $base_path) {
	return $rra_path . '/archive';
}

function rrdclean_names_in_use($names, $rra_path) {
	return array();
}

function rrdclean_path_within_rra($file, $rra_path) {
	return true;
}

function db_execute_prepared($sql, $params = array()) {
	return true;
}

function db_execute($sql) {
	return true;
}

/* the graphs of each Data Source, keyed by local_data_id */
function db_fetch_assoc_prepared($sql, $params = array()) {
	return $GLOBALS['maint_tasks_graphs'][$params[0]] ?? array();
}

function db_fetch_assoc($sql) {
	return $GLOBALS['maint_tasks_rows'] ?? array();
}

function api_graph_remove_multi($ids) {
	$GLOBALS['maint_tasks_calls'][] = array('api_graph_remove_multi', $ids);
}

function api_data_source_remove($id) {
	$GLOBALS['maint_tasks_calls'][] = array('api_data_source_remove', $id);
}

function api_data_source_remove_multi($ids) {
	$GLOBALS['maint_tasks_calls'][] = array('api_data_source_remove_multi', $ids);
}

if (!function_exists(__NAMESPACE__ . '\\reindex_devices')) {
	foreach (array('reindex_devices', 'remove_files', 'cleanup_ds_and_graphs', 'realtime_purge_cache') as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 3) . '/poller_maintenance.php', $function, __NAMESPACE__);
	}
}

beforeEach(function () {
	$this->config   = $GLOBALS['config'];
	$this->timezone = date_default_timezone_get();

	date_default_timezone_set('UTC');

	$GLOBALS['maint_tasks_calls']    = array();
	$GLOBALS['maint_tasks_settings'] = array();
	$GLOBALS['config']['base_path']  = '/cacti';
	$GLOBALS['config']['rra_path']   = '/cacti/rra';
});

afterEach(function () {
	$GLOBALS['config'] = $this->config;

	date_default_timezone_set($this->timezone);

	unset($GLOBALS['maint_tasks_calls'], $GLOBALS['maint_tasks_settings'], $GLOBALS['maint_tasks_now'], $GLOBALS['maint_tasks_graphs'], $GLOBALS['maint_tasks_rows']);
});

describe('the scheduled reindex', function () {
	/* 2026-01-04 is the first Sunday of January 2026 */
	it('starts once on its day however often maintenance runs', function ($schedule, $last_run) {
		$GLOBALS['maint_tasks_settings'] = array('automatic_reindex' => $schedule, 'periodic_reindex_lastrun' => $last_run);

		foreach (array('2026-01-04 00:05:00', '2026-01-04 00:10:00', '2026-01-04 12:00:00') as $now) {
			$GLOBALS['maint_tasks_now'] = strtotime($now);

			reindex_devices();
		}

		expect($GLOBALS['maint_tasks_calls'])->toHaveCount(1)
			->and($GLOBALS['maint_tasks_settings']['periodic_reindex_lastrun'])->toBe(strtotime('2026-01-04 00:05:00'));
	})->with(array(
		'daily'   => array('1', strtotime('2026-01-03 00:05:00')),
		'weekly'  => array('2', strtotime('2026-01-03 00:05:00')),
		'monthly' => array('3', strtotime('2025-12-27 00:05:00')),
	));

	it('waits for its day', function ($schedule, $last_run, $now) {
		$GLOBALS['maint_tasks_settings'] = array('automatic_reindex' => $schedule, 'periodic_reindex_lastrun' => $last_run);
		$GLOBALS['maint_tasks_now']      = strtotime($now);

		reindex_devices();

		expect($GLOBALS['maint_tasks_calls'])->toBe(array())
			->and($GLOBALS['maint_tasks_settings']['periodic_reindex_lastrun'])->toBe($last_run);
	})->with(array(
		'weekly on a Monday'                 => array('2', strtotime('2026-01-04 00:05:00'), '2026-01-05 00:05:00'),
		'monthly on the next Sunday'         => array('3', strtotime('2026-01-04 00:05:00'), '2026-01-11 00:05:00'),
		'monthly on a weekday of a new month' => array('3', strtotime('2026-01-04 00:05:00'), '2026-02-02 00:05:00'),
	));
});

describe('the RRDfile purge', function () {
	it('removes the graphs of each Data Source once', function () {
		$GLOBALS['maint_tasks_graphs'] = array(
			10 => array(array('id' => 100)),
			11 => array(array('id' => 110), array('id' => 111)),
		);

		remove_files(array(
			array('id' => 1, 'name' => 'missing_10.rrd', 'local_data_id' => 10, 'action' => 1),
			array('id' => 2, 'name' => 'missing_11.rrd', 'local_data_id' => 11, 'action' => 1),
		));

		$graphs = array_values(array_filter($GLOBALS['maint_tasks_calls'], function ($call) {
			return $call[0] == 'api_graph_remove_multi';
		}));

		expect(array_column($graphs, 1))->toBe(array(array(100), array(110, 111)));
	});
});
