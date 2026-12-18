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

if (function_exists('pcntl_async_signals')) {
	pcntl_async_signals(true);
} else {
	declare(ticks = 100);
}

ini_set('output_buffering', 'Off');

require(__DIR__ . '/include/cli_check.php');
require_once($config['base_path'] . '/lib/poller.php');
require_once($config['base_path'] . '/lib/data_query.php');
require_once($config['base_path'] . '/lib/rrd.php');
require_once($config['base_path'] . '/lib/dsstats.php');
require_once($config['base_path'] . '/lib/dsdebug.php');
require_once($config['base_path'] . '/lib/boost.php');
require_once($config['base_path'] . '/lib/reports.php');
require_once($config['base_path'] . '/lib/rrdcheck.php');
require_once($config['base_path'] . '/lib/snmp.php');

global $poller_db_cnn_id, $remote_db_cnn_id, $logged;

if ($config['poller_id'] > 1 && $config['connection'] == 'online') {
	$poller_db_cnn_id = $remote_db_cnn_id;
} else {
	$poller_db_cnn_id = false;
}

/**
 * Provides a generic means to catch exceptions to the Cacti log. Used as part of Cacti's poller
 * functionality.
 *
 * @param int $signo The signal that was thrown by the interface.
 *
 * @return void No value is returned.
 */
function sig_handler($signo) {
	global $poller_db_cnn_id, $poller_id;

	switch ($signo) {
		case SIGTERM:
		case SIGINT:
			cacti_log('WARNING: Cacti Master Poller process terminated by user', true, 'POLLER', POLLER_VERBOSITY_LOW);

			/* online remote collectors share poller_time on the main database, so
			 * only the processes and rows of this poller are ended and cleared */
			poller_end_collectors($poller_id);

			db_execute_prepared('DELETE FROM poller_time
				WHERE poller_id = ?',
				array($poller_id), true, $poller_db_cnn_id);

			exit;
			break;
		default:
			// ignore all other signals
	}
}

// initialize some variables
$force     = false;
$debug     = false;
$mibs      = false;
$logged    = false;

// set the poller_id
$poller_id = $config['poller_id'];
$hostname  = php_uname('n');

// requires for remote poller stage out
chdir(dirname(__FILE__));

// process calling arguments
$parms = $_SERVER['argv'];
array_shift($parms);

if (cacti_sizeof($parms)) {
	foreach($parms as $parameter) {
		if (strpos($parameter, '=')) {
			[$arg, $value] = explode('=', $parameter, 2);
		} else {
			$arg = $parameter;
			$value = '';
		}

		switch ($arg) {
			case '-p':
			case '--poller':
				/* SECURITY: Force integer casting to prevent CLI-based SQLi
				 * and command injection via crafted --poller argument */
				$poller_id = (int)$value;

				/* an unknown id would add a Data Collector row when the statistics are saved */
				if ((string) $poller_id !== $value || $poller_id < 1 || !db_fetch_cell_prepared('SELECT id
					FROM poller
					WHERE id = ?',
					array($poller_id), '', true, $poller_db_cnn_id)) {
					print "ERROR: The Data Collector ($value) does not exist" . PHP_EOL . PHP_EOL;
					display_help();
					exit(1);
				}

				break;
			case '-d':
			case '--debug':
				$debug = true;

				break;
			case '--force':
				$force = true;

				break;
			case '--version':
			case '-V':
			case '-v':
				display_version();
				exit;
			case '-H':
			case '-h':
			case '--help':
				display_help();
				exit;
			default:
				print "ERROR: Invalid Argument: ($arg)\n\n";
				display_help();
				exit(1);
		}
	}
}

// catch upgrade case
if (!db_column_exists('poller', 'dbhost')) {
	cacti_log('Poller is upgrading from pre Cacti 1.0, exiting till upgraded.', false, 'POLLER');
	exit(0);
}

$phostname = db_fetch_cell_prepared('SELECT hostname
	FROM poller
	WHERE id = ?',
	array($poller_id), '', true, $poller_db_cnn_id);

// update the pollers hostname if it is blank, otherwise allow the user to edit it
if ($phostname == '' || $phostname == 'localhost' || $phostname == '127.0.0.1') {
	db_execute_prepared('UPDATE poller
		SET hostname = ?
		WHERE id = ?',
		array($hostname, $poller_id), true, $poller_db_cnn_id);
}

$dbhostname = db_fetch_cell_prepared('SELECT dbhost
	FROM poller
	WHERE id = ?',
	array($poller_id), '', true, $poller_db_cnn_id);

// update the database hostname based upon the entry
if ($dbhostname == '' || $dbhostname == 'localhost' || $dbhostname == '127.0.0.1') {
	if ($database_hostname != 'localhost' && $database_hostname != '127.0.0.1') {
		$hostname = $database_hostname;
	}

	db_execute_prepared('UPDATE poller
		SET dbhost = ?
		WHERE id = ?',
		array($hostname, $poller_id), true, $poller_db_cnn_id);
}

// if you have more than one poller, boost must be enabled
$total_pollers = db_fetch_cell('SELECT COUNT(*) FROM poller');
if ($total_pollers > 1) {
	set_config_option('boost_rrd_update_system_enable', 'on');
}

// Boost redirect must always be on.  Making this change
// unconfitionally until after 1.2.32 is released
set_config_option('boost_redirect', 'on');

// check to see if the poller is disabled
poller_enabled_check($poller_id);

// install signal handlers for UNIX only
if (function_exists('pcntl_signal')) {
	pcntl_signal(SIGTERM, 'sig_handler');
	pcntl_signal(SIGINT, 'sig_handler');
}

// record the start time
$poller_start    = microtime(true);
$overhead_time   = 0;
$current_time    = time();

poller_table_maintenance();

api_plugin_hook('poller_top');

// prime the poller_resource_cache for multiple pollers
if ($config['connection'] == 'online') {
	update_resource_cache($poller_id);
}

// prime the shared SNMP auth cache (rebuilt only when credentials change)
snmp_auth_cache_refresh();

// get number of polling items from the database
$poller_interval = read_poller_interval();

// retrieve the last time the poller ran
$poller_lastrun  = read_config_option('poller_lastrun_' . $poller_id);

// check the last time a mibs run was executed
$poller_mibsrun  = read_config_option('poller_mibsrun_' . $poller_id);

// collect the system mibs, including sysUpTime, every 10 minutes, allowing
// half a polling cycle of slack so start time jitter does not skip a run
if (empty($poller_mibsrun) || ($current_time - $poller_mibsrun >= 600 - intval($poller_interval) / 2)) {
	set_config_option('poller_mibsrun_' . $poller_id, $current_time);

	$mibs = true;
}

// get the poller data
$poller = db_fetch_row_prepared('SELECT *
	FROM poller
	WHERE id = ?',
	array($poller_id), true, $poller_db_cnn_id);

// get the current cron interval from the database
$cron_interval = read_config_option('cron_interval');

if ($cron_interval != 60) {
	$cron_interval = 300;
}

