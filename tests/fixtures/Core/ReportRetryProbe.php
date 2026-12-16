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
 * Runs the unchanged retry planning of lib/reports.php and the report loop of
 * poller_reports.php against an SQLite table. The argument holds the report
 * row, whether its mail is accepted and the number of poller runs; before each
 * run after the first, a planned retry is made due. Prints the row and the log
 * after each run.
 *
 *   php ReportRetryProbe.php '{"report":{"intrvl":1},"runs":4,"sent":false}'
 */

namespace CactiReportRetryProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

date_default_timezone_set('UTC');

foreach (array('MINUTE' => 10, 'HOUR' => 11, 'DAY' => 1, 'WEEK' => 2, 'MONTH_DAY' => 3, 'MONTH_WEEKDAY' => 4, 'YEAR' => 5) as $name => $value) {
	define('REPORTS_SCHED_INTVL_' . $name, $value);
}

define('POLLER_VERBOSITY_LOW', 2);
define('POLLER_VERBOSITY_MEDIUM', 3);

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
$root     = dirname(__DIR__, 3);
$db       = new \PDO('sqlite::memory:', null, null, array(\PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC));
$log      = array();
$attempts = 0;

$db->exec('CREATE TABLE reports (id INTEGER, user_id INTEGER, name TEXT, email TEXT, intrvl INTEGER, count INTEGER, offset INTEGER, mailtime INTEGER, lastsent INTEGER, retry_count INTEGER, retry_time INTEGER, enabled TEXT)');
$db->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');

function db_execute_prepared($sql, $params = array()) {
	return $GLOBALS['db']->prepare(str_replace('"stats_reports"', "'stats_reports'", $sql))->execute($params);
}

function db_fetch_assoc($sql) {
	return $GLOBALS['db']->query($sql)->fetchAll();
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	$statement = $GLOBALS['db']->prepare(str_replace('"on"', "'on'", $sql));
	$statement->execute($params);

	return $statement->fetchAll();
}

function db_fetch_row_prepared($sql, $params = array()) {
	return array('id' => 1, 'enabled' => 'on', 'locked' => '');
}

function is_realm_allowed($realm, $user = 0) {
	return true;
}

function cacti_sizeof($array) {
	return is_array($array) ? count($array) : 0;
}

function reports_log($string, $output = false, $environ = 'REPORTS', $level = 1) {
	if (preg_match('/^(NOTE|WARNING)/', $string)) {
		$GLOBALS['log'][] = preg_replace('/\d{4}-\d\d-\d\d \d\d:\d\d:\d\d/', 'TIME', $string);
	}
}

/* stands in for rendering and mailing; a sent report gets the update that generate_report() makes */
function generate_report($report, $force = false) {
	$GLOBALS['attempts']++;

	if (!$GLOBALS['scenario']['sent']) {
		return false;
	}

	\cacti_fixture_source_block($GLOBALS['root'] . '/lib/reports.php', __NAMESPACE__, '/(\$next = reports_interval_start\(.*?\$report\[\'id\'\]\)\);)/s', array('report' => $report));

	return true;
}

foreach (array('reports_interval_step', 'reports_interval_start', 'utime_add', 'reports_plan_retry') as $function) {
	\cacti_fixture_source_function($root . '/lib/reports.php', $function, __NAMESPACE__);
}

$row = $scenario['report'] + array('id' => 1, 'user_id' => 1, 'name' => 'Report', 'email' => 'to@example.test', 'intrvl' => 1, 'count' => 1, 'offset' => 0, 'mailtime' => time() - 60, 'lastsent' => 0, 'retry_count' => 0, 'retry_time' => 0, 'enabled' => 'on');

$db->prepare('INSERT INTO reports (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));

$result = array();

for ($run = 0; $run < $scenario['runs']; $run++) {
	if ($run > 0 && empty($scenario['early'])) {
		$db->exec('UPDATE reports SET retry_time = ' . (time() - 1) . ' WHERE retry_time > 0');
	}

	$log      = array();
	$attempts = 0;
	$now      = time();

	\cacti_fixture_source_block($root . '/poller_reports.php', __NAMESPACE__, '/^(if \(!\$force\) \{\n\t\$reports = db_fetch.*?^\})\n\nif \(!\$force\)/ms', array('t' => $now, 'force' => !empty($scenario['force']), 'number_sent' => 0, 'start' => microtime(true)));

	$after    = $db->query('SELECT mailtime, lastsent, retry_count, retry_time FROM reports')->fetch();
	$result[] = array(
		'attempts'    => $attempts,
		'retry_count' => (int) $after['retry_count'],
		'retry_in'    => $after['retry_time'] > 0 ? (int) round(($after['retry_time'] - $now) / 60) : 0,
		'rescheduled' => $after['mailtime'] > $now,
		'sent'        => $after['lastsent'] > 0,
		'log'         => $log,
	);
}

print json_encode($result);
