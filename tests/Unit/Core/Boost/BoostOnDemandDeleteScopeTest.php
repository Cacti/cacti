<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * On-demand Boost reads the live rows of one data source, writes them to the
 * RRD file and then deletes them. Other writers, such as poller_recovery.php
 * forwarding samples a Remote Data Collector stored while offline, can insert
 * older samples between the read and the delete. Only the rows that were read
 * may be deleted. The real SQL runs against SQLite with the two MySQL time
 * functions it uses registered as the identity on Unix timestamps, so time
 * zones are covered by integration/BoostOnDemandDeleteDstMariaDbTest.php.
 */

namespace BoostOnDemandDeleteScopeFixture;

use PDO;

function boost_error_handler($errno, $errmsg, $filename = '', $linenum = 0, $vars = array()) {
	throw new \ErrorException($errmsg, 0, $errno, $filename, $linenum);
}

function read_config_option($name, $force = false) {
	return array('boost_rrd_update_max_records_per_select' => 5000, 'boost_rrd_update_string_length' => 2000)[$name] ?? '';
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	$statement = $GLOBALS['boost_ods']['pdo']->prepare($sql);

	return $statement->execute($params) ? $statement->fetchAll(PDO::FETCH_ASSOC) : false;
}

function db_fetch_cell($sql) {
	/* no poller is running, so every row older than this cut-off is eligible */
	return 100000;
}

function db_execute_prepared($sql, $params = array(), $log = true) {
	$GLOBALS['boost_ods']['executed'][] = $sql;

	if (str_starts_with($sql, 'DELETE') && $GLOBALS['boost_ods']['fail_deletes']-- > 0) {
		return false;
	}

	$statement = $GLOBALS['boost_ods']['pdo']->prepare($sql);

	return $statement->execute($params);
}

function boost_get_rrd_filename_and_template($local_data_id) {
	return array('rrd_path' => '/rra/7.rrd', 'rrd_template' => 'value');
}

function boost_get_input_field_names($local_data_id, $templated) {
	return array();
}

function boost_get_unused_data_source_names($local_data_id) {
	return array();
}

function boost_rrdtool_function_update($local_data_id, $rrd_path, $rrd_tmpl, $outbuf, $pipe) {
	$GLOBALS['boost_ods']['updates'][] = $outbuf;

	/* a concurrent writer stores samples while RRDtool is busy */
	foreach ($GLOBALS['boost_ods']['concurrent'] as $row) {
		$GLOBALS['boost_ods']['pdo']->prepare('INSERT INTO poller_output_boost VALUES (?, ?, ?, ?)')->execute($row);
	}

	$GLOBALS['boost_ods']['concurrent'] = array();

	return $GLOBALS['boost_ods']['update_result'];
}

function boost_get_arch_table_names($table) {
	return array();
}

function get_rrdtool_version() {
	return '1.7.2';
}

function cacti_version_compare($left, $right, $operator) {
	return version_compare($left, $right, $operator);
}

function cacti_log($message, $output = false, $environ = '', $level = 0) {
}

function cacti_system_zone_set() {
}

function boost_reset_rrd_metadata_page_cache() {
}

function boost_timer($name, $type) {
}

