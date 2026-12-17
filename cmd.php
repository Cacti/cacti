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

require_once(__DIR__ . '/include/cli_check.php');
if (function_exists('pcntl_async_signals')) {
	pcntl_async_signals(true);
} else {
	declare(ticks = 100);
}

ini_set('max_execution_time', '0');
ini_set('memory_limit', '-1');

// process calling arguments
$parms = $_SERVER['argv'];
array_shift($parms);

$first      = NULL;
$last       = NULL;
$allhost    = true;
$debug      = false;
$mibs       = false;
$mode       = 'online';
$sessions   = array();
$downhosts  = array();
$host_count = 0;
$tot_errors = 0;
$poller_id  = $config['poller_id'];
$pmessage   = false;
$help       = false;
$version    = false;

if (sizeof($parms)) {
	foreach($parms as $parameter) {
		if (strpos($parameter, '=')) {
			[$arg, $value] = explode('=', $parameter, 2);
		} else {
			$arg = $parameter;
			$value = '';
		}

		switch ($arg) {
		case '--version':
		case '-V':
		case '-v':
			$version = true;

			break;
		case '--help':
		case '-H':
		case '-h':
			$help = true;

			break;
		case '--poller':
		case '-p':
			$pmessage = true;
			$poller_id = $value;

			break;
		case '--first':
		case '-f':
			$first   = $value;
			$allhost = false;

			break;
		case '--last':
		case '-l':
			$last    = $value;
			$allhost = false;

			break;
		case '--mibs':
		case '-m':
			$mibs = true;

			break;
		case '--mode':
		case '-N':
			$mode = $value;

			break;
		case '--debug':
		case '-d':
			$debug = true;

			break;
		default:
			print "ERROR: Invalid Argument: ($arg)" . PHP_EOL . PHP_EOL;
			display_help();
			exit(1);
		}
	}
}

require_once($config['base_path'] . '/lib/snmp.php');
require_once($config['base_path'] . '/lib/poller.php');
require_once($config['base_path'] . '/lib/rrd.php');
require_once($config['base_path'] . '/lib/ping.php');

// decode the shared SNMP auth cache (or build a per-process copy) once at startup
snmp_auth_cache_load();

if ($version) {
	display_version();
	exit;
} elseif ($help) {
	display_help();
	exit;
}

global $poller_db_cnn_id, $remote_db_cnn_id, $cactiphp, $using_proc_function;
global $poller_id, $sessions, $downhosts, $print_data_to_stdout;

$maxwidth   = get_max_column_width();

if ($pmessage) {
	cacti_log('Forcing poller to ' . $value, true, 'POLLER', POLLER_VERBOSITY_HIGH);
}

if ($config['poller_id'] > 1 && $config['connection'] == 'online') {
	$poller_db_cnn_id = $remote_db_cnn_id;
} else {
	$poller_db_cnn_id = false;
}

if ($first == NULL && $last == NULL) {
	// This is valid
} elseif (!is_numeric($first) || $first < 0) {
	cacti_log('FATAL: The first host in the host range is invalid!', true, 'POLLER');
	exit(-1);
} elseif (!is_numeric($last) || $last < 0) {
	cacti_log('FATAL: The last host in the host range is invalid!', true, 'POLLER');
	exit(-1);
} elseif ($last < $first) {
	cacti_log('FATAL: The first host must always be less or equal to the last host!', true, 'POLLER');
	exit(-1);
}

// verify the poller_id
if (!is_numeric($poller_id) || $poller_id < 1) {
	cacti_log('FATAL: The poller needs to be a positive numeric value', true, 'POLLER');
	exit(-1);
}

// notify cacti processes that a poller is running
record_cmdphp_started();

$exists = db_fetch_cell_prepared('SELECT COUNT(*)
	FROM host
	WHERE poller_id = ?',
	array($poller_id));

if ($exists == 0 && $poller_id > 1) {
	record_cmdphp_done();
	db_close();
	exit(-1);
}

// install signal handlers for UNIX only
if (function_exists('pcntl_signal')) {
	pcntl_signal(SIGTERM, 'sig_handler');
	pcntl_signal(SIGINT, 'sig_handler');
}

// record the start time
$start = microtime(true);
$poller_interval = read_poller_interval();
$cron_interval   = read_config_option('cron_interval');
$active_profiles = read_config_option('active_profiles');

// check arguments
if ($allhost) {
	$sql_where1 = '';
	$sql_where2 = '';
	$sql_where3 = '';

	$params1    = array($poller_id);
	$params2    = array($poller_id, POLLER_ACTION_SCRIPT_PHP, POLLER_ACTION_SCRIPT_PHP_COUNT);
	$params3    = array($poller_interval, $poller_interval, 0, $poller_interval, $poller_id);
} else {
	$sql_where0 = 'WHERE poller_id > ?';
	$sql_where1 = ' AND ((h.id >= ? AND h.id <= ?) OR h.id IS NULL)';
	$sql_where2 = ' AND pi.host_id >= ? AND pi.host_id <= ?';
	$sql_where3 = ' AND pi.host_id >= ? AND pi.host_id <= ?';

	$params1    = array($poller_id, $first, $last);
	$params2    = array($poller_id, POLLER_ACTION_SCRIPT_PHP, POLLER_ACTION_SCRIPT_PHP_COUNT, $first, $last);

	if ($cron_interval == $poller_interval) {
		$params3    = array($poller_interval, $poller_interval, 0, $poller_interval, $poller_id, $first, $last);
	} else {
		$params3    = array($poller_interval, $poller_interval, $poller_interval, $poller_interval, $poller_id, $first, $last);
	}
}

if ($debug) {
	$print_data_to_stdout = true;
	$medium = POLLER_VERBOSITY_LOW;
	$hmedium = POLLER_VERBOSITY_LOW;
} elseif ($allhost) {
	$print_data_to_stdout = true;
	$medium  = POLLER_VERBOSITY_LOW;
	$hmedium = POLLER_VERBOSITY_MEDIUM;
} else {
	$print_data_to_stdout = false;
	$medium  = POLLER_VERBOSITY_MEDIUM;
	$hmedium = POLLER_VERBOSITY_MEDIUM;
}

// address potential exploits
input_validate_input_number($first);
input_validate_input_number($last);

