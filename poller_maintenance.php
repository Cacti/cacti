#!/usr/bin/env php
<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require(__DIR__ . '/include/cli_check.php');
require_once($config['library_path'] . '/api_data_source.php');
require_once($config['library_path'] . '/api_device.php');
require_once($config['library_path'] . '/api_graph.php');
include_once($config['library_path'] . '/poller.php');
require_once($config['library_path'] . '/rrd.php');
require_once($config['library_path'] . '/rrdcleaner.php');
require_once($config['library_path'] . '/utility.php');

/* let PHP run just as long as it has to */
ini_set('max_execution_time', '0');

error_reporting(E_ALL);
$dir = __DIR__;
chdir($dir);

global $config, $database_default, $archived, $purged, $disable_log_rotation, $poller_start;

/* record the start time */
$poller_start = microtime(true);

/* process calling arguments */
$parms = $_SERVER['argv'];
array_shift($parms);

$debug    = false;
$force    = false;
$archived = 0;
$purged   = 0;
$start    = microtime(true);

if (cacti_sizeof($parms)) {
	foreach ($parms as $parameter) {
		if (strpos($parameter, '=')) {
			[$arg, $value] = explode('=', $parameter, 2);
		} else {
			$arg = $parameter;
			$value = '';
		}

		switch ($arg) {
			case '--version' :
			case '-V' :
			case '-v' :
				display_version();
				exit(0);
			case '--help' :
			case '-H' :
			case '-h' :
				display_help();
				exit(0);
			case '--force' :
				$force = true;
				break;
			case '--debug' :
				$debug = true;
				break;
			default :
				print 'ERROR: Invalid Parameter ' . $parameter . "\n\n";
				display_help();
				exit(1);
		}
	}
}

maint_debug('Checking for Purge Actions');

/* silently end if the registered process is still running, or process table missing */
if (!$force) {
	if (!register_process_start('maintenance', 'master', $config['poller_id'], read_config_option('maintenance_timeout'))) {
		maint_debug('Exiting due to another process running');
		exit(0);
	}
}

// Remove process registry rows whose process is no longer running
cacti_process_registry_prune();

if ($config['poller_id'] == 1) {
	rrdfile_purge($force);

	authcache_purge();

	secpass_check_expired();

	reindex_devices();
}

// Check the realtime cache and poller
realtime_purge_cache();

// Remove deleted devices
api_device_purge_deleted_devices();

// Rotate Cacti Logs
logrotate_check($force);

// Remove deleted devices
remove_aged_row_cache();

// Sweep this collector's SNMP credential cache (each collector has its own
// host-local cache file / shared-memory segment, so this runs everywhere)
snmp_credential_cache_maintenance();

if ($config['poller_id'] > 1) {
	api_plugin_hook('poller_remote_maint');
}

$end = microtime(true);

cacti_log(sprintf('MAINT STATS: Time:%0.2f', $end - $start), false, 'SYSTEM');

if (!$force) {
	unregister_process('maintenance', 'master', $config['poller_id']);
}

exit(0);

/**
 * Handles the reindex devices. Used as part of Cacti's poller maintenance functionality.
 *
 * @return bool True on success, false otherwise.
 */
function reindex_devices() {
	global $config;

	$schedule = read_config_option('automatic_reindex');

	// 0 - Disabled
	// 1 - Daily at Midnight
	// 2 - Weekly on Sunday
	// 3 - Monthly on Sunday

	$command_string = cacti_escapeshellcmd(read_config_option('path_php_binary'));
	$extra_args     = cacti_escapeshellarg($config['base_path'] . '/cli/poller_reindex_hosts.php') . ' --id=all --qid=all';

	if ($schedule == 0) {
		return;
	}

	$last_run = read_config_option('periodic_reindex_lastrun');
	$now      = time();

	if (empty($last_run)) {
		set_config_option('periodic_reindex_lastrun', time());
		return;
	} else {
		if ($schedule == 1) {
			if (date('z', $now) != date('z', $last_run)) {
				set_config_option('periodic_reindex_lastrun', $now);
				exec_background($command_string, $extra_args);
			}
		} elseif ($schedule == 2) {
			if (date('z', $now) != date('z', $last_run) && date('w', $now) == 0) {
				set_config_option('periodic_reindex_lastrun', $now);
				exec_background($command_string, $extra_args);
			}
		} elseif ($schedule == 3) {
			if (date('z', $now) != date('z', $last_run)) {
				if (date('w', $now) == 0 && date('n', $now) != date('n', $last_run)) {
					set_config_option('periodic_reindex_lastrun', $now);
					exec_background($command_string, $extra_args);
				}
			}
		}
	}
}

