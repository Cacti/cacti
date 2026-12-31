<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Runs the real process registry functions of lib/poller.php against scripted database answers
 * and prints what they did as JSON. Each mode runs in its own process, because the registry keeps
 * what it learnt about the table for the life of the process.
 *
 *   swap        a MEMORY table is replaced by an empty InnoDB table
 *   deferred    a MEMORY table is left alone while a Boost run is registered in it
 *   alter       an InnoDB table gains the unique task key and the hostname column in place
 *   raced       another process converted the table while this one waited for the lock
 *   failed      the conversion did not take, and the lock was not granted
 *   unreadable  the table's shape cannot be read
 *   legacy      a table that still lacks the hostname column
 *   registry    the registry on a converted table, shared with another host
 *   running     this host's timed-out task whose process still runs
 *   force       a registration cleared by hand, as install and upgrade --clear-registration do */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

/* the process a timed-out registration names, which runs this same script */
if (($argv[1] ?? '') === 'sleep') {
	sleep(30);

	exit;
}

require dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
$root = dirname(__DIR__, 4);
require $root . '/include/global_constants.php';
require $root . '/lib/poller.php';

/* a pid that no process can have */
const GONE_PID = 999999999;

const STATE_CURRENT = ['engine' => 'InnoDB', 'task_key' => 3, 'hostname_column' => 1];
const STATE_MEMORY  = ['engine' => 'MEMORY', 'task_key' => 0, 'hostname_column' => 0];
const STATE_INNODB  = ['engine' => 'InnoDB', 'task_key' => 0, 'hostname_column' => 0];
const STATE_LEGACY  = ['engine' => 'InnoDB', 'task_key' => 3, 'hostname_column' => 0];

function record($sql, $params = []) {
	$GLOBALS['sql'][] = [preg_replace('/\s+/', ' ', trim($sql)), $params];
}

function db_table_exists($table, $log = true, $db_conn = false) {
	return $GLOBALS['table_exists'];
}

function db_column_exists($table, $column, $log = true, $db_conn = false) {
	return true;
}

/** The table's shape, read in turn from the scripted states; the last one stays. */
function db_fetch_row($sql, $log = true, $db_conn = false) {
	if (strpos($sql, 'information_schema.TABLES') !== false) {
		return count($GLOBALS['states']) > 1 ? array_shift($GLOBALS['states']) : $GLOBALS['states'][0];
	}

	record($sql);

	return [];
}

function db_fetch_cell($sql, $col_name = '', $log = true, $db_conn = false) {
	record($sql);

	if (strpos($sql, 'GET_LOCK') !== false) {
		return $GLOBALS['lock'];
	}

	/* the unexpired Boost registrations in a MEMORY table */
	return strpos($sql, "tasktype = 'boost'") !== false ? $GLOBALS['boost'] : '1';
}

function db_fetch_cell_prepared($sql, $params = [], $log = true, $db_conn = false) {
	record($sql, $params);

	return $GLOBALS['cell'];
}

function db_execute($sql, $log = true, $db_conn = false) {
	record($sql);

	return $GLOBALS['execute'];
}

function db_execute_prepared($sql, $params = [], $log = true, $db_conn = false) {
	record($sql, $params);

	return $GLOBALS['execute'];
}

function db_fetch_row_prepared($sql, $params = [], $log = true, $db_conn = false) {
	record($sql, $params);

	return $GLOBALS['row'];
}

function db_fetch_assoc_prepared($sql, $params = [], $log = true, $db_conn = false) {
	record($sql, $params);

	return $GLOBALS['rows'];
}

function db_fetch_assoc($sql, $log = true, $db_conn = false) {
	return [];
}

function db_affected_rows($db_conn = false) {
	return $GLOBALS['affected'];
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') {
	$GLOBALS['log'][] = $message;
}

function cacti_sizeof($value) {
	return is_array($value) || $value instanceof Countable ? count($value) : 0;
}

/** Start a step with fresh records and the given database answers. */
function step($answers = []) {
	$GLOBALS['sql'] = [];
	$GLOBALS['log'] = [];

	foreach (array_merge(['row' => [], 'rows' => [], 'cell' => '0', 'execute' => true, 'affected' => 1, 'table_exists' => true], $answers) as $name => $value) {
		$GLOBALS[$name] = $value;
	}
}

/** What a step did: its result, its statements, and what it logged. */
function done($result) {
	return ['result' => $result, 'sql' => $GLOBALS['sql'], 'log' => $GLOBALS['log']];
}

$mode    = $argv[1] ?? '';
$here    = cacti_process_registry_hostname();
$results = [];
$GLOBALS['lock']  = '1';
$GLOBALS['boost'] = '0';