if ($active_profiles != 1) {
	$poller_items = db_fetch_assoc_prepared("SELECT " . SQL_NO_CACHE . " *
		FROM poller_item AS pi
		LEFT JOIN host AS h
		ON h.id = pi.host_id
		WHERE pi.poller_id = ?
		AND (h.disabled = '' OR h.disabled IS NULL)
		$sql_where1
		AND pi.rrd_next_step <= 0
		ORDER by pi.host_id",
		$params1);

	$script_server_calls = db_fetch_cell_prepared("SELECT " . SQL_NO_CACHE . " COUNT(*)
		FROM poller_item AS pi
		LEFT JOIN host AS h
		ON h.id = pi.host_id
		WHERE pi.poller_id = ?
		AND (h.disabled = '' OR h.disabled IS NULL)
		AND pi.action IN(?, ?)
		$sql_where2
		AND pi.rrd_next_step <= 0",
		$params2);

	// setup next polling interval
	db_execute_prepared("UPDATE poller_item AS pi
		SET rrd_next_step = IF(rrd_step = ?, 0, IF(rrd_next_step - ? < 0, rrd_step - ?, rrd_next_step - ?))
		WHERE poller_id = ?
		$sql_where3",
		$params3);
} else {
	$poller_items = db_fetch_assoc_prepared("SELECT " . SQL_NO_CACHE . " *
		FROM poller_item AS pi
		LEFT JOIN host AS h
		ON h.id = pi.host_id
		WHERE pi.poller_id = ?
		AND (h.disabled = '' OR h.disabled IS NULL)
		$sql_where1
		ORDER by pi.host_id",
		$params1);

	$script_server_calls = db_fetch_cell_prepared("SELECT " . SQL_NO_CACHE . " COUNT(*)
		FROM poller_item AS pi
		LEFT JOIN host AS h
		ON h.id = pi.host_id
		WHERE pi.poller_id = ?
		AND (h.disabled = '' OR h.disabled IS NULL)
		AND pi.action IN(?, ?)
		$sql_where2",
		$params2);
}

