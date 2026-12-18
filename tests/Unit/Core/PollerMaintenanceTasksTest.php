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
 * forced clean up does not judge RRDproxy files by the local disk and removes no
 * Data Source because its RRDfile is missing, and the
 * realtime cache purge removes only old regular files.
 */

namespace PollerMaintenanceTasksTest;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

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

/* the data_template_data row of each Data Source, keyed by local_data_id */
function db_fetch_row_prepared($sql, $params = array()) {
	foreach ($GLOBALS['maint_tasks_rows'] ?? array() as $row) {
		if ($row['local_data_id'] == $params[0]) {
			return array('name' => $row['name_cache'], 'data_source_path' => $row['data_source_path']);
		}
	}

	return array();
}

/* the real one names the file after the device and the Data Source */
function generate_data_source_path($local_data_id) {
	return '<path_rra>/' . $local_data_id . '_gen.rrd';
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

	/* resolves the stored path the way the poller does */
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/functions.php', 'get_data_source_path', __NAMESPACE__);
}

beforeEach(function () {
	$this->config   = $GLOBALS['config'];
	$this->timezone = date_default_timezone_get();

	date_default_timezone_set('UTC');

	$GLOBALS['maint_tasks_calls']         = array();
	$GLOBALS['maint_tasks_settings']      = array();
	$GLOBALS['config']['base_path']       = '/cacti';
	$GLOBALS['config']['rra_path']        = '/cacti/rra';
	$GLOBALS['config']['cacti_server_os'] = 'unix';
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

	it('starts again on its next day', function ($schedule, $last_run, $days) {
		$GLOBALS['maint_tasks_settings'] = array('automatic_reindex' => $schedule, 'periodic_reindex_lastrun' => $last_run);

		foreach ($days as $now) {
			$GLOBALS['maint_tasks_now'] = strtotime($now);

			reindex_devices();
		}

		expect($GLOBALS['maint_tasks_calls'])->toHaveCount(2)
			->and($GLOBALS['maint_tasks_settings']['periodic_reindex_lastrun'])->toBe(strtotime($days[2]));
	})->with(array(
		'weekly on the following Sunday'     => array('2', strtotime('2026-01-03 00:05:00'), array('2026-01-04 00:05:00', '2026-01-04 00:10:00', '2026-01-11 00:05:00', '2026-01-11 00:10:00')),
		'monthly on the next month\'s Sunday' => array('3', strtotime('2025-12-27 00:05:00'), array('2026-01-04 00:05:00', '2026-01-04 00:10:00', '2026-02-01 00:05:00', '2026-02-01 00:10:00')),
	));

	it('starts the reindex script from a base path with spaces', function () {
		$GLOBALS['config']['base_path']       = "/opt/cacti install/it's here";
		$GLOBALS['maint_tasks_settings']      = array('automatic_reindex' => '1', 'periodic_reindex_lastrun' => strtotime('2026-01-03 00:05:00'));
		$GLOBALS['maint_tasks_now']           = strtotime('2026-01-04 00:05:00');

		reindex_devices();

		/* let the shell split the arguments, as exec_background() does */
		exec('printf "%s\\n" ' . $GLOBALS['maint_tasks_calls'][0][1], $received, $status);

		expect($status)->toBe(0)
			->and($received)->toBe(array("/opt/cacti install/it's here/cli/poller_reindex_hosts.php", '--id=all', '--qid=all'));
	});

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

	it('does not judge RRDproxy files by the local disk when forced', function () {
		$GLOBALS['maint_tasks_settings'] = array('storage_location' => '1');
		$GLOBALS['maint_tasks_rows']     = array(
			array('local_data_id' => 10, 'name_cache' => 'Traffic', 'data_source_path' => '<path_rra>/traffic_10.rrd'),
		);

		expect(cleanup_ds_and_graphs())->toBe(array())
			->and($GLOBALS['maint_tasks_calls'])->toBe(array());
	});

	it('finds a local Data Source without an RRDfile and keeps it', function ($id, $stored, $file, $exists) {
		$root = sys_get_temp_dir() . '/cacti-ds-path-' . bin2hex(random_bytes(4));
		$rra  = $root . '/rra';
		$out  = $root . '/elsewhere';

		mkdir($rra, 0700, true);
		mkdir($out);

		/* a subdirectory of the RRA directory can be a link to another disk */
		symlink($out, $rra . '/linked');

		/* each case has its own id, the path of a Data Source is cached for the process */
		$id   += $exists ? 0 : 100;
		$paths = array('{rra}' => $rra, '{out}' => $out);

		$GLOBALS['config']['rra_path'] = $rra;
		$GLOBALS['maint_tasks_rows']   = array(
			array('local_data_id' => $id, 'name_cache' => 'Traffic', 'data_source_path' => strtr(sprintf($stored, $id), $paths)),
		);

		if ($exists) {
			file_put_contents(strtr(sprintf($file, $id), $paths), 'x');
		}

		try {
			$missing = cleanup_ds_and_graphs();
		} finally {
			array_map('unlink', array_merge(glob($rra . '/*'), glob($out . '/*')));
			rmdir($rra);
			rmdir($out);
			rmdir($root);
		}

		expect($missing)->toBe($exists ? array() : array($id))
			->and($GLOBALS['maint_tasks_calls'])->toBe(array());
	})->with(array(
		'a placeholder path'                          => array(21, '<path_rra>/traffic_%d.rrd', '{rra}/traffic_%d.rrd'),
		'an empty path, generated'                    => array(22, '', '{rra}/%d_gen.rrd'),
		'a bare file name'                            => array(23, 'traffic_%d.rrd', '{rra}/traffic_%d.rrd'),
		'a path elsewhere, file at the generated one' => array(24, '{out}/elsewhere_%d.rrd', '{rra}/%d_gen.rrd'),
		'a path elsewhere, file at the stored one'    => array(25, '{out}/elsewhere_%d.rrd', '{out}/elsewhere_%d.rrd'),
		'a path through a linked subdirectory'        => array(26, '<path_rra>/linked/traffic_%d.rrd', '{out}/traffic_%d.rrd'),
	))->with(array(
		'file present' => true,
		'file missing' => false,
	));
});