switch ($mode) {
	case 'swap':
		/* read before the lock, read again under it, and judged after the change */
		$GLOBALS['states'] = [STATE_MEMORY, STATE_MEMORY, STATE_CURRENT];
		step();
		$results['first']  = done(cacti_process_registry_ensure_table());
		$results['create'] = cacti_process_registry_table_sql('processes_new');
		step();
		$results['again']  = done(cacti_process_registry_ensure_table());

		break;
	case 'deferred':
		/* nothing is learnt while the conversion waits, so each call reads the table again */
		$GLOBALS['states'] = [STATE_MEMORY, STATE_MEMORY, STATE_MEMORY, STATE_MEMORY, STATE_MEMORY, STATE_MEMORY, STATE_CURRENT];
		$GLOBALS['boost']  = '2';
		step();
		$results['running'] = done(cacti_process_registry_ensure_table());
		/* a count that cannot be read is not taken for an idle Boost */
		$GLOBALS['boost']   = false;
		step();
		$results['unread']  = done(cacti_process_registry_ensure_table());
		$GLOBALS['boost']   = '0';
		step();
		$results['ended']   = done(cacti_process_registry_ensure_table());

		break;
	case 'alter':
		$GLOBALS['states'] = [STATE_INNODB, STATE_INNODB, STATE_CURRENT];
		step();
		$results['first'] = done(cacti_process_registry_ensure_table());

		break;
	case 'alter_host':
		$GLOBALS['states'] = [STATE_LEGACY, STATE_LEGACY, STATE_CURRENT];
		step();
		$results['first'] = done(cacti_process_registry_ensure_table());

		break;
	case 'raced':
		$GLOBALS['states'] = [STATE_MEMORY, STATE_CURRENT];
		step();
		$results['first'] = done(cacti_process_registry_ensure_table());

		break;
	case 'failed':
		$GLOBALS['states'] = [STATE_MEMORY];
		$GLOBALS['lock']   = '0';
		step();
		$results['first'] = done(cacti_process_registry_ensure_table());

		break;
	case 'unreadable':
		/* nothing is learnt from a table that cannot be read, so the next call reads it again */
		$GLOBALS['states'] = [[], STATE_CURRENT];
		step();
		$results['first']  = done(cacti_process_registry_ensure_table());
		step();
		$results['second'] = done(cacti_process_registry_ensure_table());

		break;
	case 'legacy':
		/* the conversion does not take, so the column stays missing */
		$GLOBALS['states'] = [STATE_LEGACY];
		step();
		$results['has_hostname'] = cacti_process_registry_has_hostname();
		step();
		$results['prune']        = done(cacti_process_registry_prune());
		step();
		$results['retire']       = done(cacti_process_registry_retire_expired_foreign('test', 'child'));
		step();
		register_process('test', 'child', 1, 4242, 300);
		unregister_process('test', 'child', 1);
		unregister_process('test', 'child', 1, 4242);
		$results['register']     = done(null);

		break;
	case 'registry':
		$GLOBALS['states'] = [STATE_CURRENT];

		$local    = ['id' => 1, 'pid' => GONE_PID, 'tasktype' => 'test', 'taskname' => 'child', 'taskid' => 1, 'timeout' => 300, 'hostname' => $here];
		$legacy   = ['hostname' => ''] + $local;
		$foreign  = ['id' => 2, 'hostname' => 'other-host.invalid'] + $local;
		$timed    = ['timeout_exceeded' => 1700000000, 'current_timestamp' => 1700000400];
		$fresh    = ['timeout_exceeded' => 0, 'current_timestamp' => 1700000400];

		$results['hostname']   = [$here, $here === substr((string) gethostname(), 0, 100)];
		$results['is_local']   = [cacti_process_registry_row_is_local($local), cacti_process_registry_row_is_local($legacy),
			cacti_process_registry_row_is_local(['pid' => 1]), cacti_process_registry_row_is_local($foreign)];

		/* a row is retired by its id, and a failed or missed delete is not counted */
		step();
		$results['retire']        = done(cacti_process_registry_retire($foreign));
		step(['affected' => 0]);
		$results['retire_missed'] = cacti_process_registry_retire($foreign);
		step(['execute' => false]);
		$results['retire_failed'] = cacti_process_registry_retire($foreign);

		/* a cleanup loop sees this host's rows and rows without a host; another host's expired rows go */
		step();
		$results['local_rows'] = done(cacti_process_registry_local_rows([$local, $legacy, $foreign]));
		step();
		$results['local_none'] = cacti_process_registry_local_rows(false);

		step(['affected' => 3]);
		$results['retire_foreign']        = done(cacti_process_registry_retire_expired_foreign('test', 'child'));
		step(['execute' => false]);
		$results['retire_foreign_failed'] = cacti_process_registry_retire_expired_foreign('test', 'child');
		step(['table_exists' => false]);
		$results['retire_foreign_none']   = cacti_process_registry_retire_expired_foreign('test', 'child');

		step(['cell' => '1']);
		$results['held']     = done(cacti_process_registry_row_held($foreign));
		step(['cell' => '0']);
		$results['released'] = cacti_process_registry_row_held($foreign);

		/* the expired rows without a host go first, then this host's rows whose process is gone */
		step(['rows' => [$local, ['id' => 3, 'pid' => getmypid()] + $local]]);
		$results['prune'] = done(cacti_process_registry_prune());
		step(['execute' => false, 'rows' => []]);
		$results['prune_failed'] = cacti_process_registry_prune();

		/* registration, and the branches of a task that is already registered */
		step();
		$results['start_free']            = done(register_process_start('test', 'child', 1, 300));
		step(['row' => $foreign + $timed]);
		$results['start_foreign_expired'] = done(register_process_start('test', 'child', 1, 300));
		step(['row' => $foreign + $fresh]);
		$results['start_foreign_held']    = done(register_process_start('test', 'child', 1, 300));
		step(['row' => ['pid' => 1] + $local + $timed]);
		$results['start_system_pid']      = done(register_process_start('test', 'child', 1, 300));
		step(['row' => $local + $timed]);
		$results['start_timed_out']       = done(register_process_start('test', 'child', 1, 300));
		step(['row' => ['pid' => getmypid()] + $local + $fresh]);
		$results['start_running']         = done(register_process_start('test', 'child', 1, 300));
		step(['row' => $legacy + $fresh]);
		$results['start_exited']          = done(register_process_start('test', 'child', 1, 300));
		step(['affected' => 0]);
		$results['start_lost']            = done(register_process_start('test', 'child', 1, 300));
		step(['execute' => false]);
		$results['register_failed']       = register_process('test', 'child', 1, 4242, 300);

		step();
		unregister_process('test', 'child', 1);
		unregister_process('test', 'child', 1, 4242);
		$results['unregister'] = done(null);

		/* the timeout sweep neither tests nor signals another host's pid, and retires its row */
		step(['rows' => [$foreign + ['registered_age' => 400]]]);
		timeout_kill_registered_processes('test');
		$results['sweep_foreign'] = done(null);

		break;
	case 'running':
		/* this host's registration timed out while its process still runs, so it is signalled */
		$GLOBALS['states'] = [STATE_CURRENT];

		$child = proc_open([PHP_BINARY, __FILE__, 'sleep'], [], $pipes);
		$pid   = proc_get_status($child)['pid'];
		usleep(200000);

		step(['row' => ['id' => 1, 'pid' => $pid, 'tasktype' => 'test', 'taskname' => 'child', 'taskid' => 1, 'timeout' => 300, 'hostname' => $here, 'timeout_exceeded' => 1700000000, 'current_timestamp' => 1700000400]]);
		$started = microtime(true);
		$results['start'] = done(register_process_start('test', 'child', 1, 300));
		proc_close($child);

		/* the child sleeps for 30 seconds unless it was signalled */
		$results['signalled'] = microtime(true) - $started < 10;

		break;
	case 'force':
		/* a registration that has not timed out, left by a process that is gone, under the name
		 * this host had before it was renamed */
		$GLOBALS['states'] = [STATE_CURRENT];

		$stale = ['id' => 2, 'pid' => GONE_PID, 'tasktype' => 'install', 'taskname' => 'master', 'taskid' => 0, 'timeout' => 86400,
			'started' => '2026-12-17 10:00:00', 'hostname' => 'previous-name.invalid', 'timeout_exceeded' => 0, 'current_timestamp' => 1700000400];

		/* without --clear-registration the task stays refused and nothing is deleted */
		step(['row' => $stale]);
		$results['refused']    = done(register_process_start('install', 'master', 0, 86400));
		step(['row' => $stale]);
		$results['cleared']    = done(cacti_process_registry_clear_stale('install', 'master', 0));
		step(['row' => ['hostname' => $here] + $stale]);
		$results['local_dead'] = done(cacti_process_registry_clear_stale('install', 'master', 0));
		step(['row' => ['pid' => getmypid(), 'hostname' => $here] + $stale]);
		$results['own_pid']    = done(cacti_process_registry_clear_stale('install', 'master', 0));
		step();
		$results['none']       = done(cacti_process_registry_clear_stale('install', 'master', 0));
		step(['row' => $stale, 'affected' => 0]);
		$results['raced']      = done(cacti_process_registry_clear_stale('install', 'master', 0));
		step(['row' => $stale, 'table_exists' => false]);
		$results['no_table']   = done(cacti_process_registry_clear_stale('install', 'master', 0));

		/* a pid that cannot name a process is cleared, and PID 1 always runs */
		foreach (['pid_zero' => 0, 'pid_wide' => 4294967295, 'pid_one' => 1] as $name => $pid) {
			step(['row' => ['pid' => $pid, 'hostname' => $here] + $stale]);
			$results[$name] = done(cacti_process_registry_clear_stale('install', 'master', 0));
		}

		/* a process of this host that still runs, whatever script it runs, keeps its row */
		$child = proc_open([PHP_BINARY, __FILE__, 'sleep'], [], $pipes);
		$pid   = proc_get_status($child)['pid'];
		usleep(200000);

		step(['row' => ['pid' => $pid, 'hostname' => $here] + $stale]);
		$results['live']        = done(cacti_process_registry_clear_stale('install', 'master', 0));
		step(['row' => ['pid' => $pid, 'hostname' => ''] + $stale]);
		$results['live_legacy'] = done(cacti_process_registry_clear_stale('install', 'master', 0));

		proc_terminate($child);
		proc_close($child);

		break;
	default:
		fwrite(STDERR, "unknown mode\n");

		exit(2);
}

print json_encode($results) . PHP_EOL;