if (cacti_sizeof($poller_items) && read_config_option('poller_enabled') == 'on') {
	$host_down    = false;
	$new_host     = true;
	$last_host    = '';
	$output_array = array();
	$output_count = 0;
	$error_ds     = array();
	$width_dses   = array();
	$snmp_batch   = array();

	/* startup Cacti php polling server and include the
	 * include file for script processing
	 */
	if ($script_server_calls > 0) {
		$cactides = array(
			0 => array('pipe', 'r'), // stdin is a pipe that the child will read from
			1 => array('pipe', 'w'), // stdout is a pipe that the child will write to
			2 => array('pipe', 'w')  // stderr is a pipe to write to
		);

		$php_path = cacti_escapeshellcmd(read_config_option('path_php_binary'));
		$script   = cacti_escapeshellarg($config['base_path'] . '/script_server.php');

		$command = $php_path . ' -q ' . $script .
			' --environ=' . cacti_escapeshellarg('cmd') .
			' --poller='  . cacti_escapeshellarg((string) $poller_id) .
			' --mode='    . cacti_escapeshellarg($config['connection']);

		$cactiphp = proc_open($command, $cactides, $pipes);

		if (is_resource($cactiphp)) {
			$output = fgets($pipes[1], 1024);

			if (substr_count((string) $output, 'Started') != 0) {
				cacti_log('PHP Script Server Started Properly', $print_data_to_stdout, 'POLLER', POLLER_VERBOSITY_HIGH);
			} else {
				/* the script server is started through a shell, so a missing or failing PHP binary
				 * still yields a process; end it rather than write to its pipes */
				cacti_log('ERROR: The PHP Script Server did not report its start', $print_data_to_stdout, 'POLLER');

				foreach ($pipes as $pipe) {
					fclose($pipe);
				}

				proc_terminate($cactiphp);
				proc_close($cactiphp);

				$cactiphp = false;
			}
		} else {
			cacti_log('ERROR: Unable to start the PHP Script Server', $print_data_to_stdout, 'POLLER');
		}

		/* without a script server process exec_poll_php() answers script server
		 * items with nothing: data items store U, re-index checks see an empty
		 * value. Running such a script on its own takes other arguments. */
		$using_proc_function = true;
	} else {
		$using_proc_function = false;
		$cactiphp = false;
	}

	foreach ($poller_items as $item) {
		$ds      = $item['local_data_id'];
		$host_id = $item['host_id'];

		// check for host change
		if ($host_id != $last_host) {
			// flush the previous host's deferred SNMP batch before its stats/output flush
			if (cacti_sizeof($snmp_batch)) {
				cmd_snmp_collect_batch($snmp_batch, $output_array, $output_count, $width_dses, $error_ds, $itemcnt);
				$snmp_batch = array();
			}

			$new_host       = true;
			$host_down      = false;
			$set_spike_kill = false;

			if ($last_host != '') {
				$host_end = microtime(true);

				if ($output_count > 0) {
					cacti_log("Device[$last_host] Writing $output_count items to Poller Output Table", $print_data_to_stdout, 'POLLER', debug_level($last_host, POLLER_VERBOSITY_MEDIUM));

					db_execute('INSERT IGNORE INTO poller_output
						(local_data_id, rrd_name, time, output)
						VALUES ' . implode(', ', $output_array), true, $poller_db_cnn_id);

					if (read_config_option('boost_rrd_update_enable') == 'on') {
						db_execute('INSERT IGNORE INTO poller_output_boost
							(local_data_id, rrd_name, time, output)
							VALUES ' . implode(', ', $output_array), true, $poller_db_cnn_id);
					}

					$output_array = array();
					$output_count = 0;
				}

				db_execute_prepared('UPDATE host
					SET polling_time = ?
					WHERE id = ?
					AND deleted = ""',
					array(($host_end - $host_start), $last_host));

				$errors = cacti_sizeof($error_ds);

				cacti_log(sprintf('Device[%d] Time[%3.2f] Items[%d] Errors[%d]', $last_host, $host_end - $host_start, $itemcnt, $errors), $print_data_to_stdout, 'POLLER', $hmedium);

				if ($errors > 0) {
					if (read_config_option('spine_log_level') == 1) {
						cacti_log('WARNING: Invalid Response(s), Errors[' . $errors . '] Device[' . $last_host . '] Thread[1] DS[' . implode(', ', $error_ds) . ']', false, 'POLLER');
					}

					$tot_errors += $errors;
				}
			}

			$error_ds    = array();
			$itemcnt     = 0;
			$host_start  = microtime(true);

			$host_count++;
		}

		// ping host, find out if there are re-index checks required
		if ($new_host && !empty($host_id)) {
			$host_down = ping_and_reindex_check($item, $mibs);
		}

		$new_host  = false;
		$last_host = $host_id;

		if (!$host_down) {
			if ($item['action'] == POLLER_ACTION_SNMP) {
				// defer SNMP gets so they can be collected per host in max_oids-sized batches
				if (($item['snmp_version'] == 0) || (($item['snmp_community'] == '') && ($item['snmp_version'] != 3))) {
					cacti_log("Device[$host_id] DS[$ds] ERROR: Invalid SNMP Data Source.  Please either delete it from the database, or correct it.", $print_data_to_stdout, 'POLLER');
					$itemcnt++;
					cmd_store_output($output_array, $output_count, $width_dses, $item, 'U');
				} else {
					$snmp_batch[] = $item;
				}
			} else {
				$output = collect_device_data($item, $error_ds);
				$itemcnt++;
				cmd_store_output($output_array, $output_count, $width_dses, $item, $output);
			}
		}

		// check for an over running poller
		$now = microtime(true);
		if ($now - $start > $poller_interval) {
			cacti_log('WARNING: cmd.php poller has run over its polling interval and therefore is ending');
			break;
		}
	}

	// flush the final host's deferred SNMP batch
	if (cacti_sizeof($snmp_batch)) {
		cmd_snmp_collect_batch($snmp_batch, $output_array, $output_count, $width_dses, $error_ds, $itemcnt);
		$snmp_batch = array();
	}

	// Record the last hosts polling time
	$host_end = microtime(true);

	// Flush the items to the output table
	if ($output_count > 0) {
		cacti_log("Device[$host_id] Writing $output_count items to Poller Output Table", $print_data_to_stdout, 'POLLER', debug_level($host_id, POLLER_VERBOSITY_MEDIUM));

		db_execute('INSERT IGNORE INTO poller_output
			(local_data_id, rrd_name, time, output)
			VALUES ' . implode(', ', $output_array), true, $poller_db_cnn_id);

		if (read_config_option('boost_rrd_update_enable') == 'on') {
			db_execute('INSERT IGNORE INTO poller_output_boost
				(local_data_id, rrd_name, time, output)
				VALUES ' . implode(', ', $output_array), true, $poller_db_cnn_id);
		}
	}

	db_execute_prepared('UPDATE host
		SET polling_time = ?
		WHERE id = ?
		AND deleted = ""',
		array(($host_end - $host_start), $host_id));

	$errors = cacti_sizeof($error_ds);

	cacti_log(sprintf('Device[%d] Time[%3.2f] Items[%d] Errors[%d]', $last_host, $host_end - $host_start, $itemcnt, $errors), $print_data_to_stdout, 'POLLER', $hmedium);

	if ($errors > 0) {
		if (read_config_option('spine_log_level') == 1) {
			cacti_log('WARNING: Invalid Response(s), Errors[' . $errors . '] Device[' . $host_id . '] Thread[1] DS[' . implode(', ', $error_ds) . ']', false, 'POLLER');
		}

		$tot_errors += $errors;
	}

	if (cacti_sizeof($width_dses)) {
		cacti_log('WARNING: Long Responses Errors[' . cacti_sizeof($width_dses) . '] DS[' . implode(', ', $width_dses) . ']', false, 'POLLER');
	}

	if ($using_proc_function && $script_server_calls > 0 && is_resource($cactiphp)) {
		// close php server process
		@fwrite($pipes[0], "quit\r\n");
		fclose($pipes[0]);
		fclose($pipes[1]);
		fclose($pipes[2]);

		$return_value = proc_close($cactiphp);
	}

	// take time and log performance data
	$end = microtime(true);

	cacti_log(sprintf(
		'Time: %01.4f s, ' .
		'Poller: %s, '     .
		'Threads: N/A, '   .
		'Devices: %d, '    .
		'Items: %d, '      .
		'Errors: %d',
		round($end-$start,4),
		$poller_id,
		$host_count,
		cacti_sizeof($poller_items),
		$tot_errors), $print_data_to_stdout, 'POLLER', $medium);
} else {
	cacti_log('NOTE: There are no items in your poller for this polling cycle!', true, 'POLLER', $medium);
}

// Try to check device status only for devices without poller items
if ($allhost) {
	$sql_where = 'AND h.poller_id = ?';
	$params    = array($poller_id);
} else {
	$sql_where = 'AND h.poller_id = ? AND h.id >= ? AND h.id <= ? ';
	$params    = array($poller_id, $first, $last);
}

$hosts = db_fetch_assoc_prepared("SELECT h.id, h.hostname, h.ping_port, h.ping_method, h.ping_retries, h.ping_timeout, h.availability_method
	FROM host AS h
	LEFT JOIN poller_item AS pi
	ON h.id=pi.host_id
	WHERE pi.host_id IS NULL
	AND (h.disabled = '' OR h.disabled IS NULL)
	AND h.availability_method != ?
	$sql_where",
	array_merge(array(AVAIL_STREAM), $params));

if (cacti_sizeof($hosts)) {
	cacti_log('NOTE: Found ' . cacti_sizeof($hosts) . ' Device(s) for up/down validation only', true, 'POLLER', $medium);

	foreach ($hosts as $host) {
		$ping = new Net_Ping;
		$ping->host = $host;
		$ping->port = $host['ping_port'];

		// perform the appropriate ping check of the host
		if ($ping->ping($host['availability_method'], $host['ping_method'], $host['ping_timeout'], $host['ping_retries'])) {
			$status = update_host_status(HOST_UP, $host['id'], $ping, $host['availability_method'], $print_data_to_stdout);
			cacti_log("Device[" . $host['id'] ."] STATUS: Device '" . $host['hostname'] . "' is " . ($status === HOST_DOWN ? 'Down, as no Stream data arrives.' : 'UP.'), $print_data_to_stdout, 'POLLER', debug_level($host['id'], POLLER_VERBOSITY_MEDIUM));
		} else {
			$status = update_host_status(HOST_DOWN, $host['id'], $ping, $host['availability_method'], $print_data_to_stdout);
			cacti_log("Device[" . $host['id'] . "] STATUS: Device '" . $host['hostname'] . "' is " . ($status === HOST_UP ? 'UP, as its Stream data arrives.' : 'Down.'), $print_data_to_stdout, 'POLLER', debug_level($host['id'], POLLER_VERBOSITY_MEDIUM));
		}
	}
}

// record the process as having completed
record_cmdphp_done();

// close the database connection
db_close();

exit(0);

/**
 * Function to assist in logging. Used as part of Cacti's cmd functionality.
 *
 * @param int $host_id The host ID.
 * @param int $level The level.
 *
 * @return int The resulting integer value.
 */
function debug_level($host_id, $level) {
	global $debug;

	static $debug_enabled = array();

	if (!isset($debug_enabled[$host_id])) {
		if ($debug) {
			$debug_enabled[$host_id] = true;
		} else {
			$debug_enabled[$host_id] = is_device_debug_enabled($host_id);
		}
	}

	$level = $debug_enabled[$host_id] ? POLLER_VERBOSITY_NONE : $level;

	return $level;
}

/**
 * Let the poller server know about cmd.php being finished. Used as part of Cacti's cmd
 * functionality.
 *
 * @param int $pid The PID.
 *
 * @return void No value is returned.
 */
function record_cmdphp_done($pid = '') {
	global $poller_id, $poller_db_cnn_id;

	if ($pid == '') $pid = getmypid();

	db_execute_prepared('UPDATE poller_time
		SET end_time=NOW()
		WHERE poller_id = ?
		AND pid = ?',
		array($poller_id, $pid), true, $poller_db_cnn_id);
}

/**
 * Let cacti processes know that a poller has started. Used as part of Cacti's cmd functionality.
 *
 * @return void No value is returned.
 */
function record_cmdphp_started() {
	global $poller_id, $poller_db_cnn_id;

	db_execute_prepared("INSERT INTO poller_time
		(poller_id, pid, start_time, end_time)
		VALUES (?, ?, NOW(), '0000-00-00 00:00:00')",
		array($poller_id, getmypid()), true, $poller_db_cnn_id);
}

/**
 * Handles the open SNMP session. Used as part of Cacti's cmd functionality.
 *
 * @param int $host_id The host ID.
 * @param mixed &$item The item.
 *
 * @return mixed The result of the operation, or false on failure.
 */
/**
 * Build the per-item SNMP session identity key. Poller items on one host can
 * override the endpoint and security tuple, so sessions (and the batch) must be
 * keyed by the full identity, not just host/version/port. Used as part of
 * Cacti's cmd functionality.
 *
 * @param int   $host_id The host ID.
 * @param array $item    The poller item (or host row) carrying the SNMP fields.
 *
 * @return string The session identity key.
 */
function cmd_snmp_session_key($host_id, $item) {
	/* serialize() gives an unambiguous, binary-safe encoding of every field
	 * cacti_snmp_session() is opened with, so two distinct sessions can never
	 * collide: a delimiter-joined subset could, because credential values may
	 * themselves contain the delimiter, and hostname/snmp_timeout are both
	 * overridable per data source. */
	return $host_id . '_' . sha1(serialize(array(
		'hostname'             => $item['hostname']             ?? '',
		'snmp_version'         => $item['snmp_version']         ?? '',
		'snmp_port'            => $item['snmp_port']            ?? '',
		'snmp_community'       => $item['snmp_community']       ?? '',
		'snmp_username'        => $item['snmp_username']        ?? '',
		'snmp_password'        => $item['snmp_password']        ?? '',
		'snmp_auth_protocol'   => $item['snmp_auth_protocol']   ?? '',
		'snmp_priv_passphrase' => $item['snmp_priv_passphrase'] ?? '',
		'snmp_priv_protocol'   => $item['snmp_priv_protocol']   ?? '',
		'snmp_context'         => $item['snmp_context']         ?? '',
		'snmp_engine_id'       => $item['snmp_engine_id']       ?? '',
		'snmp_timeout'         => $item['snmp_timeout']         ?? ''
	)));
}

function open_snmp_session($host_id, &$item) {
	global $sessions, $downhosts;

	if (!isset($item['max_oids'])) {
		$item['max_oids'] = read_config_option('max_get_size');
	}

	$key = cmd_snmp_session_key($host_id, $item);

	/* a host already marked down this run has no cached session, so return the
	   down sentinel instead of falling through to an unset $sessions[$key] (null) */
	if (isset($downhosts[$key])) {
		return false;
	}

	if (!isset($sessions[$key])) {
		$sessions[$key] = cacti_snmp_session($item['hostname'], $item['snmp_community'], $item['snmp_version'],
			$item['snmp_username'], $item['snmp_password'], $item['snmp_auth_protocol'], $item['snmp_priv_passphrase'],
			$item['snmp_priv_protocol'], $item['snmp_context'], $item['snmp_engine_id'], $item['snmp_port'],
			$item['snmp_timeout'], read_config_option('snmp_retries'), $item['max_oids']);

		if ($sessions[$key] === false) {
			unset($sessions[$key]);
			$downhosts[$key] = true;

			return false;
		}
	}

	return $sessions[$key];
}

/**
 * Handles the SNMP mark host down. Used as part of Cacti's cmd functionality.
 *
 * @param int $host_id The host ID.
 * @param mixed &$item The item.
 *
 * @return void No value is returned.
 */
function snmp_mark_host_down($host_id, &$item) {
	global $sessions, $downhosts;

	$key = cmd_snmp_session_key($host_id, $item);

	unset($sessions[$key]);
	$downhosts[$key] = true;
}

/**
 * Append a collected value to the poller output buffer, applying the spike-kill
 * guard and flushing to poller_output once the buffer fills. Shared by the
 * script and batched-SNMP collection paths. Used as part of Cacti's cmd functionality.
 *
 * @param array  &$output_array The pending poller_output rows.
 * @param int    &$output_count The pending row count.
 * @param array  &$width_dses   Data sources whose output exceeded the debug width.
 * @param array  $item          The poller item.
 * @param string $output        The collected value.
 *
 * @return void No value is returned.
 */
function cmd_store_output(&$output_array, &$output_count, &$width_dses, $item, $output) {
	global $set_spike_kill, $maxwidth, $poller_db_cnn_id, $print_data_to_stdout;

	$host_id = $item['host_id'];

	if (read_config_option('poller_debug') == 'on' && strlen($output) > $maxwidth) {
		$width_dses[] = $item['local_data_id'];
	}

	if ($set_spike_kill && !substr_count($output, ':')) {
		// insert a U in place of the actual value if the snmp agent restarts
		$output_array[] = sprintf('(%d, %s, CURRENT_TIMESTAMP(), "U")', $item['local_data_id'], db_qstr($item['rrd_name'], $poller_db_cnn_id));
	} else {
		// otherwise, just insert the value received from the poller
		$output_array[] = sprintf('(%d, %s, CURRENT_TIMESTAMP(), %s)', $item['local_data_id'], db_qstr($item['rrd_name'], $poller_db_cnn_id), db_qstr($output, $poller_db_cnn_id));
	}

	if ($output_count > 2000) {
		cacti_log("Device[$host_id] Writing $output_count items to Poller Output Table", $print_data_to_stdout, 'POLLER', debug_level($host_id, POLLER_VERBOSITY_MEDIUM));

		db_execute('INSERT IGNORE INTO poller_output
			(local_data_id, rrd_name, time, output)
			VALUES ' . implode(', ', $output_array), true, $poller_db_cnn_id);

		if (read_config_option('boost_rrd_update_enable') == 'on') {
			db_execute('INSERT IGNORE INTO poller_output_boost
				(local_data_id, rrd_name, time, output)
				VALUES ' . implode(', ', $output_array), true, $poller_db_cnn_id);
		}

		$output_array = array();
		$output_count = 0;
	} else {
		$output_count++;
	}
}

/**
 * Collect a host's deferred SNMP data sources in a single max_oids-sized batched
 * request over the persistent session, then map each value back to its data
 * source. Replaces one SNMP round trip per OID with one per max_get_size OIDs.
 * Used as part of Cacti's cmd functionality.
 *
 * @param array &$snmp_batch   The deferred SNMP items for one host (keyed by local_data_id).
 * @param array &$output_array The pending poller_output rows.
 * @param int   &$output_count The pending row count.
 * @param array &$width_dses   Data sources whose output exceeded the debug width.
 * @param array &$error_ds     Data sources that returned an invalid response.
 * @param int   &$itemcnt      The per-host collected item counter.
 *
 * @return void No value is returned.
 */
function cmd_snmp_collect_batch(&$snmp_batch, &$output_array, &$output_count, &$width_dses, &$error_ds, &$itemcnt) {
	if (!cacti_sizeof($snmp_batch)) {
		return;
	}

	/* Items on one host can override the SNMP endpoint/credentials per data
	 * source, so partition the batch by the full session identity and collect
	 * each partition through its own session. */
	$groups = array();
	foreach ($snmp_batch as $item) {
		$groups[cmd_snmp_session_key($item['host_id'], $item)][] = $item;
	}

	foreach ($groups as $group) {
		cmd_snmp_collect_group($group, $output_array, $output_count, $width_dses, $error_ds, $itemcnt);
	}
}

/**
 * Collect one SNMP session-identity partition of a host's deferred items in a
 * single max_oids-sized batched request. Used as part of Cacti's cmd functionality.
 *
 * @param array $group         The deferred SNMP items sharing one session identity.
 * @param array &$output_array The pending poller_output rows.
 * @param int   &$output_count The pending row count.
 * @param array &$width_dses   Data sources whose output exceeded the debug width.
 * @param array &$error_ds     Data sources that returned an invalid response.
 * @param int   &$itemcnt      The per-host collected item counter.
 *
 * @return void No value is returned.
 */
function cmd_snmp_collect_group($group, &$output_array, &$output_count, &$width_dses, &$error_ds, &$itemcnt) {
	global $print_data_to_stdout;

	$thread_start = microtime(true);
	$first        = reset($group);
	$host_id      = $first['host_id'];
	$session      = open_snmp_session($host_id, $first);

	if ($session === false) {
		snmp_mark_host_down($host_id, $first);

		foreach ($group as $item) {
			$ds = $item['local_data_id'];
			$error_ds[$ds] = $ds;
			$itemcnt++;

			if (read_config_option('spine_log_level') == 2) {
				cacti_log("WARNING: Invalid Response, Device[$host_id] DS[$ds] OID:" . $item['arg1'] . ', output: U', $print_data_to_stdout, 'POLLER');
			}

			cmd_store_output($output_array, $output_count, $width_dses, $item, 'U');
		}

		return;
	}

	/* collect the partition's distinct OIDs in one call; the session chunks them
	 * into max_oids-sized PDUs and returns the values keyed by numeric OID */
	$oids = array();
	foreach ($group as $item) {
		$oid = trim($item['arg1']);
		$oids[$oid] = $oid;
	}

	$requested = array_values($oids);
	$results   = cacti_snmp_session_get($session, $requested, true);

	$byoid = array();
	if (is_array($results)) {
		/* map by the (numeric) OID key the session returned */
		foreach ($results as $roid => $value) {
			$byoid[ltrim((string) $roid, '.')] = $value;
		}

		/* The session is configured for numeric OID keys, so a symbolic request
		 * (e.g. IF-MIB::ifInOctets.1) comes back under its numeric OID and would
		 * never match the item's arg1. Associate the results positionally with
		 * the exact requested OID strings as well - the way cacti_snmp_get_multi()
		 * does - so both symbolic and numeric requests resolve. */
		$values = array_values($results);

		foreach ($requested as $i => $roid) {
			if (array_key_exists($i, $values)) {
				$rkey = ltrim(trim((string) $roid), '.');

				if (!isset($byoid[$rkey])) {
					$byoid[$rkey] = $values[$i];
				}
			}
		}
	}

	/* SNMPv1 GET PDUs fail the whole request with noSuchName when any single
	 * OID is unavailable, so one stale data source would otherwise turn every
	 * value in the batch into U. Retry just the unresolved OIDs one at a time
	 * so a bad neighbour does not suppress otherwise-valid rows. */
	if ($first['snmp_version'] == 1) {
		foreach ($oids as $oid) {
			$rkey = ltrim(trim((string) $oid), '.');

			if (!isset($byoid[$rkey]) || $byoid[$rkey] === false) {
				$single = cacti_snmp_session_get($session, $oid, true);

				if ($single !== false) {
					$byoid[$rkey] = is_array($single) ? reset($single) : $single;
				}
			}
		}
	}

	$total_time = (microtime(true) - $thread_start) * 1000;

	foreach ($group as $item) {
		$ds     = $item['local_data_id'];
		$key    = ltrim(trim($item['arg1']), '.');
		$output = (isset($byoid[$key]) && $byoid[$key] !== false) ? $byoid[$key] : 'U';
		$itemcnt++;

		if ($output === 'U') {
			$error_ds[$ds] = $ds;

			if (read_config_option('spine_log_level') == 2) {
				cacti_log("WARNING: Invalid Response, Device[$host_id] DS[$ds] OID:" . $item['arg1'] . ', output: U', $print_data_to_stdout, 'POLLER');
			}
		} elseif (!is_numeric($output) && prepare_validate_result($output) == false) {
			$error_ds[$ds] = $ds;

			if (read_config_option('spine_log_level') == 2) {
				cacti_log("WARNING: Invalid Response, Device[$host_id] DS[$ds] OID:" . $item['arg1'] . ", output: $output", $print_data_to_stdout, 'POLLER');
			}

			$output = 'U';
		}

		cacti_log("Device[$host_id] DS[$ds] TT[" . round($total_time, 2) . '] SNMP: v' . $item['snmp_version'] . ': ' . $item['hostname'] . ', dsname: ' . $item['rrd_name'] . ', oid: ' . $item['arg1'] . ", output: $output", $print_data_to_stdout, 'POLLER', debug_level($host_id, POLLER_VERBOSITY_MEDIUM));

		cmd_store_output($output_array, $output_count, $width_dses, $item, $output);
	}
}

/**
 * Updates the system mibs. Used as part of Cacti's cmd functionality.
 *
 * @param int $host_id The host ID.
 *
 * @return void No value is returned.
 */
function update_system_mibs($host_id) {
	$system_mibs = array(
		'snmp_sysDescr'             => '.1.3.6.1.2.1.1.1.0',
		'snmp_sysObjectID'          => '.1.3.6.1.2.1.1.2.0',
		'snmp_sysUpTimeInstanceAlt' => '.1.3.6.1.6.3.10.2.1.3.0',
		'snmp_sysUpTimeInstance'    => '.1.3.6.1.2.1.1.3.0',
		'snmp_sysContact'           => '.1.3.6.1.2.1.1.4.0',
		'snmp_sysName'              => '.1.3.6.1.2.1.1.5.0',
		'snmp_sysLocation'          => '.1.3.6.1.2.1.1.6.0'
	);

	$h = db_fetch_row_prepared('SELECT * FROM host WHERE id = ?', array($host_id));

	if (cacti_sizeof($h)) {
		$session = open_snmp_session($host_id, $h);
		$engine_time   = false;
		$system_uptime = false;

		if ($session !== false) {
			foreach($system_mibs as $name => $oid) {
				$value = cacti_snmp_session_get($session, $oid);

				if ($name == 'snmp_sysUpTimeInstanceAlt') {
					$engine_time = $value;
				} elseif ($name == 'snmp_sysUpTimeInstance') {
					$system_uptime = $value;
				} elseif ($name != 'snmp_sysUpTimeInstanceAlt' && !empty($value)) {
					db_execute_prepared("UPDATE host SET $name = ?
						WHERE deleted = ''
						AND id = ?",
						array($value, $host_id));
				}
			}

			// spine always prefers a numeric, non-wall-clock engine time when
			// updating host.snmp_sysUpTimeInstance; match that here so this PHP
			// poller path and spine agree on the stored value
			$uptime = cacti_snmp_select_uptime($system_uptime, $engine_time, null, true);

			if ($uptime !== false) {
				db_execute_prepared("UPDATE host SET snmp_sysUpTimeInstance = ?
					WHERE deleted = ''
					AND id = ?",
					array($uptime, $host_id));
			}
		} else {
			cacti_log("WARNING: Unable to open session for System Mib collection for Device[$host_id]", false, 'POLLER');
		}
	}
}

/**
 * Handles the collect device data. Used as part of Cacti's cmd functionality.
 *
 * @param mixed &$item The item.
 * @param mixed &$error_ds The error DS.
 *
 * @return string The resulting string.
 */
function collect_device_data(&$item, &$error_ds) {
	global $print_data_to_stdout, $using_proc_function, $sessions, $pipes, $cactiphp;

	$thread_start = microtime(true);
	$ds           = $item['local_data_id'];
	$host_id      = $item['host_id'];
	$output       = 'U';

	switch ($item['action']) {
		case POLLER_ACTION_SNMP:
			if (($item['snmp_version'] == 0) || (($item['snmp_community'] == '') && ($item['snmp_version'] != 3))) {
				cacti_log("Device[$host_id] DS[$ds] ERROR: Invalid SNMP Data Source.  Please either delete it from the database, or correct it.", $print_data_to_stdout, 'POLLER');
				$output = 'U';
			} else {
				$session = open_snmp_session($host_id, $item);

				if ($session !== false) {
					$output = cacti_snmp_session_get($session, $item['arg1'], true);

					if (!is_numeric($output)) {
						if (prepare_validate_result($output) == false) {
							$error_ds[$ds] = $ds;

							if (read_config_option('spine_log_level') == 2) {
								cacti_log("WARNING: Invalid Response, Device[$host_id] DS[$ds] OID:". $item['arg1'] . ", output: $output", $print_data_to_stdout, 'POLLER');
							}

							$output = 'U';
						}
					}
				} else {
					snmp_mark_host_down($host_id, $item);

					$output = 'U';

					$error_ds[$ds] = $ds;

					if (read_config_option('spine_log_level') == 2) {
						cacti_log("WARNING: Invalid Response, Device[$host_id] DS[$ds] OID:" . $item['arg1']. ", output: U", $print_data_to_stdout, 'POLLER');
					}
				}

			}

			$total_time = (microtime(true) - $thread_start) * 1000;

			cacti_log("Device[$host_id] DS[$ds] TT[" . round($total_time, 2) . "] SNMP: v" . $item['snmp_version'] . ': ' . $item['hostname'] . ', dsname: ' . $item['rrd_name'] . ', oid: ' . $item['arg1'] . ", output: $output", $print_data_to_stdout, 'POLLER', debug_level($host_id, POLLER_VERBOSITY_MEDIUM));

			break;
		case POLLER_ACTION_SCRIPT:
			$output   = trim(exec_poll($item['arg1']));
			$log_arg1 = poller_redact_snmp_secrets($item['arg1'], $item);

			if ($output == 'U') {
				$error_ds[$ds] = $ds;

				if (read_config_option('spine_log_level') == 2) {
					cacti_log("WARNING: Invalid Response, Device[$host_id] DS[$ds] SCRIPT: " . $log_arg1 . ", output: U", $print_data_to_stdout, 'POLLER');
				}
			} elseif (!is_numeric($output)) {
				if (prepare_validate_result($output) == false) {
					$error_ds[$ds] = $ds;

					if (read_config_option('spine_log_level') == 2) {
						cacti_log("WARNING: Invalid Response, Device[$host_id] DS[$ds] SCRIPT: " . $log_arg1 . ", output: $output", $print_data_to_stdout, 'POLLER');
					}

					$output = 'U';
				}
			}

			$total_time = (microtime(true) - $thread_start) * 1000;

			cacti_log("Device[$host_id] DS[$ds] TT[" . round($total_time, 2) . "] SCRIPT: " . $log_arg1 . ", output: $output", $print_data_to_stdout, 'POLLER', debug_level($host_id, POLLER_VERBOSITY_MEDIUM));

			break;
		case POLLER_ACTION_SCRIPT_PHP:
			$output   = trim(str_replace("\n", '', exec_poll_php($item['arg1'], $using_proc_function, $pipes, $cactiphp)));
			$log_arg1 = poller_redact_snmp_secrets($item['arg1'], $item);

			if ($output == 'U') {
				$error_ds[$ds] = $ds;

				if (read_config_option('spine_log_level') == 2) {
					cacti_log("WARNING: Invalid Response, Device[$host_id] DS[$ds] SERVER: " . $log_arg1 . ", output: U", $print_data_to_stdout, 'POLLER');
				}
			} elseif (!is_numeric($output)) {
				if (prepare_validate_result($output) == false) {
					$error_ds[$ds] = $ds;

					if (read_config_option('spine_log_level') == 2) {
						cacti_log("WARNING: Invalid Response, Device[$host_id] DS[$ds] SERVER: " . $log_arg1 . ", output: $output", $print_data_to_stdout, 'POLLER');
					}

					$output = 'U';
				}
			}

			$total_time = (microtime(true) - $thread_start) * 1000;

			cacti_log("Device[$host_id] DS[$ds] TT[" . round($total_time, 2) . "] SERVER: " . $log_arg1 . ", output: $output", $print_data_to_stdout, 'POLLER', debug_level($host_id, POLLER_VERBOSITY_MEDIUM));

			break;
		default:
			$error_ds[$ds] = $ds;

			cacti_log("Device[$host_id] DS[$ds] ERROR: Invalid polling option: " . $item['action'], $print_data_to_stdout, 'POLLER');
	}

	return $output;
}

/**
 * Records the uptime read by an Uptime Goes Backwards check on the Device, and on
 * the main server when running on an online Remote Data Collector.
 *
 * @param int $host_id The host ID.
 * @param int $uptime  The uptime in hundredths of a second.
 *
 * @return void No value is returned.
 */
function cmd_update_device_uptime($host_id, $uptime) {
	global $config, $remote_db_cnn_id;

	$sql = "UPDATE host SET snmp_sysUpTimeInstance = ?
		WHERE deleted = ''
		AND id = ?";

	db_execute_prepared($sql, array($uptime, $host_id));

	if ($config['poller_id'] > 1 && $config['connection'] == 'online' && is_object($remote_db_cnn_id)) {
		db_execute_prepared($sql, array($uptime, $host_id), true, $remote_db_cnn_id);
	}
}

/**
 * Handles the ping and reindex check. Used as part of Cacti's cmd functionality.
 *
 * @param mixed &$item The item.
 * @param bool $mibs The mibs.
 *
 * @return bool True on success, false otherwise.
 */
function ping_and_reindex_check(&$item, $mibs) {
	global $poller_id, $print_data_to_stdout, $sessions, $set_spike_kill, $poller_db_cnn_id, $pipes, $cactiphp, $using_proc_function;

	$ping    = new Net_Ping;
	$host_id = $item['host_id'];

	$host = db_fetch_row_prepared('SELECT hostname, ping_port, ping_method, ping_retries, ping_timeout, availability_method
		FROM host
		WHERE id = ?',
		array($host_id));

	/* a Stream Device's status comes from its receivers; like spine, leave it and its items alone */
	if (isset($host['availability_method']) && $host['availability_method'] == AVAIL_STREAM) {
		return true;
	}

	$ping->host = $item;
	$ping->port = $host['ping_port'];

	// perform the appropriate ping check of the host; Stream Availability may change the recorded status, not the collection below
	if ($ping->ping($host['availability_method'], $host['ping_method'], $host['ping_timeout'], $host['ping_retries'])) {
		$host_down = false;

		$status = update_host_status(HOST_UP, $host_id, $ping, $host['availability_method'], $print_data_to_stdout);

		cacti_log("Device[$host_id] STATUS: Device '" . $item['hostname'] . "' is " . ($status === HOST_DOWN ? 'Down, as no Stream data arrives.' : 'UP.'), $print_data_to_stdout, 'POLLER', debug_level($host_id, POLLER_VERBOSITY_DEBUG));

		if ($mibs && $host['availability_method'] != 0 && $host['availability_method'] != 3) {
			update_system_mibs($host_id);
		}
	} else {
		$host_down = true;
		$status    = update_host_status(HOST_DOWN, $host_id, $ping, $host['availability_method'], $print_data_to_stdout);

		cacti_log("Device[$host_id] STATUS: Device '" . $item['hostname'] . "' is " . ($status === HOST_UP ? 'UP, as its Stream data arrives.' : 'Down.'), $print_data_to_stdout, 'POLLER', debug_level($host_id, POLLER_VERBOSITY_DEBUG));
	}

	if (!$host_down) {
		// do the reindex check for this host
		$reindex = db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' pr.data_query_id, pr.action,
			pr.op, pr.assert_value, pr.arg1
			FROM poller_reindex AS pr
			WHERE pr.host_id=?',
			array($item['host_id']));

		if (cacti_sizeof($reindex)) {
			cacti_log("Device[$host_id] RECACHE: Processing " . cacti_sizeof($reindex) . " items in the auto reindex cache for '" . $item['hostname'] . "'.", $print_data_to_stdout, 'POLLER', debug_level($host_id, POLLER_VERBOSITY_DEBUG));

			$device_uptime = false;
			$host_uptime   = false;

			foreach ($reindex as $index_item) {
				$assert_fail = false;
				/* Reset between iterations: a reindex action that
				 * is not handled by the switch below (the default
				 * branch only logs) must not inherit the previous
				 * iteration's $output and feed the wrong value into
				 * the assert comparison further down. The empty-string
				 * sentinel keeps trim($output) safe under PHP 8. */
				$output = '';

				$log_arg1 = poller_redact_snmp_secrets($index_item['arg1'], $item);

				switch ($index_item['action']) {
					case POLLER_ACTION_SNMP:
						$session = open_snmp_session($host_id, $item);

						if ($session !== false) {
							if (trim($index_item['arg1']) == '.1.3.6.1.2.1.1.3.0') {
								$engine_time   = cacti_snmp_session_get($session, '.1.3.6.1.6.3.10.2.1.3.0');
								$system_uptime = cacti_snmp_session_get($session, $index_item['arg1']);

								// spine always prefers a numeric, non-wall-clock engine time when
								// re-checking this assert, with no magnitude comparison of its own;
								// match that here so the stored baseline and this live re-check
								// can't permanently disagree
								$output = cacti_snmp_select_uptime($system_uptime, $engine_time, null, true);

								if (is_numeric($output) && $output >= 0) {
									$device_uptime = (int) $output;
								}

								if ($output === false) {
									$output = 'U';
								}
							} else {
								$output = cacti_snmp_session_get($session, $index_item['arg1']);

								if ($output === false) {
									$output = 'U';
								}

								// hrSystemUptime, the system rather than the agent uptime
								if (trim($index_item['arg1']) == '.1.3.6.1.2.1.25.1.1.0' && is_numeric($output) && $output >= 0) {
									$host_uptime = (int) $output;
								}
							}
						} else {
							$output = 'U';
						}

						cacti_log("Device[$host_id] DQ[" . $index_item['data_query_id'] . '] RECACHE OID: ' . $log_arg1 . ', (assert:' . $index_item['assert_value'] . ' ' . $index_item['op'] . ' output:' . $output . ')', $print_data_to_stdout, 'POLLER', debug_level($host_id, POLLER_VERBOSITY_MEDIUM));

						break;
					case POLLER_ACTION_SCRIPT:
						$output = trim(exec_poll($index_item['arg1']));

						if (!is_numeric($output)) {
							if (prepare_validate_result($output) == false) {
								if (strlen($output) > 20) {
									$strout = 20;
								} else {
									$strout = strlen($output);
								}

								cacti_log("Device[$host_id] DQ[" . $index_item['data_query_id'] . '] RECACHE Warning: Result from Script not valid. Partial Result: ' . substr($output, 0, $strout), $print_data_to_stdout, 'POLLER');
							}
						}

						cacti_log("Device[$host_id] DQ[" . $index_item['data_query_id'] . '] RECACHE SCRIPT: ' . $log_arg1 . ", output: $output", $print_data_to_stdout, 'POLLER', debug_level($host_id, POLLER_VERBOSITY_MEDIUM));

						break;
					case POLLER_ACTION_SCRIPT_PHP:
						/* without a script server, as when no data item of this run needs one, the
						 * check has no value: run on its own the script takes other arguments */
						if ($using_proc_function) {
							$output = trim(str_replace("\n", '', exec_poll_php($index_item['arg1'], $using_proc_function, $pipes, $cactiphp)));
						} else {
							$output = 'U';
						}

						if (!is_numeric($output)) {
							if (prepare_validate_result($output) == false) {
								if (strlen($output) > 20) {
									$strout = 20;
								} else {
									$strout = strlen($output);
								}

								cacti_log("Device[$host_id] DQ[" . $index_item['data_query_id'] . '] RECACHE WARNING: Result from Script Server not valid. Partial Result: ' . substr($output, 0, $strout), $print_data_to_stdout, 'POLLER');
							}
						}

						cacti_log("Device[$host_id] DQ[" . $index_item['data_query_id'] . '] RECACHE SERVER: ' . $log_arg1 . ", output: $output", $print_data_to_stdout, 'POLLER', debug_level($host_id, POLLER_VERBOSITY_MEDIUM));

						break;
					case POLLER_ACTION_SNMP_COUNT:
						$session = open_snmp_session($host_id, $item);

						if ($session !== false) {
							$output = cacti_sizeof(cacti_snmp_session_walk($session, $index_item['arg1']));
						} else {
							$output = 'U';
						}

						cacti_log("Device[$host_id] DQ[" . $index_item['data_query_id'] . '] RECACHE OID COUNT: ' . $log_arg1 . ', output: ' . $output, $print_data_to_stdout, 'POLLER', debug_level($host_id, POLLER_VERBOSITY_MEDIUM));

						break;
					case POLLER_ACTION_SCRIPT_COUNT:
						// count items found
						$script_index_array = exec_into_array($index_item['arg1']);
						$output = cacti_sizeof($script_index_array);

						cacti_log("Device[$host_id] DQ[" . $index_item['data_query_id'] . '] RECACHE CMD COUNT: ' . $log_arg1 . ", output: $output", $print_data_to_stdout, 'POLLER', debug_level($host_id, POLLER_VERBOSITY_MEDIUM));

						break;
					case POLLER_ACTION_SCRIPT_PHP_COUNT:
						$output = exec_into_array($index_item['arg1']);
						$output = cacti_sizeof($output);

						cacti_log("Device[$host_id] DQ[" . $index_item['data_query_id'] . '] RECACHE SERVER COUNT: ' . $log_arg1 . ", output: $output", $print_data_to_stdout, 'POLLER', debug_level($host_id, POLLER_VERBOSITY_MEDIUM));

						break;
					default:
						cacti_log("Device[$host_id] DQ[" . $index_item['data_query_id'] . '] RECACHE ERROR: Invalid reindex option: ' . $index_item['action'], $print_data_to_stdout, 'POLLER');
				}

				/* a read that failed has no value to compare: queue no re-index and
				 * keep the expected value. Spine skips U the same way; an empty answer
				 * only means a failure from the script server. */
				if (trim($output) === 'U' || (trim($output) === '' && $index_item['action'] == POLLER_ACTION_SCRIPT_PHP)) {
					cacti_log("Device[$host_id] DQ[" . $index_item['data_query_id'] . '] RECACHE SKIPPED: No value to assert for ' . $log_arg1, $print_data_to_stdout, 'POLLER', debug_level($host_id, POLLER_VERBOSITY_DEBUG));

					continue;
				}

				/* assert the result with the expected value in the
				 * db; recache if the assert fails
				 */
				/* TODO: remove magic ":" from poller_command["command"]; this may interfere with scripts */
				if (($index_item['op'] == '=') && ($index_item['assert_value'] != trim($output))) {
					cacti_log("Device[$host_id] HT[1] DQ[" . $index_item['data_query_id'] . "] RECACHE ASSERT FAILED '" . $index_item['assert_value'] . '=' . trim($output), $print_data_to_stdout, 'POLLER');

					db_execute_prepared('REPLACE INTO poller_command
						(poller_id, time, action, command)
						VALUES (?, NOW(), ?, ?)',
						array($poller_id, POLLER_COMMAND_REINDEX, $item['host_id'] . ':' . $index_item['data_query_id']), true, $poller_db_cnn_id);

					$assert_fail = true;
				} elseif (($index_item['op'] == '>') && ($index_item['assert_value'] < trim($output))) {
					cacti_log("Device[$host_id] HT[1] DQ[" . $index_item['data_query_id'] . "] RECACHE ASSERT FAILED '" . $index_item['assert_value'] . '>' . trim($output), $print_data_to_stdout, 'POLLER');

					db_execute_prepared('REPLACE INTO poller_command
						(poller_id, time, action, command)
						VALUES (?, NOW(), ?, ?)',
						array($poller_id, POLLER_COMMAND_REINDEX, $item['host_id'] . ':' . $index_item['data_query_id']), true, $poller_db_cnn_id);

					$assert_fail = true;
				} elseif (($index_item['op'] == '<') && ($index_item['assert_value'] > trim($output))) {
					cacti_log("Device[$host_id] DQ[" . $index_item['data_query_id'] . "] RECACHE ASSERT FAILED '" . $index_item['assert_value'] . '<' . trim($output), $print_data_to_stdout, 'POLLER');

					db_execute_prepared('REPLACE INTO poller_command
						(poller_id, time, action, command)
						VALUES (?, NOW(), ?, ?)',
						array($poller_id, POLLER_COMMAND_REINDEX, $item['host_id'] . ':' . $index_item['data_query_id']), true, $poller_db_cnn_id);

					$assert_fail = true;
				}

				/* update 'poller_reindex' with the correct information if:
				 * 1) the assert fails
				 * 2) the OP code is > or < meaning the current value could have changed without causing
				 *     the assert to fail */
				if (($assert_fail == true) || ($index_item['op'] == '>') || ($index_item['op'] == '<')) {
					db_execute_prepared('UPDATE poller_reindex
						SET assert_value = ?
						WHERE host_id = ?
						AND data_query_id = ?
						AND arg1 = ?',
						array($output, $host_id, $index_item['data_query_id'], $index_item['arg1']));

					// spike kill logic
					if (($assert_fail) &&
						(($index_item['op'] == '<') || ($index_item['arg1'] == '.1.3.6.1.2.1.1.3.0' || $index_item['arg1'] == '.1.3.6.1.6.3.10.2.1.3.0'))) {
						// don't spike kill unless we are certain
						if (!empty($output)) {
							$set_spike_kill = true;

							cacti_log("Device[$host_id] NOTICE: Spike Kill in Effect for '" . $item['hostname'] . "'.", $print_data_to_stdout, 'POLLER', debug_level($host_id, POLLER_VERBOSITY_DEBUG));
						}
					}
				}
			}

			// Uptime Goes Backwards reads the uptime on every poll, so keep the
			// Device uptime current between the system MIB refreshes.  Prefer the
			// agent uptime, as --mibs does, and fall back to the system uptime
			if ($device_uptime === false) {
				$device_uptime = $host_uptime;
			}

			if ($device_uptime !== false) {
				cmd_update_device_uptime($host_id, $device_uptime);
			}
		}
	}

	return $host_down;
}

/**
 * Retrieves the max column width. Used as part of Cacti's cmd functionality.
 *
 * @return int The resulting integer value.
 */
function get_max_column_width() {
	$pcol_data = db_fetch_row("SHOW COLUMNS FROM poller_output WHERE Field='output'");
	$bcol_data = db_fetch_row("SHOW COLUMNS FROM poller_output_boost WHERE Field='output'");

	if (isset($pcol_data['Type'])) {
		$pcol = $pcol_data['Type'];
		$data = explode('(', $pcol);
		$pmax  = trim($data[1], ')');
	}

	if (cacti_sizeof($bcol_data)) {
		$bcol = $bcol_data['Type'];
		$data = explode('(', $bcol);
		$bmax  = trim($data[1], ')');
	}

	return min($pmax, $bmax);
}

/**
 * Provides a generic means to catch exceptions to the Cacti log. Used as part of Cacti's cmd
 * functionality.
 *
 * @param int $signo The signal that was thrown by the interface.
 *
 * @return void No value is returned.
 */
function sig_handler($signo) {
	switch ($signo) {
		case SIGTERM:
		case SIGINT:
			cacti_log('WARNING: Cacti Poller process terminated by user', true, 'POLLER');

			// record the process as having completed
			record_cmdphp_done();
			db_close();

			exit;
			break;
		default:
			// ignore all other signals
	}
}

/**
 * Display_version. Used as part of Cacti's cmd functionality.
 *
 * @return void No value is returned.
 */
function display_version() {
	$version = get_cacti_version();
	print "Cacti Legacy Host Data Collector, Version $version, " . COPYRIGHT_YEARS . PHP_EOL;
}

/**
 * Displays the usage of the function. Used as part of Cacti's cmd functionality.
 *
 * @return void No value is returned.
 */
function display_help () {
	display_version();

	print PHP_EOL;
	print 'usage: cmd.php --first=ID --last=ID [--poller=ID] [--mibs] [--debug]' . PHP_EOL . PHP_EOL;

	print 'Cacti\'s legacy data collector.  This data collector is called by poller.php' . PHP_EOL;
	print 'every poller interval to gather information from devices.  It is recommended' . PHP_EOL;
	print 'that every system deploy spine instead of cmd.php in production due to the built' . PHP_EOL;
	print 'in scalability limits of cmd.php.' . PHP_EOL . PHP_EOL;

	print 'Required' . PHP_EOL;
	print '    --first  - First host id in the range to collect from.' . PHP_EOL;
	print '    --last   - Last host id in the range to collect from.' . PHP_EOL . PHP_EOL;

	print 'Optional:' . PHP_EOL;
	print '    --poller - The poller to run as.  Defaults to the system poller.' . PHP_EOL;
	print '    --mode   - The poller mode, either online, offline, or recovery.' . PHP_EOL;
	print '    --mibs   - Refresh all system mibs from hosts supporting snmp.' . PHP_EOL;
	print '    --debug  - Display verbose output during execution.' . PHP_EOL . PHP_EOL;
}
