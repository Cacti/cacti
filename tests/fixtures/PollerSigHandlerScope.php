<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Runs the unchanged sig_handler() of poller.php against an in-memory
 * poller_time table shared by several data collectors, as the main database
 * is when remote collectors are online. sig_handler() exits, so it runs in
 * its own process and reports the PIDs it signalled and the rows it left.
 *
 * Usage: php PollerSigHandlerScope.php <poller_id>
 */

namespace PollerSigHandlerScopeFixture;

if (PHP_SAPI !== 'cli') {
	exit;
}

require dirname(__DIR__) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__) . '/Helpers/SourceSlice.php';

define('SQL_NO_CACHE', '');
define('POLLER_VERBOSITY_LOW', 2);

$GLOBALS['poller_id']        = (int) ($argv[1] ?? 1);
$GLOBALS['poller_db_cnn_id'] = false;
$GLOBALS['killed']           = array();

$GLOBALS['pdo'] = new \PDO('sqlite::memory:', null, null, array(\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION));
$GLOBALS['pdo']->exec('CREATE TABLE poller_time (poller_id INTEGER, pid INTEGER, start_time TEXT, end_time TEXT)');
$GLOBALS['pdo']->sqliteCreateFunction('UNIX_TIMESTAMP', function ($time = null) {
	return $time === null ? time() : strtotime($time);
});

$started = date('Y-m-d H:i:s');

$GLOBALS['pdo']->exec("INSERT INTO poller_time VALUES
	(1, 1001, '$started', '0000-00-00 00:00:00'),
	(1, 1002, '$started', '$started'),
	(2, 2001, '$started', '0000-00-00 00:00:00'),
	(3, 3001, '$started', '0000-00-00 00:00:00')");

function fixture_sql($sql) {
	/* SQLite has no TRUNCATE, DELETE without a WHERE clause empties the table the same way */
	return preg_replace('/^\s*TRUNCATE\s+TABLE\s+/i', 'DELETE FROM ', $sql);
}

function db_fetch_assoc($sql, $log = true, $conn = false) {
	return db_fetch_assoc_prepared($sql, array(), $log, $conn);
}

function db_fetch_assoc_prepared($sql, $params = array(), $log = true, $conn = false) {
	$statement = $GLOBALS['pdo']->prepare(fixture_sql($sql));
	$statement->execute($params);

	return $statement->fetchAll(\PDO::FETCH_ASSOC);
}

function db_execute($sql, $log = true, $conn = false) {
	return db_execute_prepared($sql, array(), $log, $conn);
}

function db_execute_prepared($sql, $params = array(), $log = true, $conn = false) {
	return $GLOBALS['pdo']->prepare(fixture_sql($sql))->execute($params);
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function cacti_log($message, $output = false, $environ = '', $level = 0) {
}

function cacti_process_pid_for_log($pid) {
	return $pid;
}

function cacti_process_kill($pid, $signal = SIGTERM, $environ = 'POLLER') {
	$GLOBALS['killed'][] = (int) $pid;

	return true;
}

register_shutdown_function(function () {
	$rows = $GLOBALS['pdo']->query('SELECT poller_id, pid FROM poller_time ORDER BY pid')->fetchAll(\PDO::FETCH_ASSOC);

	print json_encode(array(
		'killed'    => $GLOBALS['killed'],
		'remaining' => array_map(function ($row) {
			return (int) $row['poller_id'] . ':' . (int) $row['pid'];
		}, $rows),
	)) . PHP_EOL;
});

/* the stand-in pids name processes that cannot be checked here, and that end on SIGTERM */
function cacti_process_signalable($pid, $permission_denied_is_alive = true) {
	return !in_array((int) $pid, $GLOBALS['killed'], true);
}

function cacti_process_age($pid, $proc_root = '/proc') {
	return null;
}

/* the runner's own /proc can hold a real, unrelated process under a stand-in pid, so none is read here */
function poller_collector_identity($pid, $age, $proc_root = '/proc') {
	return null;
}

function poller_process_stat($pid) {
	return null;
}

function read_config_option($name, $force = false) {
	return $name == 'cron_interval' ? '300' : '';
}

foreach (array('sig_handler', 'poller_end_collectors', 'poller_end_processes', 'poller_await_processes', 'poller_processes_running', 'poller_process_start') as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 2) . '/poller.php', $function, __NAMESPACE__);
}

sig_handler(SIGTERM);