function cacti_count($value) {
	return count($value);
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function is_hexadecimal($value) {
	return preg_match('/^0x[0-9a-f]+$/i', $value) === 1;
}

if (!function_exists(__NAMESPACE__ . '\\boost_process_poller_output')) {
	$source = file_get_contents(dirname(__DIR__, 4) . '/lib/boost.php');

	if ($source === false || preg_match('/^function boost_process_poller_output\(.*?^}\R/ms', $source, $matches, PREG_OFFSET_CAPTURE) !== 1) {
		throw new \RuntimeException('Unable to extract boost_process_poller_output().');
	}

	$temporary = tempnam(sys_get_temp_dir(), 'boost-ods-');
	file_put_contents($temporary, '<?php namespace ' . __NAMESPACE__ . ';' . str_repeat("\n", substr_count(substr($source, 0, $matches[0][1]), "\n")) . str_replace(
		array("set_error_handler('boost_error_handler')", "include_once(\$config['library_path'] . '/rrd.php');"),
		array("set_error_handler('BoostOnDemandDeleteScopeFixture\\\\boost_error_handler')", ''),
		$matches[0][0]
	));
	/* keep the line numbers of the source, so coverage is reported against it */
	$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath(dirname(__DIR__, 4) . '/lib/boost.php');

	try {
		require $temporary;
	} finally {
		unlink($temporary);
	}
}

/* Returns the (local_data_id, rrd_name, time) keys left in poller_output_boost. */
function remaining() {
	return $GLOBALS['boost_ods']['pdo']->query('SELECT local_data_id, rrd_name, time
		FROM poller_output_boost
		ORDER BY local_data_id, time, rrd_name')->fetchAll(PDO::FETCH_NUM);
}

function seed($rows) {
	$statement = $GLOBALS['boost_ods']['pdo']->prepare('INSERT INTO poller_output_boost VALUES (?, ?, ?, ?)');

	foreach ($rows as $row) {
		$statement->execute($row);
	}
}

function run() {
	$level = error_reporting();

	try {
		return boost_process_poller_output(7, 'pipe');
	} catch (\Throwable $e) {
		restore_error_handler();
		error_reporting($level);

		throw $e;
	}
}

beforeEach(function () {
	$pdo = new PDO('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT));
	$pdo->sqliteCreateFunction('FROM_UNIXTIME', static fn ($value) => (string) (int) $value, 1);
	$pdo->sqliteCreateFunction('UNIX_TIMESTAMP', static fn ($value) => (string) (int) $value, 1);
	$pdo->exec('CREATE TABLE data_local (id INTEGER PRIMARY KEY, data_template_id INTEGER NOT NULL)');
	$pdo->exec("CREATE TABLE poller_output_boost (local_data_id INTEGER NOT NULL, rrd_name TEXT NOT NULL DEFAULT '',
		time INTEGER NOT NULL, output TEXT NOT NULL, PRIMARY KEY (local_data_id, time, rrd_name))");
	$pdo->exec('INSERT INTO data_local VALUES (7, 1), (8, 1)');

	$GLOBALS['config']    = array('library_path' => '');
	$GLOBALS['boost_ods'] = array(
		'pdo'           => $pdo,
		'executed'      => array(),
		'updates'       => array(),
		'concurrent'    => array(),
		'update_result' => 'OK',
		'fail_deletes'  => 0,
	);
});

test('an older sample inserted while the read rows are written is retained', function () {
	seed(array(array(7, 'value', 1000, '1'), array(7, 'value', 3000, '3')));

	/* recovery forwards a sample from inside the window that was already read */
	$GLOBALS['boost_ods']['concurrent'] = array(array(7, 'value', 2000, '2'));

	expect(run())->toBe(2)
		->and($GLOBALS['boost_ods']['updates'])->toBe(array(' 1000:1 3000:3'))
		->and(remaining())->toBe(array(array(7, 'value', 2000)));
});

test('every row that was read is deleted and other data sources are untouched', function () {
	$rows = array();

	for ($i = 1; $i <= 1203; $i++) {
		$rows[] = array(7, 'value', $i * 10, (string) $i);
	}

	$rows[] = array(8, 'value', 500, '9');
	seed($rows);

	expect(run())->toBe(1203)
		->and(remaining())->toBe(array(array(8, 'value', 500)));
});

test('rows are retained when the RRD update is not acknowledged', function () {
	seed(array(array(7, 'value', 1000, '1')));
	$GLOBALS['boost_ods']['update_result'] = 'ERROR: busy';

	expect(run())->toBe(-1)
		->and(remaining())->toBe(array(array(7, 'value', 1000)))
		->and(implode("\n", $GLOBALS['boost_ods']['executed']))->not->toContain('DELETE FROM poller_output_boost');
});

test('a failed delete stops at that statement and reports the rows as retained', function () {
	$rows = array();

	for ($i = 1; $i <= 1001; $i++) {
		$rows[] = array(7, 'value', $i * 10, (string) $i);
	}

	seed($rows);
	$GLOBALS['boost_ods']['fail_deletes'] = 1;

	$deletes = static fn () => count(array_filter($GLOBALS['boost_ods']['executed'], static fn ($sql) => str_starts_with($sql, 'DELETE')));

	expect(run())->toBe(-1)
		->and($deletes())->toBe(1)
		->and(remaining())->toHaveCount(1001);
});