/**
 * Rebuild the shared SNMP credential cache out of band, at most once a day, so
 * orphaned tuples left behind by removed credentials are swept without a poller
 * ever paying for the scan. Used as part of Cacti's poller maintenance
 * functionality.
 *
 * @return void No value is returned.
 */
function snmp_credential_cache_maintenance() {
	global $config;

	include_once($config['library_path'] . '/snmp.php');

	if (!function_exists('snmp_auth_cache_rebuild') || !snmp_auth_cache_enabled()) {
		return;
	}

	/* each collector has its own host-local cache, so track the last run per
	 * poller so one collector's sweep does not suppress another's */
	$setting  = 'snmp_cred_cache_lastrun_' . $config['poller_id'];
	$last_run = read_config_option($setting);
	$now      = time();

	if (empty($last_run)) {
		set_config_option($setting, $now);
		return;
	}

	if (date('z', $now) != date('z', $last_run)) {
		set_config_option($setting, $now);

		maint_debug('Rebuilding SNMP credential cache');

		snmp_auth_cache_rebuild();
	}
}

/**
 * Removes the aged row cache. Used as part of Cacti's poller maintenance functionality.
 *
 * @return void No value is returned.
 */
function remove_aged_row_cache() {
	$classes = array_rekey(
		db_fetch_assoc('SELECT REPLACE(name, "time_last_change_", "") AS name, value
			FROM settings
			WHERE name LIKE "time_last_change%"'),
		'name', 'value'
	);

	if (cacti_sizeof($classes)) {
		foreach($classes as $name => $ts) {
			db_execute_prepared('DELETE FROM user_auth_row_cache
				WHERE class = ? AND UNIX_TIMESTAMP(time) < ?',
				array($name, $ts));
		}
	}
}

/**
 * Handles the logrotate check. Used as part of Cacti's poller maintenance functionality.
 *
 * @param bool $force The force.
 *
 * @return void No value is returned.
 */
function logrotate_check($force) {
	global $disable_log_rotation;

	// Check whether the cacti log.  Rotations takes place around midnight
	if (isset($disable_log_rotation) && $disable_log_rotation == true) {
		// Skip log rotation as it's handled by logrotate.d
	} elseif (read_config_option('logrotate_enabled') == 'on') {
		$frequency  = read_config_option('logrotate_frequency');
		if (empty($frequency)) {
			$frequency = 1;
		}

		$last = read_config_option('logrotate_lastrun');
		$now  = time();

		if (empty($last)) {
			$last = time();
			set_config_option('logrotate_lastrun', $last);
		}

		$date_now = new DateTime();
		$date_now->setTimestamp($now);

		// Take the last date/time, set the time to 59 seconds past midnight
		// then remove one minute to make it the previous evening
		$date_orig = new DateTime();
		$date_orig->setTimestamp($last);
		$date_last = new DateTime();
		$date_last->setTimestamp($last)->setTime(0,0,59)->modify('-1 minute');

		// Make sure we clone the last date, or we end up modifying the same object!
		$date_next = clone $date_last;
		$date_next->modify('+'.$frequency.'day');

		cacti_log('Cacti Log Rotation - TIMECHECK Ran: ' . $date_orig->format('Y-m-d H:i:s')
			. ', Now: ' . $date_now->format('Y-m-d H:i:s')
			. ', Next: ' . $date_next->format('Y-m-d H:i:s'), true, 'MAINT', POLLER_VERBOSITY_HIGH);

		if ($date_next < $date_now || $force) {
			logrotate_rotatenow();
		}
	}
}

/**
 * Handles the authcache purge. Used as part of Cacti's poller maintenance functionality.
 *
 * @return void No value is returned.
 */
function authcache_purge() {
	/* removing security tokens older than 90 days */
	if (read_config_option('auth_cache_enabled') == 'on') {
		db_execute_prepared('DELETE FROM user_auth_cache
			WHERE last_update < ?',
			array(date('Y-m-d H:i:s', time()-(86400*90))));
	} else {
		db_execute('TRUNCATE TABLE user_auth_cache');
	}
}

/**
 * Handles the rrdfile purge. Used as part of Cacti's poller maintenance functionality.
 *
 * @param bool $force The force.
 *
 * @return void No value is returned.
 */
function rrdfile_purge($force) {
	global $config, $archived, $purged, $poller_start;

	/* a copy does not take a day, so this keeps the copy of another run that still works */
	if (!read_config_option('storage_location')) {
		rrdclean_remove_old_copies(rrdclean_archive_path($config['rra_path'], (string) read_config_option('rrd_archive', true), $config['base_path']), time() - 86400);
	}

	/* are my tables already present? */
	$purge = db_fetch_cell('SELECT COUNT(*)
		FROM data_source_purge_action');

	/* if the table that holds the actions is present, work on it */
	if ($purge) {
		maint_debug("Purging Required - Files Found $purge");

		/* take the purge in steps */
		while (true) {
			maint_debug('Grabbing 1000 RRDfiles to Remove');

			$file_array = db_fetch_assoc('SELECT DISTINCT id, name, local_data_id, action
				FROM data_source_purge_action
				ORDER BY name
				LIMIT 1000');

			if (cacti_sizeof($file_array) == 0) {
				break;
			}

			if (cacti_sizeof($file_array) || $force) {
				/* there's something to do for us now */
				if (!remove_files($file_array)) {
					break;
				}

				if ($force) {
					cleanup_ds_and_graphs();
				}
			} else {
				maint_debug('No RRDfiles found for archiving or removal');
			}
		}

		/* record the start time */
		$poller_end = microtime(true);
		set_config_option('rrdcleaner_last_run_time', time());
		$string = sprintf('RRDMAINT STATS: Time:%4.4f Purged:%s Archived:%s', ($poller_end - $poller_start), $purged, $archived);
		cacti_log($string, true, 'SYSTEM');
	} else {
		maint_debug('No RRDfiles scheduled for arching or removal');
	}
}

/**
 * Realtime_purge_cache() - This function will purge files in the realtime directory that are
 * older than 2 hours without changes. Used as part of Cacti's poller maintenance functionality.
 *
 * @return void No value is returned.
 */
function realtime_purge_cache() {
	/* remove all Realtime files over than 2 hours */
	if (read_config_option('realtime_cache_path') != '') {
		$cache_path = read_config_option('realtime_cache_path');

		if (is_dir($cache_path) && is_writeable($cache_path)) {
			foreach (new DirectoryIterator($cache_path) as $fileInfo) {
				if ($fileInfo->isDot()) {
					continue;
				}

				// only remove .png and .rrd files
				if ($fileInfo->isFile() && ((substr($fileInfo->getFilename(), -4, 4) == '.png') || (substr($fileInfo->getFilename(), -4, 4) == '.rrd'))) {
					if ((time() - $fileInfo->getMTime()) >= 7200) {
						/* a link is removed itself, never the file it points to */
						unlink($fileInfo->getPathname());
					}
				}
			}
		}
	}

	db_execute('DELETE FROM poller_output_realtime WHERE time < FROM_UNIXTIME(UNIX_TIMESTAMP()-300)');
}

/**
 * Rotates the cacti log. Used as part of Cacti's poller maintenance functionality.
 *
 * @return void No value is returned.
 */
function logrotate_rotatenow() {
	global $config;

	$poller_start = microtime(true);

	$logs = array();
	$log = read_config_option('path_cactilog');
	if (empty($log)) {
		$log = $config['base_path'] . '/log/cacti.log';
	}
	$logs['Cacti'] = $log;

	$log = read_config_option('path_stderrlog');
	if (!empty($log)) {
		$logs['Cacti StdErr'] = $log;
	}

	$run_time = time();
	set_config_option('logrotate_lastrun', $run_time);

	$date     = new DateTime();
	$date->setTimestamp($run_time)->modify('-1day');

	$rotated = 0;
	$cleaned = 0;

	$days = read_config_option('logrotate_retain');
	if ($days == '' || $days < 0) {
		$days = 7;
	}

	if ($days > 365) {
		$days = 365;
	}

	foreach ($logs as $name => $log) {
		$rotated += logrotate_file_rotate($name, $log, $date);
		$cleaned += logrotate_file_clean($name, $log, $date, $days);
	}

	/* record the start time */
	$poller_end = microtime(true);
	$string = sprintf('LOGMAINT STATS: Time:%4.4f, Rotated:%d, Removed:%d, Days Retained:%d', ($poller_end - $poller_start), $rotated, $cleaned, $days);
	cacti_log($string, true, 'SYSTEM');
}

/**
 * Logrotate_file_rotate() - rotates the specified log file, appending date given. Used as part of
 * Cacti's poller maintenance functionality.
 *
 * @param string $name The name.
 * @param string $log The log.
 * @param object $date The date.
 *
 * @return int Int.
 */
function logrotate_file_rotate($name, $log, $date) {
	if (empty($log)) {
		return 0;
	}

	clearstatcache();
	if (!file_exists($log)) {
		cacti_log('Cacti Log Rotation - Skipped missing ' . $name . ' Log : ' . $log, true, 'MAINT');
		return 0;
	}

	if (is_writable(dirname($log) . '/') && is_writable($log)) {
		$perms = octdec(substr(decoct( fileperms($log) ), 2));
		$owner = fileowner($log);
		$group = filegroup($log);

		if ($owner !== false) {
			$ext = $date->format('Ymd');

			if (file_exists($log . '-' . $ext)) {
				$ext_inc = 1;
				while (file_exists($log . '-' . $ext . '-' . $ext_inc) && $ext_inc < 99) {
					$ext_inc++;
				}
				$ext = $ext . '-' . $ext_inc;
			}

			if (rename($log, $log . '-' . $ext)) {
				touch($log);
				chown($log, $owner);
				chgrp($log, $group);
				chmod($log, $perms);
				cacti_log('Cacti Log Rotation - Created ' . $name . ' Log : ' . basename($log) . '-' . $ext, true, 'MAINT');
				return 1;
			} else {
				cacti_log('Cacti Log Rotation - ERROR: Could not rename ' . $name . ' Log "' . basename($log) . '" to "' . basename($log) . '-' . $ext . '"', true, 'MAINT');
			}
		} else {
			cacti_log('Cacti Log Rotation - ERROR: Permissions issue.  Please check your ' . $name  . ' Log directory : ' . basename($log), true, 'MAINT');
		}
	} else {
		cacti_log('Cacti Log Rotation - ERROR: Permissions issue.  Please check your ' . $name . ' Log as directory or file are not writable : ' . $log, true, 'MAINT');
	}
	return 0;
}

/**
 * Cleans up any old log files that should be removed. Used as part of Cacti's poller maintenance
 * functionality.
 *
 * @param string $name The name.
 * @param string $log The log.
 * @param object $date The date.
 * @param int $rotation The rotation.
 *
 * @return int The number of log files removed.
 */
function logrotate_file_clean($name, $log, $date, $rotation) {
	global $config;

	$removed = 0;

	if (empty($log)) {
		return $removed;
	}

	if ($rotation <= 0) {
		return $removed;
	}

	$baselogdir  = dirname($log) . '/';
	$baselogname = basename($log);

	clearstatcache();
	$dir = scandir($baselogdir);
	if (cacti_sizeof($dir)) {
		$date_log = clone $date;
		$date_log->modify('-'.$rotation.'day');
		$e = $date_log->format('Ymd');

		cacti_log('Cacti Log Rotation - Purging all ' . $name . ' logs before '. $e, true, 'MAINT');

		foreach ($dir as $d) {
			$fileparts = explode('-', $d);
			$matches   = false;

			if (strpos($d, $baselogname) !== false) {
				if (cacti_sizeof($fileparts) > 1) {
					foreach($fileparts as $p) {
						// Is it in the form YYYYMMDD?
						if (is_numeric($p) && strlen($p) == 8) {
							$matches = true;
							if ($p < $e) {
								if (is_writable($baselogdir . $d) && @unlink($baselogdir . $d)) {
									$removed++;
									cacti_log('Cacti Log Rotation - Purging ' . $name  . ' Log : ' . $d, true, 'MAINT');
								} else {
									cacti_log('Cacti Log Rotation - ERROR: Can not purge ' . $name  . ' Log : ' . $d, true, 'MAINT');
								}
							} else {
								cacti_log('Cacti Log Rotation - NOTE: Not expired, keeping ' . $name . ' Log : ' . $d, true, 'MAINT', POLLER_VERBOSITY_HIGH);
							}
						}
					}
				}

				if (!$matches && $d != $baselogname) {
					cacti_log('Cacti Log Rotation - NOTE: File not in expected naming format, ignoring ' . $name . ' Log : ' . $d, true, 'MAINT', POLLER_VERBOSITY_DEBUG);
				}
			}
		}
	}

	clearstatcache();

	return $removed;
}

/**
 * Checks user accounts to determine if the accounts and/or their passwords should be expired.
 * Used as part of Cacti's poller maintenance functionality.
 *
 * @return void No value is returned.
 */
function secpass_check_expired () {
	maint_debug('Checking for Account / Password expiration');

	// Expire Old Accounts
	$e = read_config_option('secpass_expireaccount');

	if ($e > 0 && is_numeric($e)) {
		$t = time();
		db_execute_prepared("UPDATE user_auth
			SET lastlogin = ?
			WHERE lastlogin = -1
			AND realm = 0
			AND enabled = 'on'",
			array($t));

		secpass_expire_inactive_accounts($e, $t);
	}

	$e = read_config_option('secpass_expirepass');
	if ($e > 0 && is_numeric($e)) {
		$t = time();
		db_execute_prepared("UPDATE user_auth
			SET lastchange = ?
			WHERE lastchange = -1
			AND realm = 0
			AND enabled = 'on'",
			array($t));

		$t = $t - (intval($e) * 86400);

		db_execute_prepared("UPDATE user_auth
			SET must_change_password = 'on'
			WHERE realm = 0
			AND enabled = 'on'
			AND lastchange < ?",
			array($t));
	}
}

/**
 * Remove all unwanted files; the list is given by table data_source_purge_action. Used as part of
 * Cacti's poller maintenance functionality.
 *
 * @param array $file_array The file array.
 *
 * @return bool False when the run has to stop and the remaining entries stay in the queue.
 */
function remove_files($file_array) {
	global $config, $debug, $archived, $purged;

	maint_debug('RRDClean is now running on ' . cacti_sizeof($file_array) . ' items');

	/* determine the location of the RRA files */
	if (isset ($config['rra_path'])) {
		$rra_path = $config['rra_path'];
	} else {
		$rra_path = $config['base_path'] . '/rra';
	}

	$rra_path = rtrim($rra_path, '/\\');
	$proxy    = (bool) read_config_option('storage_location');

	if ($proxy) {
		$rrdtool_pipe = rrd_init();

		rrdtool_execute('setcnn timeout off', false, RRDTOOL_OUTPUT_NULL, $rrdtool_pipe, $logopt = 'POLLER');
	} else {
		$rrd_archive = rrdclean_archive_path($rra_path, (string) read_config_option('rrd_archive', true), $config['base_path']);
	}

	$in_use  = array();
	$next    = 0;
	$checked = 0;

	/* now scan the files */
	foreach ($file_array as $index => $file) {
		/* A Data Source can be saved at any time, so ask again after 100 files or 0.25 seconds. Each
		   query reads all Data Sources, so a query for every file would take too long. */
		if ($index >= $next || microtime(true) - $checked > 0.25) {
			$in_use  = rrdclean_names_in_use(array_column(array_slice($file_array, $index, 100), 'name'), $rra_path);
			$next    = $index + 100;
			$checked = microtime(true);

			if ($in_use === null) {
				cacti_log('WARNING: RRDfile Maintenance stopped because the Data Sources could not be read. The queued files are kept for the next run.', true, 'MAINT');

				if ($proxy) {
					rrd_close($rrdtool_pipe);
				}

				return false;
			}
		}

		/* the variables shouldn't be here, but I'm keeping them just in case */
		$real_file = str_replace('<path_rra>', $rra_path, $file['name']);
		$real_file = str_replace('<path_cacti>', $config['base_path'], $real_file);
		if ($real_file == $file['name']) {
			$real_file= $rra_path . '/' . $file['name'];
		}

		$present = !$proxy && (file_exists($real_file) || is_link($real_file));
		$skipped = '';

		if ($proxy && !cacti_rrdtool_valid_path($file['name'])) {
			$skipped = 'not a valid RRDproxy path';
		} elseif (!$proxy && !rrdclean_path_within_rra($real_file, $rra_path)) {
			$skipped = 'not a path below the RRA directory';
		} elseif (isset($in_use[$file['name']])) {
			$skipped = 'a Data Source uses it';
		} elseif ($present && !rrdclean_apply_local_action($real_file, $rra_path, $rrd_archive, (int) $file['action'])) {
			$skipped = 'not a regular RRDfile, or it could not be deleted or archived';
		}

		if ($skipped !== '') {
			cacti_log('WARNING: RRDfile Maintenance skipped ' . cacti_log_safe_value($file['name']) . ': ' . $skipped, true, 'MAINT');

			/* drop the entry, or the purge would fetch it again forever */
			db_execute_prepared('DELETE FROM `data_source_purge_action`
				WHERE name = ?',
				array($file['name']));

			continue;
		}

		if ($present) {
			if ((int) $file['action'] === 1) {
				maint_debug('Deleted: ' . $real_file);
				$purged++;
			} else {
				maint_debug("Moved: $real_file to: $rrd_archive");
				$archived++;
			}
		} elseif ($proxy) {
			switch($file['action']) {
				case '1':
					if (rrdtool_execute_path_command('unlink', $file['name'], '', false, RRDTOOL_OUTPUT_BOOLEAN, $rrdtool_pipe, $logopt = 'MAINT')) {
						maint_debug('Deleted: ' . $file['name']);
					} else {
						cacti_log("WARNING RRDfile Maintenance is unable to remove {$file['name']} from the RRDproxy!", true, 'MAINT');
					}

					$purged++;

					break;
				case '3':
					if (rrdtool_execute_path_command('archive', $file['name'], '', false, RRDTOOL_OUTPUT_BOOLEAN, $rrdtool_pipe, $logopt = 'MAINT')) {
						maint_debug("Moved: {file['name']} to: RRDproxy Archive");
					} else {
						cacti_log("WARNING RRDfile Maintenance is unable to move {$file['name']} to the RRDproxy Archive!", true, 'MAINT');
					}

					$archived++;

					break;
			}
		}

		/* drop from data_source_purge_action table */
		db_execute_prepared('DELETE FROM `data_source_purge_action`
			WHERE name = ?',
			array($file['name']));

		maint_debug('Delete from data_source_purge_action: ' . $file['name']);

		//fetch all local_graph_id's according to this data source
		$lgis = db_fetch_assoc_prepared('SELECT DISTINCT gl.id
			FROM graph_local AS gl
			INNER JOIN graph_templates_item AS gti
			ON gl.id = gti.local_graph_id
			INNER JOIN data_template_rrd AS dtr
			ON dtr.id=gti.task_item_id
			INNER JOIN data_local AS dl
			ON dtr.local_data_id=dl.id
			WHERE (local_data_id=?)',
			array($file['local_data_id']));

		if (cacti_sizeof($lgis)) {
			/* anything found? */
			maint_debug('Processing ' . cacti_sizeof($lgis) . ' Graphs for data source id: ' . $file['local_data_id']);

			/* only this Data Source's graphs, the earlier ones are already removed */
			$remove_lgis = array();

			/* get them all */
			foreach ($lgis as $item) {
				$remove_lgis[] = $item['id'];
				maint_debug('remove local_graph_id=' . $item['id']);
			}

			/* and remove them in a single run */
			if (!empty ($remove_lgis)) {
				api_graph_remove_multi($remove_lgis);
			}
		}

		/* remove related data source if any */
		if ($file['local_data_id'] > 0) {
			maint_debug('Removing Data Source: ' . $file['local_data_id']);
			api_data_source_remove($file['local_data_id']);
		}
	}

	if ($proxy) {
		rrd_close($rrdtool_pipe);
	}

	maint_debug('RRDClean has finished a purge pass of ' . cacti_sizeof($file_array) . ' items');

	return true;
}

/**
 * Courtesy John Rembo. Used as part of Cacti's poller maintenance functionality.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function cleanup_ds_and_graphs() {
	global $config;

	$remove_ldis = array ();
	$remove_lgis = array ();

	maint_debug('RRDClean now cleans up all data sources and graphs');

	/* RRDproxy keeps the RRDfiles, so the local disk does not show which are missing */
	if (read_config_option('storage_location')) {
		maint_debug('RRDfiles are stored on the RRDproxy, skipping the check for missing RRDfiles');
		return 0;
	}

	/* the poller writes the first sample of a Data Source it still collects, and with Boost only at
	   the next flush, so a new Data Source has no RRDfile yet; only one the poller no longer collects
	   has lost its RRDfile for good */
	$rrds = db_fetch_assoc("SELECT dtd.local_data_id, dtd.name_cache, dtd.data_source_path
		FROM data_template_data AS dtd
		LEFT JOIN (
			SELECT DISTINCT local_data_id
			FROM poller_item
		) AS pi
		ON pi.local_data_id = dtd.local_data_id
		WHERE dtd.name_cache > ''
		AND pi.local_data_id IS NULL");

	//filter those whose rrd files doesn't exist
	foreach ($rrds as $item) {
		$ldi = $item['local_data_id'];
		$name = $item['name_cache'];

		/* the path the poller writes: generated when empty, below the RRA directory when a bare
		   file name, and the generated one when it leaves the RRA directory */
		$real_pth = get_data_source_path($ldi, true);

		/* the RRDfile can still be at the stored path, outside the RRA directory or through a link */
		$stored_pth = str_replace('<path_rra>', $config['rra_path'], (string) $item['data_source_path']);

		if ($real_pth != '' && !file_exists($real_pth) && !file_exists($stored_pth)) {
			if (!in_array($ldi, $remove_ldis)) {
				$remove_ldis[] = $ldi;
				maint_debug("RRD file is missing for data source name: $name (local_data_id=$ldi)");
			}
		}
	}

	if (empty($remove_ldis)) {
		maint_debug('No missing rrd files found');
		return 0;
	}

	maint_debug('Processing Graphs');
	//fetch all local_graph_id's according to filtered rrds
	$lgis = db_fetch_assoc_prepared('SELECT DISTINCT gl.id
		FROM graph_local AS gl
		INNER JOIN graph_templates_item AS gti
		ON gl.id=gti.local_graph_id
		INNER JOIN data_template_rrd AS dtr
		ON dtr.id=gti.task_item_id
		INNER JOIN data_local AS dl
		ON dtr.local_data_id=dl.id
		WHERE (local_data_id IN (' . implode(',', array_fill(0, cacti_sizeof($remove_ldis), '?')) . '))', $remove_ldis);

	foreach ($lgis as $item) {
		$remove_lgis[] = $item['id'];
		maint_debug('RRD file missing for local_graph_id=' . $item['id']);
	}

	if (!empty ($remove_lgis)) {
		maint_debug('removing graphs');
		api_graph_remove_multi($remove_lgis);
	}

	maint_debug('removing data sources');
	api_data_source_remove_multi($remove_ldis);

	maint_debug('removed graphs:' . cacti_count($remove_lgis) . ' removed data-sources:' . cacti_count($remove_ldis));
}

/**
 * Handles the maint debug. Used as part of Cacti's poller maintenance functionality.
 *
 * @param string $message The message.
 *
 * @return void No value is returned.
 */
function maint_debug($message) {
	global $debug;

	if ($debug) {
		print 'DEBUG: ' . trim($message) . "\n";
	}
}

/**
 * Displays version information. Used as part of Cacti's poller maintenance functionality.
 *
 * @return void No value is returned.
 */
function display_version() {
	$version = get_cacti_version();
	print "Cacti Maintenance Poller, Version $version, " . COPYRIGHT_YEARS . "\n";
}

/**
 * Displays the usage of the function. Used as part of Cacti's poller maintenance functionality.
 *
 * @return void No value is returned.
 */
function display_help() {
	display_version();

	print "\nusage: poller_maintenance.php [--force] [--debug]\n\n";
	print "Cacti's maintenance poller.  This poller is responsible for executing periodic\n";
	print "maintenance activities for Cacti including log rotation, deactivating accounts, etc.\n\n";
	print "Optional:\n";
	print "    --force   - Force immediate execution, e.g. for testing.\n";
	print "    --debug   - Display verbose output during execution.\n\n";
}