describe('the realtime cache purge', function () {
	beforeEach(function () {
		$this->root  = sys_get_temp_dir() . '/cacti-realtime-' . bin2hex(random_bytes(4));
		$this->cache = $this->root . '/cache';
		$this->other = $this->root . '/other';

		mkdir($this->cache, 0700, true);
		mkdir($this->other);

		$GLOBALS['maint_tasks_settings'] = array('realtime_cache_path' => $this->cache);
	});

	afterEach(function () {
		foreach (array($this->cache, $this->other) as $dir) {
			foreach (array_diff(scandir($dir), array('.', '..')) as $entry) {
				is_dir("$dir/$entry") && !is_link("$dir/$entry") ? rmdir("$dir/$entry") : unlink("$dir/$entry");
			}

			rmdir($dir);
		}

		rmdir($this->root);
	});

	it('removes old graph and RRD files only', function () {
		$old = \time() - 7300;

		foreach (array('old.png', 'old.rrd', 'new.png', 'old.txt') as $file) {
			file_put_contents($this->cache . '/' . $file, 'x');
		}

		foreach (array('old.png', 'old.rrd', 'old.txt') as $file) {
			touch($this->cache . '/' . $file, $old);
		}

		realtime_purge_cache();

		expect(array_values(array_diff(scandir($this->cache), array('.', '..'))))->toBe(array('new.png', 'old.txt'));
	});

	it('removes an old link but not its target, and leaves directories alone', function () {
		$old = \time() - 7300;

		mkdir($this->cache . '/dir.png');
		touch($this->cache . '/dir.png', $old);
		file_put_contents($this->other . '/target.png', 'x');
		touch($this->other . '/target.png', $old);
		symlink($this->other . '/target.png', $this->cache . '/link.png');

		$warnings = array();

		set_error_handler(function ($errno, $message) use (&$warnings) {
			$warnings[] = $message;

			return true;
		});

		try {
			realtime_purge_cache();
		} finally {
			restore_error_handler();
		}

		expect($warnings)->toBe(array())
			->and(is_dir($this->cache . '/dir.png'))->toBeTrue()
			->and(is_link($this->cache . '/link.png'))->toBeFalse()
			->and(is_file($this->other . '/target.png'))->toBeTrue();
	});
});

describe('the forced clean up of Data Sources without an RRDfile', function () {
	it('removes no Data Source or graph for a missing RRDfile, whether or not the poller collects it', function () {
		$result = \cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/MaintenanceCleanupProbe.php');

		expect($result)->toBe(array('missing' => array(1, 2), 'calls' => array()));
	});

	it('lists the Data Sources without an RRDfile once, and only with --force --debug', function (string $force, string $debug, array $calls) {
		$result = \cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/MaintenanceCleanupProbe.php', array('main', $force, $debug));

		expect($result['calls'])->toBe($calls);
	})->with(array(
		'--force --debug' => array('1', '1', array('rrdfile_purge:true', 'cleanup_ds_and_graphs')),
		'--force'         => array('1', '0', array('rrdfile_purge:true')),
		'--debug'         => array('0', '1', array('rrdfile_purge:false')),
	));

	it('does not look for Data Sources without an RRDfile after each purged batch', function () {
		$result = \cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/MaintenanceCleanupProbe.php', array('purge'));

		expect($result['calls'])->toBe(array('remove_files:queued_9.rrd'));
	});
});