// get max step.  If it's not equal to the poller
// interval, we have to force active profiles
// greater than 1.
$max_step = db_fetch_cell('SELECT MAX(dsp.step)
	FROM data_source_profiles AS dsp
	INNER JOIN data_template_data AS dtd
	ON dtd.data_source_profile_id = dsp.id');

// see if the user wishes to use process leveling
$process_leveling = read_config_option('process_leveling');

// retrieve the number of concurrent process settings
if (cacti_sizeof($poller)) {
	$concurrent_processes = $poller['processes'];
} else {
	$concurrent_processes = read_config_option('concurrent_processes');
}

if (!isset($concurrent_processes) || intval($concurrent_processes) < 1) {
	$concurrent_processes = 1;
}

// correct for possible poller output not empty occurrences
$ds_needing_fixes = db_fetch_assoc_prepared('SELECT local_data_id,
	MIN(rrd_next_step) AS next_step,
	COUNT(DISTINCT rrd_next_step) AS instances
	FROM poller_item
	WHERE poller_id = ?
	AND rrd_num > 1
	GROUP BY local_data_id
	HAVING instances > 1',
	array($poller_id));

if (cacti_sizeof($ds_needing_fixes)) {
	foreach($ds_needing_fixes as $ds) {
		db_execute_prepared('UPDATE poller_item
			SET rrd_next_step = ?
			WHERE local_data_id = ?',
			array($ds['next_step'], $ds['local_data_id']));
	}
}

/**
 * shortcut some expensive logic in spine if possible the
 * order by snmp port is a rare thing to be needed and only
 * needs to occur if your are talking to more than one snmp
 * agent on a host.
 */
$total_ports = db_fetch_cell('SELECT COUNT(DISTINCT snmp_port)
	FROM poller_item
	WHERE snmp_port > 0');

set_config_option('total_snmp_ports', $total_ports);

/**
 * determine the number of active profiles to improve poller performance
 * under some circumstances.  Save this data for spine and cmd.php.
 * In the case where the $max_step does not equal the poller interval
 * we have to artificially set the $active_profiles > 1
 */
if ($poller_interval != $max_step) {
	$active_profiles = 2;
} elseif ($cron_interval == $poller_interval) {
	$active_profiles = db_fetch_cell('SELECT COUNT(DISTINCT data_source_profile_id)
		FROM data_template_data
		WHERE local_data_id > 0');
} else {
	$active_profiles = db_fetch_cell('SELECT COUNT(DISTINCT rrd_next_step) FROM poller_item');
}

set_config_option('active_profiles', $active_profiles);

/* assume a scheduled task of either 60 or 300 seconds */
if (!empty($poller_interval)) {
	$poller_runs = intval($cron_interval / $poller_interval);

	if ($active_profiles != 1) {
		$sql_where   = "WHERE rrd_next_step - $poller_interval <= 0 AND h.disabled = '' AND pi.poller_id = $poller_id";
	} else {
		$sql_where   = "WHERE pi.poller_id = $poller_id AND h.disabled = ''";
	}

	define('MAX_POLLER_RUNTIME', $poller_runs * $poller_interval - 2);
} else {
	$sql_where       = "WHERE pi.poller_id = $poller_id AND h.disabled = ''";

	$poller_runs     = 1;
	$poller_interval = 300;
	define('MAX_POLLER_RUNTIME', 298);
}

$num_polling_items = db_fetch_cell('SELECT ' . SQL_NO_CACHE . ' COUNT(*)
	FROM poller_item AS pi
	INNER JOIN host AS h
	ON h.id = pi.host_id ' . $sql_where);

if (isset($concurrent_processes) && $concurrent_processes > 1) {
	$items_perhost = array_rekey(
		db_fetch_assoc("SELECT " . SQL_NO_CACHE . " host_id,
			COUNT(local_data_id) AS data_sources
			FROM poller_item AS pi
			INNER JOIN host AS h
			ON h.id = pi.host_id
			$sql_where
			GROUP BY host_id
			ORDER BY host_id"),
		'host_id', 'data_sources'
	);
}

if (isset($items_perhost) && cacti_sizeof($items_perhost)) {
	$items_per_process = floor($num_polling_items / $concurrent_processes);

	if ($items_per_process == 0) {
		$process_leveling = 'off';
	}
} else {
	$process_leveling = 'off';
}

// some text formatting for platform specific vocabulary
if ($config['cacti_server_os'] == 'unix') {
	$task_type = 'Cactid/Cron';
} else {
	$task_type = 'Scheduled Task';
}

if ($debug) {
	$level = POLLER_VERBOSITY_NONE;
} else {
	$level = POLLER_VERBOSITY_MEDIUM;
}

$poller_seconds_sincerun = 'Never';
if (isset($poller_lastrun)) {
	$poller_seconds_sincerun = round($poller_start - $poller_lastrun, 2);
}

cacti_log("NOTE: Poller Int: '$poller_interval', $task_type Int: '$cron_interval', Time Since Last: '$poller_seconds_sincerun', Max Runtime '" . MAX_POLLER_RUNTIME. "', Poller Runs: '$poller_runs'", true, 'POLLER', $level);

// our cron can run at either 1 or 5 minute intervals
if ($poller_interval <= 60) {
	$min_period = '60';
} else {
	$min_period = '300';
}

// get to see if we are polling faster than reported by the settings, if so, exit
if ((isset($poller_lastrun) && isset($poller_interval) && $poller_lastrun > 0) && (!$force)) {
	// give the user some flexibility to run a little moe often
	if ((($poller_start - $poller_lastrun)*1.3) < MAX_POLLER_RUNTIME) {
		cacti_log("NOTE: $task_type is configured to run too often!  The Poller Interval is '$poller_interval' seconds, with a minimum $task_type period of '$min_period' seconds, but only " . number_format_i18n($poller_start - $poller_lastrun, 1) . ' seconds have passed since the poller last ran.', true, 'POLLER', $level);
		exit;
	}
}

/* a run that outlasts its interval is ended by the next start, so it never
 * collects alongside the new run and costs at most one cycle. The lock is only
 * taken once the timing check above has let this start through, so a start it
 * turns away leaves an earlier run alone. --force skips the timing check, it
 * never skips this lock.
 */
$poller_run_lock = poller_run_lock($poller_id, $force);

if ($poller_run_lock === null) {
	cacti_log("ERROR: Poller[$poller_id] could not check its run lock, exiting without collecting", true, 'POLLER');

	exit(1);
}

// a cron start that finds an earlier run it may not end is routine, a manual run that cannot collect fails
if ($poller_run_lock === false) {
	poller_run_lock_refused($poller_id, $force);

	exit($force ? 1 : 0);
}

register_shutdown_function('unregister_process', 'poller', 'master', $poller_id, getmypid());

/* check to see whether we have the poller interval set lower than
 * the poller is actually ran, if so, issue a warning
 */
if ((($poller_start - $poller_lastrun - 10) > MAX_POLLER_RUNTIME) && ($poller_lastrun > 0)) {
	cacti_log("WARNING: $task_type is out of sync with the Poller Interval!  The Poller Interval is '$poller_interval' seconds, with a maximum of a '$min_period' second $task_type, but " . number_format_i18n($poller_start - $poller_lastrun, 1) . ' seconds have passed since the last poll!', true, 'POLLER');

	if (debounce_run_notification('poller_out_of_sync:' . $poller_id, 0)) {
		admin_email(__('Cacti System Warning'), __('WARNING: %s is out of sync with the Poller Interval for poller id %d!  The Poller Interval is %d seconds, with a maximum of a %d seconds, but %d seconds have passed since the last poll!', $task_type, $poller_id, $poller_interval, $min_period, number_format_i18n($poller_start - $poller_lastrun, 1)));
	}
}

/* used for current implementation for individual pollers */
set_config_option('poller_lastrun_' . $poller_id, (int)$poller_start);

if ($poller_id == 1) {
	/* used for legacy implementation for the main poller */
	set_config_option('poller_lastrun', (int)$poller_start);
}

/* let PHP only run 1 second longer than the max runtime,
 * plus the poller needs lot's of memory
 */
ini_set('max_execution_time', MAX_POLLER_RUNTIME + 1);
ini_set('memory_limit', '-1');

$poller_runs_completed = 0;
$poller_items_total    = 0;

/**
 * Update poller statistics once per poller run
 */
$script = $server = $snmp = 0;

$totals = db_fetch_assoc_prepared('SELECT action, COUNT(*) AS totals
	FROM poller_item AS pi
	WHERE pi.poller_id = ?
	GROUP BY action',
	array($poller_id));

if (cacti_sizeof($totals)) {
	foreach($totals as $value) {
		switch($value['action']) {
		case '0': // SNMP
			$snmp = $value['totals'];
			break;
		case '1': // Script
			$script = $value['totals'];
			break;
		case '2': // Server
			$server = $value['totals'];
			break;
		}
	}
}

/**
 * Update poller data source statistics in the poller table
 */
db_execute_prepared('INSERT INTO poller (id, snmp, script, server, last_status, status)
	VALUES (?, ?, ?, ?, NOW(), 1)
	ON DUPLICATE KEY UPDATE snmp=VALUES(snmp), script=VALUES(script),
	server=VALUES(server), last_status=VALUES(last_status), status=VALUES(status)',
	array($poller_id, $snmp, $script, $server), true, $poller_db_cnn_id);

/**
 * Freshen the field mappings in cases where they
 * may have gotten out of sync
 */
db_execute('REPLACE INTO poller_data_template_field_mappings
	SELECT dtr.data_template_id, dif.data_name,
	GROUP_CONCAT(DISTINCT dtr.data_source_name ORDER BY dtr.data_source_name) AS data_source_names, NOW()
	FROM graph_templates_item AS gti
	INNER JOIN data_template_rrd AS dtr
	ON gti.task_item_id = dtr.id
	INNER JOIN data_input_fields AS dif
	ON dtr.data_input_field_id = dif.id
	WHERE dtr.local_data_id = 0
	AND gti.local_graph_id = 0
	GROUP BY dtr.data_template_id, dif.data_name');

while ($poller_runs_completed < $poller_runs) {
	/* a run that would start after the runtime is the next start's to collect */
	if (microtime(true) > $poller_start + MAX_POLLER_RUNTIME) {
		cacti_log(sprintf('WARNING: Poller[%d] maximum runtime of %d seconds has passed, no further polling run is started', $poller_id, MAX_POLLER_RUNTIME), true, 'POLLER');

		break;
	}

	// record the start time for this loop
	$loop_start = microtime(true);

	heartbeat_process('poller', 'master', $poller_id);

	if ($poller_id == '1') {
		$polling_hosts = db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' id
			FROM host
			WHERE poller_id = ?
			AND disabled = ""
			AND deleted = ""
			AND availability_method != ?
			ORDER BY id',
			array($poller_id, AVAIL_STREAM));

		if (cacti_sizeof($polling_hosts)) {
			$polling_hosts = array_merge(array(0 => array('id' => '0')), $polling_hosts);
		} else {
			$polling_hosts = array(0 => array('id' => '0'));
		}
	} else {
		$polling_hosts = db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' id
			FROM host
			WHERE poller_id = ?
			AND disabled = ""
			AND deleted = ""
			AND availability_method != ?
			ORDER BY id',
			array($poller_id, AVAIL_STREAM));
	}

	$hosts_per_process = 0;
	$method = 'disabled';

	$total_polling_hosts = cacti_sizeof($polling_hosts);

	// calculate overhead time
	if ($overhead_time == 0) {
		$overhead_time = $loop_start - $poller_start;
	}

	// initialize counters for script file handling
	$host_count = 1;

	// initialize file creation flags
	$change_proc = false;

	// initialize file and host count pointers
	$started_processes = 0;
	$first_host        = 0;
	$last_host         = 0;
	$rrds_processed    = 0;
	$webroot           = addslashes(($config['cacti_server_os'] == 'win32') ? strtr(strtolower(substr(dirname(__FILE__), 0, 1)) . substr(dirname(__FILE__), 1),"\\", '/') : dirname(__FILE__));

	// update web paths for the poller
	set_config_option('path_webroot', $webroot);

	// obtain some defaults from the database
	$poller_type = read_config_option('poller_type');

	if ($poller_type == '1') {
		$max_threads = '1';
	} elseif (isset($poller['threads'])) {
		$max_threads = $poller['threads'];
	} else {
		$max_threads = 1;
	}

	if (intval($max_threads) < 1) {
		$max_threads = 1;
	}

	/* initialize poller_time and poller_output tables,
	 * check poller_output for issues
	 */
	$running_processes = db_fetch_cell_prepared('SELECT ' . SQL_NO_CACHE . ' COUNT(*)
		FROM poller_time
		WHERE poller_id = ?
		AND end_time="0000-00-00 00:00:00"',
		array($poller_id), '', true, $poller_db_cnn_id);

	if ($running_processes) {
		cacti_log("WARNING: There are $running_processes processes detected as overrunning a polling cycle, please investigate", true, 'POLLER');

		if (debounce_run_notification('poller_overrun_processes:' . $poller_id, 0)) {
			admin_email(__('Cacti System Warning'), __('WARNING: There are %d processes detected as overrunning a polling cycle for poller id %d, please investigate.', $running_processes, $poller_id));
		}
	}

	/**
	 * We have to clear the poller_time due to processes
	 * that may have segfaulted and never cleared their
	 * poller time.  Otherwise we will get an endless
	 * sea of log messages.
	 */
	db_execute_prepared("DELETE FROM poller_time
		WHERE poller_id = ?",
		array($poller_id), true, $poller_db_cnn_id);

	/**
	 * only report issues for the main poller or from bad local
	 * data ids, other pollers may insert somewhat asynchronously
	 */
	$issues_limit = 20;

	if ($poller_id == 1) {
		$issues = db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' local_data_id, rrd_name
			FROM poller_output AS po
			LEFT JOIN data_local AS dl
			ON po.local_data_id = dl.id
			LEFT JOIN host AS h
			ON dl.host_id = h.id
			WHERE h.poller_id = ? OR h.id IS NULL
			LIMIT ' . $issues_limit,
			array($poller_id));
	} elseif ($config['connection'] == 'online') {
		$issues = db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' local_data_id, rrd_name
			FROM poller_output AS po
			LEFT JOIN data_local AS dl
			ON po.local_data_id = dl.id
			LEFT JOIN host AS h
			ON dl.host_id = h.id
			WHERE (h.poller_id = ? OR h.id IS NULL)
			AND time < FROM_UNIXTIME(UNIX_TIMESTAMP()-600)
			LIMIT ' . $issues_limit,
			array($poller_id));
	} else{
		$issues = array();
	}

	if (cacti_sizeof($issues)) {
		$count  = db_fetch_cell_prepared('SELECT ' . SQL_NO_CACHE . ' COUNT(*)
			FROM poller_output AS po
			LEFT JOIN data_local AS dl
			ON po.local_data_id = dl.id
			LEFT JOIN host AS h
			ON dl.host_id = h.id
			WHERE h.poller_id = ? OR h.id IS NULL',
			array($poller_id));

		if (cacti_sizeof($issues)) {
			$issue_list =  'DS[';
			$i = 0;

			foreach($issues as $issue) {
				$issue_list .= ($i > 0 ? ', ' : '') . $issue['local_data_id'];
				$i++;
			}

			$issue_list .= ']';
		}

		if ($count > $issues_limit) {
			$issue_list .= ", Additional Issues Remain.  Only showing first $issues_limit";
		}

		cacti_log("WARNING: Poller Output Table not Empty.  Issues: $count, $issue_list", true, 'POLLER');

		if (debounce_run_notification('poller_output_not_empty:' . $poller_id, 0)) {
			admin_email(__('Cacti System Warning'), __('WARNING: Poller Output Table not empty for poller id %d.  Issues: %d, %s.', $poller_id, $count, $issue_list));
		}

		db_execute_prepared('DELETE po
			FROM poller_output AS po
			LEFT JOIN data_local AS dl
			ON po.local_data_id = dl.id
			LEFT JOIN host AS h
			ON dl.host_id = h.id
			WHERE h.poller_id = ?
			OR h.id IS NULL',
			array($poller_id));
	}

	/**
	 * adjust for recent memory table problems in MariaDB and memory tables
	 * being pushed into swap
	 */
	if ($poller_id == 1 && read_config_option('poller_refresh_output_table') == 'on' && $total_pollers == 1) {
		db_execute('CREATE TABLE IF NOT EXISTS po LIKE poller_output');
		db_execute('RENAME TABLE poller_output TO poold, po TO poller_output');
		db_execute('DROP TABLE IF EXISTS poold');

		// The swapped-in copy inherits the engine, so only convert when it is
		// not already MEMORY. This drops a metadata-locking ALTER from every
		// poll cycle in the steady state.
		if (db_fetch_cell("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'poller_output'") != 'MEMORY') {
			db_execute('ALTER TABLE poller_output ENGINE=MEMORY');
		}

		// catch the unlikely event that the poller_output_boost is missing
		if (!db_table_exists('poller_output_boost')) {
			db_execute('CREATE TABLE poller_output_boost LIKE poller_output');
			db_execute('ALTER TABLE poller_output_boost ENGINE=InnoDB');
		}
	}

	// mainline
	if (read_config_option('poller_enabled') == 'on') {
		// determine the number of hosts to process per file
		$hosts_per_process = ceil(($poller_id == '1' ? $total_polling_hosts - 1 : $total_polling_hosts) / $concurrent_processes );

		$items_launched    = 0;

		// exit poller if spine is selected and file does not exist
		if (($poller_type == '2') && (!file_exists(read_config_option('path_spine')))) {
			cacti_log('ERROR: The spine path: ' . read_config_option('path_spine') . ' is invalid.  Poller can not continue!', true, 'POLLER');

			if (debounce_run_notification('poller_spine_path_invalid:' . $poller_id, 0)) {
				admin_email(__('Cacti System Warning'), __('ERROR: The spine path: %s is invalid for poller id %d.  Poller can not continue!', read_config_option('path_spine'), $poller_id));
			}

			exit;
		}

		// determine command name
		if ($poller_type == '2') {
			$command_string = cacti_escapeshellcmd(read_config_option('path_spine'));
			if (read_config_option('path_spine_config') != '' && file_exists(read_config_option('path_spine_config'))) {
				$extra_args = ' -C ' . cacti_escapeshellarg(read_config_option('path_spine_config'));
			} else {
				$extra_args = '';
			}

			$method         = 'spine';
			$total_procs    = $concurrent_processes * $max_threads;
			chdir(dirname(read_config_option('path_spine')));
		} elseif ($config['cacti_server_os'] == 'unix') {
			$command_string = cacti_escapeshellcmd(read_config_option('path_php_binary'));
			$extra_args     = '-q ' . cacti_escapeshellarg($config['base_path'] . '/cmd.php');
			$method         = 'cmd.php';
			$total_procs    = $concurrent_processes;
		} else {
			$command_string = cacti_escapeshellcmd(read_config_option('path_php_binary'));
			$extra_args     = '-q ' . cacti_escapeshellarg(strtolower($config['base_path'] . '/cmd.php'));
			$method         = 'cmd.php';
			$total_procs    = $concurrent_processes;
		}

		if (read_config_option('path_stderrlog') != '' && $config['cacti_server_os'] != 'win32') {
			$extra_parms = '>> ' . cacti_escapeshellarg(read_config_option('path_stderrlog')) . ' 2>&1';
		} else {
			$extra_parms = '';
		}

		if ($poller_id > 1) {
			$extra_args .= ' --mode=' . $config['connection'];
		}

		/* Populate each execution file with appropriate information */
		if (cacti_sizeof($polling_hosts)) {
			foreach ($polling_hosts as $item) {
				if ($host_count == 1) {
					$first_host = $item['id'];
				}

				if ($process_leveling != 'on') {
					/* the first process of the main poller also collects the Data Sources without a Device */
					if ($host_count == $hosts_per_process + ($poller_id == '1' && $started_processes == 0 ? 1 : 0)) {
						$last_host    = $item['id'];
						$change_proc  = true;
					}
				} else {
					if (isset($items_perhost[$item['id']])) {
						$items_launched += $items_perhost[$item['id']];
					}

					if (($items_launched >= $items_per_process) ||
						(cacti_sizeof($items_perhost) == $concurrent_processes)) {
						$last_host      = $item['id'];
						/* if this is the dummy entry for externally updated data sources
						 * that are not related to any host (host id = 0), do NOT change_proc */
						$change_proc    = ($item['id'] == 0 ? false : true);
						$items_launched = 0;
					}
				}

				$host_count ++;

				if ($change_proc) {
					exec_background($command_string, "$extra_args --poller=$poller_id --first=$first_host --last=$last_host" . ($mibs ? ' --mibs':''), $extra_parms);
					usleep(100000);

					$host_count   = 1;
					$change_proc  = false;
					$first_host   = 0;
					$last_host    = 0;

					$started_processes++;
				}
			}

			// launch the last process
			if ($host_count > 1) {
				$last_host = $item['id'];

				exec_background($command_string, "$extra_args --poller=$poller_id --first=$first_host --last=$last_host" . ($mibs ? ' --mibs':''), $extra_parms);
				usleep(100000);

				$started_processes++;
			}

			if ($poller_id == 1) {
				// insert the current date/time for graphs
				set_config_option('date', date('Y-m-d H:i:s'));

				// open a pipe to rrdtool for writing
				$rrdtool_pipe = rrd_init(true, true);
			}

			$rrds_processed = 0;
			$poller_finishing_dispatched = false;
			while (1) {
				$finished_processes = db_fetch_cell_prepared('SELECT ' . SQL_NO_CACHE . " count(*)
					FROM poller_time
					WHERE poller_id = ?
					AND end_time >'0000-00-00 00:00:00'",
					array($poller_id), '', true, $poller_db_cnn_id);

				if ($finished_processes >= $started_processes) {
					// all scheduled pollers are finished
					if ($poller_finishing_dispatched === false) {
						api_plugin_hook('poller_finishing');
						$poller_finishing_dispatched = true;
					}

					if ($poller_id == 1) {
						$rrds_processed = $rrds_processed + process_poller_output($rrdtool_pipe, true);
					} elseif ($config['connection'] != 'online') {
						/* truncate until formal remote management is supported */
						db_execute('TRUNCATE poller_output');
					}

					log_cacti_stats($loop_start, $method, $concurrent_processes, $max_threads,
						($poller_id == '1' ? $total_polling_hosts - 1 : $total_polling_hosts), $hosts_per_process, $num_polling_items, $rrds_processed);

					break;
				} else {
					if (read_config_option('log_verbosity') >= POLLER_VERBOSITY_MEDIUM || $debug) {
						print 'Waiting on ' . ($started_processes - $finished_processes) . ' of ' . $started_processes . " pollers.\n";
					}

					$mtb = microtime(true);

					// end the process if the runtime exceeds MAX_POLLER_RUNTIME, before output processing can delay it
					if (microtime(true) > $poller_start + MAX_POLLER_RUNTIME) {
						cacti_log('Maximum runtime of ' . MAX_POLLER_RUNTIME . ' seconds exceeded. Exiting.', true, 'POLLER');

						/* the next start is due within two seconds, so the data collectors are ended first */
						poller_end_collectors($poller_id);

						/* count this run as the last, so no further run is started after the runtime */
						$poller_runs_completed = $poller_runs - 1;

						if (debounce_run_notification('poller_max_runtime:' . $poller_id, 0)) {
							admin_email(__('Cacti System Warning'), __('Maximum runtime of %d seconds exceeded for poller id %d. Exiting.', MAX_POLLER_RUNTIME, $poller_id));
						}

						// generate a snmp notification
						snmpagent_poller_exiting();

						api_plugin_hook_function('poller_exiting');

						log_cacti_stats($loop_start, $method, $concurrent_processes, $max_threads,
							($poller_id == '1' ? $total_polling_hosts - 1 : $total_polling_hosts), $hosts_per_process, $num_polling_items, $rrds_processed);

						break;
					}

					if ($poller_id == 1) {
						$rrds_processed = $rrds_processed + process_poller_output($rrdtool_pipe);
					} elseif ($config['connection'] != 'online') {
						/* truncate until formal remote management is supported */
						db_execute('TRUNCATE poller_output');
					}

					if (microtime(true) - $mtb < 1) {
						/* wake for the end of the runtime rather than up to a second after it */
						usleep((int) (max(0, min(1, $poller_start + MAX_POLLER_RUNTIME - microtime(true) + 0.01)) * 1000000));
					}
				}
			}

			if ($poller_id == 1) {
				rrd_close($rrdtool_pipe);
			}
		}


		// process poller commands
		$commands = db_fetch_cell_prepared('SELECT ' . SQL_NO_CACHE . ' COUNT(*)
			FROM poller_command
			WHERE poller_id = ?',
			array($poller_id), '', true, $poller_db_cnn_id);

		if ($commands > 0) {
			$command_string = cacti_escapeshellcmd(read_config_option('path_php_binary'));
			$extra_args = '-q ' . cacti_escapeshellarg($config['base_path'] . '/poller_commands.php') . ' --poller=' . $poller_id;
			exec_background($command_string, $extra_args);
		} else {
			/* no re-index or Rechache present on this run
			 * in case, we have more PCOMMANDS than recaching, this has to be moved to poller_commands.php
			 * but then we'll have to call it each time to make sure, stats are updated */
			set_config_option('stats_recache_' . $poller_id, 'Poller:' . $poller_id . ' RecacheTime:0.0 DevicesRecached:0');
		}

		if ($method == 'spine') {
			$webroot = read_config_option('path_webroot');

			if (is_dir($webroot)) {
				chdir($webroot);
			}
		}
	} else {
		cacti_log('WARNING: The Cacti Data Collector is currently disabled!', true, 'POLLER');
	}

	$poller_runs_completed++;

	// push records updates to the main poller
	poller_push_data_to_main();

	// record the start time for this loop
	$loop_end  = microtime(true);
	$loop_time = $loop_end - $loop_start;

	if ($loop_time < $poller_interval) {
		// sleep the appropriate amount of time
		if ($poller_runs_completed < $poller_runs) {
			$plugin_start = microtime(true);

			// all plugins moved to core
			if ($poller_id == 1) {
				snmpagent_poller_bottom();
				dsstats_poller_bottom();
				dsdebug_poller_bottom();
				boost_poller_bottom();
			}

			api_plugin_hook('poller_bottom');

			// record the start time for this loop
			$loop_end      = microtime(true);
			$cur_loop_time = $loop_end - $loop_start;

			if ($poller_runs_completed == 1) {
				$sleep_time = $poller_interval - $cur_loop_time - $overhead_time;
			} else {
				$sleep_time = $poller_interval - $cur_loop_time;
			}

			// log some nice debug information
			if ($debug) {
				print 'Loop  Time is: ' . round($loop_time, 2) . "\n";
				print 'Sleep Time is: ' . round($sleep_time, 2) . "\n";
				print 'Total Time is: ' . round($loop_end - $poller_start, 2) . "\n";
 			}

			$plugin_end = microtime(true);
			if ($sleep_time > 0) {
				usleep(intval($sleep_time * 1000000));
			}

			api_plugin_hook('poller_top');

			$num_polling_items = db_fetch_cell('SELECT ' . SQL_NO_CACHE . ' COUNT(*)
				FROM poller_item AS pi
				INNER JOIN host AS h
				ON h.id = pi.host_id ' . $sql_where);
		}
	} else {
		cacti_log('WARNING: Cacti Polling Cycle Exceeded Poller Interval by ' . round($loop_end-$loop_start-$poller_interval, 2) . ' seconds', true, 'POLLER', $level);

		if (debounce_run_notification('poller_cycle_exceeded:' . $poller_id, 0)) {
			admin_email(__('Cacti System Warning'), __('WARNING: Cacti Polling Cycle Exceeded Poller Interval by ' . round($loop_end-$loop_start-$poller_interval, 2) . ' seconds', true, 'POLLER', $level));
		}
	}

	if (!$logged) {
		log_cacti_stats($loop_start, $method, $concurrent_processes, $max_threads,
			($poller_id == '1' ? $total_polling_hosts - 1 : $total_polling_hosts), $hosts_per_process, $num_polling_items, $rrds_processed);
	}
}

/**
 * Handles the poller heartbeat check. Used as part of Cacti's poller functionality.
 *
 * @return void No value is returned.
 */
function poller_heartbeat_check() {
	$poller_interval = read_poller_interval();

	$heartbeat_pollers = db_fetch_assoc_prepared('SELECT *, UNIX_TIMESTAMP() - UNIX_TIMESTAMP(last_status) AS heartbeat
		FROM poller
		WHERE disabled = ""
		HAVING heartbeat > ? * 2
		OR status = 6',
		array($poller_interval));

	if (cacti_sizeof($heartbeat_pollers)) {
		foreach($heartbeat_pollers as $p) {
			db_execute_prepared('UPDATE poller SET status = 6 WHERE id = ?', array($p['id']));

			if (debounce_run_notification('poller_heartbeat_' . $p['id'], 1800)) {
				$log_message = sprintf('WARNING: Poller[%s] with Name:%s is in Heartbeat Status', $p['id'], $p['name']);
				$email_message = __('WARNING: PollerID:%s with Name:%s is in Heartbeat Status', $p['id'], $p['name']);
				cacti_log($log_message, false, 'POLLER');
				admin_email(__('Poller in Heartbeat Mode'), $email_message);
			}
		}
	}
}

/* start post data processing */
if ($poller_id == 1) {
	multiple_poller_boost_check();
	poller_replicate_check();
	snmpagent_poller_bottom();
	boost_poller_bottom();
	dsstats_poller_bottom();
	dsdebug_poller_bottom();
	reports_poller_bottom();
	spikekill_poller_bottom();
	automation_poller_bottom();
	poller_maintenance();
	rrdcheck_poller_bottom();
	api_plugin_hook('poller_bottom');
	bad_index_check($mibs);
	host_status_cache_check();
	poller_heartbeat_check();
} else {
	// flush the boost table if in recovery mode
	if ($poller_id > 1 && $config['connection'] == 'recovery') {
		cacti_log('NOTE: Remote Data Collection to force processing of boost records.', true, 'POLLER');
		poller_recovery_flush_boost($poller_id);
	}

	automation_poller_bottom();
	poller_maintenance();
	api_plugin_hook('poller_bottom');
}

/**
 * Handles the host status cache check. Used as part of Cacti's poller functionality.
 *
 * @return void No value is returned.
 */
function host_status_cache_check() {
	$current = db_fetch_cell("SELECT MD5(variable)
		FROM (
			SELECT GROUP_CONCAT(CONCAT(status, '|', hosts)) AS variable
			FROM (
				SELECT status, COUNT(*) AS hosts
				FROM host
				GROUP BY status
			) AS rs
		) AS rs1");

	$last = read_config_option('host_status_cache');

	if ($last != $current) {
		$now = time();
		set_config_option('time_last_change_device', $now);
		set_config_option('time_last_change_site_device', $now);
		set_config_option('host_status_cache', $current);
	}
}

/**
 * Handles the bad index check. Used as part of Cacti's poller functionality.
 *
 * @param bool $mibs The mibs.
 *
 * @return void No value is returned.
 */
function bad_index_check($mibs) {
	if ($mibs == true) {
		$bad_index_devices = db_fetch_cell('SELECT GROUP_CONCAT(DISTINCT dl.host_id)
			FROM data_local dl
			LEFT JOIN data_template_data dtd
			ON dtd.local_data_id = dl.id
			WHERE dl.snmp_query_id > 0
			AND dl.snmp_index = ""
			AND dtd.active != ""');

		if ($bad_index_devices != '') {
			$bad_indexes = db_fetch_cell('SELECT COUNT(*)
				FROM data_local dl
				LEFT JOIN data_template_data dtd
				ON dtd.local_data_id = dl.id
				WHERE dl.snmp_query_id > 0
				AND dl.snmp_index = ""
				AND dtd.active != ""');


			$devices = explode(',', $bad_index_devices);
			$device_str = 'Device[' . implode('], Device[', $devices) . ']';

			cacti_log('WARNING: You have ' . cacti_sizeof($devices) . ' Devices with bad SNMP Indexes.  Devices: ' . $device_str . ' totalling ' . $bad_indexes . ' Data Sources.  Please Either Re-Index, Delete or Disable these Data Sources.', false, 'POLLER');
		}
	}
}

/**
 * Handles the poller table maintenance. Used as part of Cacti's poller functionality.
 *
 * @return void No value is returned.
 */
function poller_table_maintenance() {
	// catch the unlikely event that the poller_output_boost is missing
	if (!db_table_exists('poller_output_boost')) {
		db_execute('CREATE TABLE poller_output_boost LIKE poller_output');
		db_execute('ALTER TABLE poller_output_boost ENGINE=InnoDB');
	}

	boost_ensure_process_table();

	// catch the unlikely event that the poller_output_realtime is missing
	if (!db_table_exists('poller_output_realtime')) {
		db_execute('CREATE TABLE poller_output_realtime (
			local_data_id int(10) unsigned NOT NULL default "0",
			rrd_name varchar(19) NOT NULL default "",
			`time` timestamp NOT NULL default "0000-00-00 00:00:00",
			output text NOT NULL,
			poller_id varchar(256) NOT NULL default "1",
			PRIMARY KEY (local_data_id, rrd_name, time, poller_id),
			KEY poller_id (poller_id),
			KEY `time` (`time`))
			ENGINE=InnoDB
			ROW_FORMAT=Dynamic');
	}
}

/**
 * Handles the poller replicate check. Used as part of Cacti's poller functionality.
 *
 * @return void No value is returned.
 */
function poller_replicate_check() {
    global $config;
    include_once($config['base_path'] . '/lib/poller.php');

	$sync_interval = read_config_option('poller_sync_interval');

	if ($sync_interval == '') {
		$sync_interval = 7200;
	}

	$pollers = db_fetch_assoc_prepared("SELECT id
		FROM poller
		WHERE id > 1
		AND dbhost NOT IN ('localhost', '127.0.0.1', '')
		AND disabled = ''
		AND sync_interval != 0
		AND (last_sync = '0000-00-00 00:00:00' OR requires_sync IN ('on', 'go')
		OR (UNIX_TIMESTAMP()-UNIX_TIMESTAMP(last_sync) >= IFNULL(sync_interval, ?)))",
		array($sync_interval));

	if (cacti_sizeof($pollers)) {
		foreach($pollers as $poller) {
			$command_string = cacti_escapeshellcmd(read_config_option('path_php_binary'));
			$extra_args = '-q ' . cacti_escapeshellarg($config['base_path'] . '/cli/poller_replicate.php') . ' --poller=' . $poller['id'];
			exec_background($command_string, $extra_args);
		}
	}
}

/**
 * Takes the run lock of a data collector in the process registry. An earlier run of the same
 * collector that is still going on this host is ended, with its unfinished data collectors, so
 * that a late run costs at most one polling cycle; see poller_run_takeover(). A cron start does
 * not end an earlier run that started too recently to be overdue, by the same measure as the
 * timing check, as a second cron entry would; a --force start does. The entry of an earlier run
 * is stale once its process is gone, or its pid names a process started after the entry was
 * written or another program. A pid that cannot be checked here expires once its heartbeat is
 * older than its timeout. A pid registered on another host, or one this account cannot signal,
 * cannot be ended from here, so its entry is only retired once its heartbeat is older than its
 * timeout. Without a processes table the run goes on without the lock. Used as part of Cacti's
 * poller functionality.
 *
 * @param int $poller_id The poller ID.
 * @param bool $force Whether the start was a manual --force run.
 *
 * @return bool|null True when the lock was taken, false when an earlier run keeps it, or null
 *   when the lock cannot be checked.
 */
function poller_run_lock($poller_id, $force = false) {
	/* a run updates its heartbeat every polling loop, so one silent for two cron intervals is gone */
	$timeout = (read_config_option('cron_interval') == 60 ? 60 : 300) * 2;

	/* as at the other entry points, a registry without its table does not stop collection */
	if (!db_table_exists('processes')) {
		cacti_log(sprintf('WARNING: Poller[%d] cannot take its run lock, the processes table is missing', $poller_id), false, 'POLLER');

		return true;
	}

	cacti_process_registry_ensure_table();

	if (register_process('poller', 'master', $poller_id, getmypid(), $timeout)) {
		return true;
	}

	$r = db_fetch_row_prepared('SELECT *, UNIX_TIMESTAMP() - UNIX_TIMESTAMP(started) AS registered_age,
		UNIX_TIMESTAMP() - UNIX_TIMESTAMP(last_update) AS heartbeat_age
		FROM processes
		WHERE tasktype = ?
		AND taskname = ?
		AND taskid = ?',
		array('poller', 'master', $poller_id));

	/* the earlier run may have released the lock since; otherwise it cannot be read */
	if (!cacti_sizeof($r)) {
		return register_process('poller', 'master', $poller_id, getmypid(), $timeout) ? true : null;
	}

	$logged_pid = cacti_process_pid_for_log($r['pid']);

	if (!cacti_process_registry_row_is_local($r)) {
		$logged_host = preg_replace('/[\x00-\x1f\x7f]/', '?', (string) $r['hostname']);

		if ($r['heartbeat_age'] <= $r['timeout']) {
			cacti_log(sprintf('WARNING: Poller[%d] run lock is held by process %s on host %s, which cannot be checked from this host', $poller_id, $logged_pid, $logged_host), false, 'POLLER');

			return false;
		}

		cacti_log(sprintf('WARNING: Poller[%d] run lock of process %s on host %s has had no heartbeat for %d seconds and is retired', $poller_id, $logged_pid, $logged_host, $r['heartbeat_age']), false, 'POLLER');
	} elseif ($r['pid'] == getmypid() || (function_exists('posix_kill') && !is_system_pid($r['pid']) && !cacti_process_signalable($r['pid']))) {
		cacti_log(sprintf('WARNING: Poller[%d] earlier run, process %s, ended without releasing its run lock', $poller_id, $logged_pid), false, 'POLLER');
	} elseif (!function_exists('posix_kill') || is_system_pid($r['pid'])) {
		/* without posix nothing can be checked or ended here, so only the heartbeat counts */
		if (!poller_run_lock_unsignalled($poller_id, $r)) {
			return false;
		}
	} else {
		/* without /proc, or for a process of another account, the pid cannot be tied to the entry;
		 * where the start time is unknown the command line can still show another program */
		$registrant = cacti_process_is_registrant($r['pid'], $r['registered_age']);

		if ($registrant === null) {
			$registrant = poller_process_runs($r['pid'], array('poller.php'));
		}

		if ($registrant === false) {
			cacti_log(sprintf('WARNING: Poller[%d] earlier run, process %s, ended without releasing its run lock', $poller_id, $logged_pid), false, 'POLLER');
		} elseif ($registrant === null && $r['heartbeat_age'] > $r['timeout']) {
			cacti_log(sprintf('WARNING: Poller[%d] earlier run, process %s, cannot be checked on this host and has had no heartbeat for %d seconds, its run lock is retired', $poller_id, $logged_pid, $r['heartbeat_age']), false, 'POLLER');
		} elseif (!$force && $r['registered_age'] * 1.3 < MAX_POLLER_RUNTIME) {
			/* the timing check's measure: a start this soon after another is a second cron entry */
			cacti_log(sprintf('NOTE: Poller[%d] earlier run, process %s, started %d seconds ago and is not overdue', $poller_id, $logged_pid, $r['registered_age']), false, 'POLLER', POLLER_VERBOSITY_MEDIUM);

			return false;
		} elseif (!cacti_process_signalable($r['pid'], false) && !poller_process_ended()) {
			/* a run of another account */
			if (!poller_run_lock_unsignalled($poller_id, $r)) {
				return false;
			}
		} else {
			/* the entry passes to this start before anything is signalled, so the lock is never free
			 * while the earlier run ends, and of two starts only one ends it and its collectors */
			if (!poller_run_lock_transfer($r, $timeout)) {
				cacti_log(sprintf('NOTE: Poller[%d] earlier run, process %s, is being ended by another start', $poller_id, $logged_pid), false, 'POLLER', POLLER_VERBOSITY_MEDIUM);

				return false;
			}

			poller_run_takeover($poller_id, $r);

			return true;
		}
	}

	cacti_process_registry_retire($r);

	return register_process('poller', 'master', $poller_id, getmypid(), $timeout);
}

/**
 * Passes the run lock entry of an earlier run to this start, as long as it still names that run.
 * Used as part of Cacti's poller functionality.
 *
 * @param array $r The registry entry of the earlier run.
 * @param int $timeout The timeout of this start's entry.
 *
 * @return bool True when the entry now names this start, false when another start changed it first.
 */
function poller_run_lock_transfer($r, $timeout) {
	$set    = 'pid = ?, timeout = ?, started = NOW(), last_update = NOW()';
	$params = array(getmypid(), $timeout);

	/* the same columns register_process() writes */
	if (cacti_process_registry_has_hostname()) {
		$set     .= ', hostname = ?';
		$params[] = cacti_process_registry_hostname();
	}

	if (PHP_SAPI == 'cli' && db_column_exists('processes', 'connection_id')) {
		$set .= ', connection_id = CONNECTION_ID()';
	}

	$updated = db_execute_prepared("UPDATE processes
		SET $set
		WHERE id = ?
		AND tasktype = ?
		AND taskname = ?
		AND taskid = ?
		AND pid = ?",
		array_merge($params, array($r['id'], $r['tasktype'], $r['taskname'], $r['taskid'], $r['pid'])));

	/* a failed statement's error logging can overwrite the shared affected-row count */
	return $updated !== false && db_affected_rows() > 0;
}

/**
 * Whether the last posix call failed because its process does not exist. Used as part of Cacti's
 * poller functionality.
 *
 * @return bool True when the process had ended.
 */
function poller_process_ended() {
	return function_exists('posix_get_last_error') && posix_get_last_error() === 3;
}

/**
 * Applies the heartbeat rule to the run lock of an earlier run that cannot be signalled from this
 * start: without posix, or for a process of another account. It keeps the lock while its
 * heartbeat is recent. Used as part of Cacti's poller functionality.
 *
 * @param int $poller_id The poller ID.
 * @param array $r The registry entry of the earlier run.
 *
 * @return bool True when the entry may be retired, false when the earlier run keeps the lock.
 */
function poller_run_lock_unsignalled($poller_id, $r) {
	$logged_pid = cacti_process_pid_for_log($r['pid']);

	if ($r['heartbeat_age'] <= $r['timeout']) {
		cacti_log(sprintf('WARNING: Poller[%d] earlier run, process %s, cannot be signalled from this start and keeps the run lock', $poller_id, $logged_pid), false, 'POLLER');

		return false;
	}

	cacti_log(sprintf('WARNING: Poller[%d] earlier run, process %s, cannot be signalled from this start, has had no heartbeat for %d seconds and is retired', $poller_id, $logged_pid, $r['heartbeat_age']), false, 'POLLER');

	return true;
}

/**
 * Ends an earlier run of a data collector that is still going on this host, and its unfinished
 * data collectors, so that the new start can collect in the same cycle. The earlier run gets
 * SIGTERM, which its signal handler acts on by ending its data collectors, and about two seconds
 * to end. Then it, and every data collector it listed as unfinished in poller_time that is still
 * alive, gets SIGKILL. The administrator is told, at most once an hour. The caller has already
 * passed the registry entry of the earlier run to this start. Used as part of Cacti's poller functionality.
 *
 * @param int $poller_id The poller ID.
 * @param array $r The registry entry of the earlier run.
 *
 * @return void No value is returned.
 */
function poller_run_takeover($poller_id, $r) {
	global $poller_db_cnn_id;

	$logged_pid = cacti_process_pid_for_log($r['pid']);

	/* read first: the signal handler of the earlier run clears the rows of the processes it ends */
	$collectors = array_column((array) db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' pid,
		UNIX_TIMESTAMP() - UNIX_TIMESTAMP(start_time) AS age
		FROM poller_time
		WHERE poller_id = ?
		AND end_time=\'0000-00-00 00:00:00\'',
		array($poller_id), true, $poller_db_cnn_id), 'age', 'pid');

	$start = array((int) $r['pid'] => poller_process_start($r['pid']));

	if (!cacti_process_kill($r['pid'], defined('SIGTERM') ? SIGTERM : 15, 'POLLER')) {
		cacti_log(sprintf('WARNING: Poller[%d] earlier run, process %s, ended as this start took over its run lock', $poller_id, $logged_pid), false, 'POLLER', POLLER_VERBOSITY_LOW);
	} else {
		cacti_log(sprintf('WARNING: Poller[%d] earlier run, process %s, is still running and is ended so this start can collect', $poller_id, $logged_pid), false, 'POLLER', POLLER_VERBOSITY_LOW);

		if (cacti_sizeof(poller_await_processes(array((int) $r['pid']), 2, $start))) {
			cacti_log(sprintf('WARNING: Poller[%d] earlier run, process %s, did not end and was killed', $poller_id, $logged_pid), false, 'POLLER', POLLER_VERBOSITY_LOW);
		}
	}

	/* a process killed by a signal can leave its statement running */
	cacti_process_kill_db_connection($r);

	poller_end_collectors($poller_id, 0, $collectors);

	if (debounce_run_notification('poller_run_takeover:' . $poller_id, 3600)) {
		admin_email(__('Cacti System Warning'), __('The earlier run of poller id %d was still running at the next start and was ended, please investigate.', $poller_id));
	}
}

/**
 * Ends the data collector processes of a poller that are listed as unfinished in poller_time, and
 * clears their rows. They get SIGTERM, up to $grace seconds to end, and then SIGKILL. A pid is
 * only signalled while it names the data collector its row was written for; where that cannot be
 * checked, only while the row is younger than two cron intervals, as for the run lock. Used as
 * part of Cacti's poller functionality.
 *
 * @param int $poller_id The poller ID.
 * @param int|float $grace The most seconds to wait for the processes to end after SIGTERM.
 * @param array $pids Further data collectors of this poller read earlier, the age of each row keyed
 *   by its pid.
 *
 * @return void No value is returned.
 */
function poller_end_collectors($poller_id, $grace = 1, $collectors = null) {
	global $poller_db_cnn_id;

	if ($collectors === null) {
		$rows = db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' pid,
			UNIX_TIMESTAMP() - UNIX_TIMESTAMP(start_time) AS age
			FROM poller_time
			WHERE poller_id = ?
			AND end_time=\'0000-00-00 00:00:00\'',
			array($poller_id), true, $poller_db_cnn_id);
	} else {
		$rows = array();

		foreach ($collectors as $pid => $age) {
			$rows[] = array('pid' => $pid, 'age' => $age);
		}
	}

	/* a row outlives its process after a crash or restart, and the pid can then name another process */
	$timeout = (read_config_option('cron_interval') == 60 ? 60 : 300) * 2;
	$pids    = array();

	foreach ((array) $rows as $row) {
		$pid        = (int) $row['pid'];
		$logged_pid = cacti_process_pid_for_log($row['pid']);

		/* one that has ended, or that this account may not signal, is left alone */
		if (isset($pids[$pid]) || !cacti_process_signalable($pid, false) || !cacti_sizeof(poller_processes_running(array($pid)))) {
			continue;
		}

		$collector = poller_collector_identity($pid, $row['age']);

		if ($collector === false) {
			cacti_log("WARNING: Poller process with pid '$logged_pid' is not the data collector its poller_time row names and is not signalled", true, 'POLLER', POLLER_VERBOSITY_LOW);
		} elseif ($collector === null && $row['age'] > $timeout) {
			cacti_log(sprintf("WARNING: Poller process with pid '%s' cannot be checked on this host and its poller_time row is %d seconds old, it is not signalled", $logged_pid, $row['age']), true, 'POLLER', POLLER_VERBOSITY_LOW);
		} else {
			cacti_log("WARNING: Termination poller process with pid '$logged_pid'", true, 'POLLER', POLLER_VERBOSITY_LOW);

			$pids[$pid] = $pid;
		}
	}

	foreach (poller_end_processes($pids, $grace) as $pid) {
		$logged_pid = cacti_process_pid_for_log($pid);
		cacti_log("WARNING: Poller process with pid '$logged_pid' did not end and was killed", true, 'POLLER', POLLER_VERBOSITY_LOW);
	}

	if ($collectors === null) {
		db_execute_prepared('DELETE FROM poller_time
			WHERE poller_id = ?
			AND end_time = \'0000-00-00 00:00:00\'',
			array($poller_id), true, $poller_db_cnn_id);
	} elseif (cacti_sizeof($collectors)) {
		/* only the rows read before the earlier run was ended: a later start may have written its own */
		db_execute_prepared('DELETE FROM poller_time
			WHERE poller_id = ?
			AND end_time = \'0000-00-00 00:00:00\'
			AND pid IN (' . implode(', ', array_fill(0, cacti_sizeof($collectors), '?')) . ')',
			array_merge(array($poller_id), array_map('intval', array_keys($collectors))), true, $poller_db_cnn_id);
	}
}

/**
 * Whether a pid still names the data collector a poller_time row was written for: cmd.php or spine,
 * started no later than the row, which the data collector writes once it runs. Where the start
 * time is unknown, the command line alone decides. Used as part of Cacti's poller functionality.
 *
 * @param int $pid The pid of the row.
 * @param int $age The seconds since the row was written.
 * @param string $proc_root The root of the process file system.
 *
 * @return bool|null Whether the pid names the data collector, or null when /proc cannot tell.
 */
function poller_collector_identity($pid, $age, $proc_root = '/proc') {
	$runs = poller_process_runs($pid, array('cmd.php', 'spine', basename((string) read_config_option('path_spine'))), $proc_root);

	if ($runs !== true) {
		return $runs;
	}

	$process_age = cacti_process_age($pid, $proc_root);

	/* NOW() drops the fraction of a second, and the two ages are read a moment apart */
	return $process_age === null || $process_age + 2 >= (float) $age;
}

/**
 * Whether a process runs one of the named programs, by the base names of its command line.
 * Used as part of Cacti's poller functionality.
 *
 * @param int $pid The pid of the process.
 * @param array $programs The base names of the programs.
 * @param string $proc_root The root of the process file system.
 *
 * @return bool|null Whether it runs one of them, or null when /proc cannot tell.
 */
function poller_process_runs($pid, $programs, $proc_root = '/proc') {
	$path    = $proc_root . '/' . (int) $pid . '/cmdline';
	$cmdline = is_readable($path) ? @file_get_contents($path) : false;

	if ($cmdline === false || $cmdline === '') {
		return null;
	}

	foreach (explode("\0", $cmdline) as $argument) {
		if ($argument !== '' && in_array(basename($argument), $programs, true)) {
			return true;
		}
	}

	return false;
}

/**
 * Sends SIGTERM to processes, waits up to $grace seconds for them to end, and sends SIGKILL to the
 * ones still running. Used as part of Cacti's poller functionality.
 *
 * @param array $pids The pids of the processes.
 * @param int|float $grace The most seconds to wait after SIGTERM.
 *
 * @return array The pids that were still running and were sent SIGKILL.
 */
function poller_end_processes($pids, $grace) {
	$running = array();
	$starts  = array();

	/* the signal numbers are only defined with pcntl, which a host with posix may not load */
	foreach ($pids as $pid) {
		$starts[(int) $pid] = poller_process_start($pid);

		if (cacti_process_kill($pid, defined('SIGTERM') ? SIGTERM : 15, 'POLLER')) {
			$running[] = (int) $pid;
		}
	}

	return poller_await_processes($running, $grace, $starts);
}

/**
 * Waits up to $grace seconds for signalled processes to end, and sends SIGKILL to the ones still
 * running. Used as part of Cacti's poller functionality.
 *
 * @param array $running The pids of the processes.
 * @param int|float $grace The most seconds to wait.
 * @param array $starts The start times of the processes, by pid, read before they were signalled.
 *
 * @return array The pids that were still running and were sent SIGKILL.
 */
function poller_await_processes($running, $grace, $starts = array()) {
	$deadline = microtime(true) + $grace;
	$running  = poller_processes_running($running, $starts);

	while (cacti_sizeof($running) && microtime(true) < $deadline) {
		usleep(50000);

		$running = poller_processes_running($running, $starts);
	}

	foreach ($running as $pid) {
		cacti_process_kill($pid, defined('SIGKILL') ? SIGKILL : 9, 'POLLER');
	}

	return $running;
}

/**
 * Returns the processes that are still running. One that has ended but has not yet been reaped by
 * its parent is not, nor is one whose pid now names a process started since its start time was
 * read. Used as part of Cacti's poller functionality.
 *
 * @param array $pids The pids of the processes.
 * @param array $starts The start times of the processes, by pid, where they were read.
 *
 * @return array The pids of the processes still running.
 */
function poller_processes_running($pids, $starts = array()) {
	$running = array();

	foreach ($pids as $pid) {
		if (!cacti_process_signalable($pid)) {
			continue;
		}

		$fields = poller_process_stat($pid);

		if ($fields === null) {
			$running[] = $pid;
		} elseif ($fields[0] !== 'Z' && (!isset($starts[$pid]) || $starts[$pid] === $fields[19])) {
			$running[] = $pid;
		}
	}

	return $running;
}

/**
 * Returns the start time of a process, in clock ticks since boot, as /proc gives it. Used as part of
 * Cacti's poller functionality.
 *
 * @param int $pid The pid of the process.
 *
 * @return string|null The start time, or null when /proc cannot tell.
 */
function poller_process_start($pid) {
	$fields = poller_process_stat($pid);

	return $fields === null ? null : $fields[19];
}

/**
 * Returns the fields of /proc/<pid>/stat that follow the command name, from the state on. The
 * command name can hold spaces and parentheses, so the fields start after its last parenthesis.
 * Used as part of Cacti's poller functionality.
 *
 * @param int $pid The pid of the process.
 *
 * @return array|null The fields, or null when /proc cannot tell.
 */
function poller_process_stat($pid) {
	$path = '/proc/' . (int) $pid . '/stat';
	$stat = is_readable($path) ? @file_get_contents($path) : false;

	if ($stat === false || strrpos($stat, ')') === false) {
		return null;
	}

	$fields = preg_split('/\s+/', trim(substr($stat, strrpos($stat, ')') + 1)));

	return cacti_sizeof($fields) > 19 ? $fields : null;
}

/**
 * Reports a start that an earlier run of the same data collector keeps the run lock from. Used as
 * part of Cacti's poller functionality.
 *
 * @param int $poller_id The poller ID.
 * @param bool $forced Whether the start was a manual --force run.
 *
 * @return void No value is returned.
 */
function poller_run_lock_refused($poller_id, $forced) {
	$refusal = sprintf('Poller[%d] is still running from an earlier start, exiting without collecting', $poller_id);

	/* cron mails any output, so only a manual run that cannot collect reports on STDERR */
	if ($forced) {
		fwrite(STDERR, $refusal . PHP_EOL);
	}

	cacti_log('NOTE: ' . $refusal, false, 'POLLER', $forced ? POLLER_VERBOSITY_LOW : POLLER_VERBOSITY_MEDIUM);
}

/**
 * Handles the poller enabled check. Used as part of Cacti's poller functionality.
 *
 * @param int $poller_id The poller ID.
 *
 * @return void No value is returned.
 */
function poller_enabled_check($poller_id) {
	global $poller_db_cnn_id;

	$poller_disabled = db_fetch_cell_prepared('SELECT disabled
		FROM poller
		WHERE id = ?',
		array($poller_id), '', true, $poller_db_cnn_id);

	$system_enabled = read_config_option('poller_enabled');

	$should_exit = false;
	if ($system_enabled == '') {
		cacti_log('WARNING: System Polling is Disabled!  Therefore, data collection from the poller will be suspended till re-enabled.', true, 'SYSTEM');
		$should_exit = true;
	}

	if ($poller_disabled == 'on') {
		cacti_log('WARNING: Poller ' . $poller_id . ' is Disabled.  Therefore, data collection for this Poller will be suspended till it\'s re-enabled.', true, 'SYSTEM');
		$should_exit = true;
	}

	if ($should_exit) {
		db_execute_prepared('UPDATE poller
			SET last_status=NOW()
			WHERE id = ?',
			array($poller_id), true, $poller_db_cnn_id);

		exit(1);
	}
}

/**
 * Handles the log cacti stats. Used as part of Cacti's poller functionality.
 *
 * @param float $loop_start The loop start.
 * @param string $method The method.
 * @param int $concurrent_processes The concurrent processes.
 * @param int $max_threads The max threads.
 * @param int $num_hosts The num hosts.
 * @param int $hosts_per_process The hosts per process.
 * @param int $num_polling_items The num polling items.
 * @param int $rrds_processed The rrds processed.
 *
 * @return void No value is returned.
 */
function log_cacti_stats($loop_start, $method, $concurrent_processes, $max_threads, $num_hosts,
	$hosts_per_process, $num_polling_items, $rrds_processed) {
	global $poller_id, $poller_db_cnn_id, $logged;

	// get the poller data
	$poller = db_fetch_row_prepared('SELECT *
		FROM poller
		WHERE id = ?',
		array($poller_id), true, $poller_db_cnn_id);

	// take time and log performance data
	$loop_end = microtime(true);

	$perf_data = array(
		round($loop_end-$loop_start,4),
		$method,
		$concurrent_processes,
		$max_threads,
		$num_hosts,
		$hosts_per_process,
		$num_polling_items,
		$rrds_processed
	);

	$cacti_stats = vsprintf('Time:%01.4f Method:%s Processes:%s Threads:%s Hosts:%s HostsPerProcess:%s DataSources:%s RRDsProcessed:%s', $perf_data);
	cacti_log('STATS: ' . $cacti_stats , true, 'SYSTEM');

	// insert poller stats into the settings table
	if ($poller_id > 1) {
		set_config_option('stats_poller_' . $poller_id, $cacti_stats);
	} else {
		set_config_option('stats_poller', $cacti_stats);
	}

	if (is_array($poller) && array_key_exists('min_time', $poller)) {
		// calculate min/max/average timings
		$total_time  = $loop_end-$loop_start;
		$total_polls = $poller['total_polls'];

		if ($total_time < $poller['min_time'] || $poller['min_time'] == '') {
			$min_time = $total_time;
		} else {
			$min_time = $poller['min_time'];
		}

		if ($total_time > $poller['max_time'] || $poller['max_time'] == '') {
			$max_time = $total_time;
		} else {
			$max_time = $poller['max_time'];
		}

		$avg_time = (($total_polls * $poller['avg_time']) + $total_time) / ($total_polls + 1);

		// insert poller stats into the poller table
		db_execute_prepared('INSERT INTO poller
			(id, total_time, min_time, max_time, avg_time, total_polls, last_update, last_status, status)
			VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW(), 2)
			ON DUPLICATE KEY UPDATE
			total_time = VALUES(total_time),
			min_time = VALUES(min_time),
			max_time = VALUES(max_time),
			avg_time = VALUES(avg_time),
			total_polls = VALUES(total_polls),
			last_update = VALUES(last_update),
			last_status = VALUES(last_status),
			status = VALUES(status)',
			array($poller_id, round($total_time, 4), $min_time, $max_time, $avg_time, $total_polls + 1), true, $poller_db_cnn_id);
	}

	// update snmpcache, the SNMP Agent only serves the main data collector
	if ($poller_id == 1) {
		snmpagent_cacti_stats_update($perf_data);
	}

	api_plugin_hook_function('cacti_stats_update', $perf_data);

	$logged = true;
}

/**
 * Handles the multiple poller boost check. Used as part of Cacti's poller functionality.
 *
 * @return void No value is returned.
 */
function multiple_poller_boost_check() {
	$pollers = db_fetch_cell('SELECT COUNT(*) FROM poller WHERE disabled="" AND id > 1');

	if ($pollers > 0 && read_config_option('boost_rrd_update_enable') == '') {
		cacti_log('NOTE: A second Cacti data collector has been added.  Therefore, enabling boost automatically!', false, 'POLLER');

		if (debounce_run_notification('boost_auto_enabled', 0)) {
			admin_email(__('Cacti System Notification'), __('NOTE: A second Cacti data collector has been added.  Therefore, enabling boost automatically!'));
		}

		set_config_option('boost_rrd_update_enable', 'on');
		set_config_option('boost_rrd_update_system_enable', 'on');
	}
}

/**
 * Function for bulk spikekill that only runs on the main cacti server. Used as part of Cacti's
 * poller functionality.
 *
 * @return void No value is returned.
 */
function spikekill_poller_bottom () {
    global $config;
    include_once($config['base_path'] . '/lib/poller.php');

    $command_string = cacti_escapeshellcmd(read_config_option('path_php_binary'));
    $extra_args = '-q ' . cacti_escapeshellarg($config['base_path'] . '/poller_spikekill.php');
    exec_background($command_string, $extra_args);
}

/**
 * Displays version information. Used as part of Cacti's poller functionality.
 *
 * @return void No value is returned.
 */
function display_version() {
	$version = get_cacti_version();
	print "Cacti Main Poller, Version $version, " . COPYRIGHT_YEARS . "\n";
}

/**
 * Displays the usage of the function. Used as part of Cacti's poller functionality.
 *
 * @return void No value is returned.
 */
function display_help() {
	display_version();

	print "\nusage: poller.php [--poller=ID] [--force] [--debug]\n\n";
	print "Cacti's main poller.  This poller is the launcher of cmd.php, spine, and all other\n";
	print "background processes.  It is the heart of Cacti's data collection engine.\n\n";
	print "Optional:\n";
	print "    --poller=ID    Run as the poller indicated and not the default poller.\n";
	print "    --force        Override poller overrun detection and force a poller run.\n";
	print "    --debug|-d     Output debug information.  Similar to cacti's DEBUG logging level.\n\n";
}
