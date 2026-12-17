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
 * On-demand Boost deletes exactly the live rows it read. The session time zone
 * comes from poller.timezone, and when a zone turns its clocks back the instants
 * of the repeated local hours share one local time. America/New_York repeats one
 * hour; Antarctica/Casey went from +11 to +08 on 2023-03-08 and repeated three.
 * Each row that was read must still be deleted, and a row inserted meanwhile
 * must be kept.
 */

namespace BoostOnDemandDeleteDstMariaDbFixture;

use PDO;

function boost_error_handler($errno, $errmsg, $filename = '', $linenum = 0, $vars = array()) {
	throw new \ErrorException($errmsg, 0, $errno, $filename, $linenum);
}

function read_config_option($name, $force = false) {
	return array('boost_rrd_update_max_records_per_select' => 5000, 'boost_rrd_update_string_length' => 2000)[$name] ?? '';
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	$statement = $GLOBALS['boost_dst']['pdo']->prepare($sql);
	$statement->execute($params);

	return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function db_fetch_cell($sql) {
	/* no poller is running, so every stored row is older than the cut-off */
	return 1893456000;
}

function db_execute_prepared($sql, $params = array(), $log = true) {
	$GLOBALS['boost_dst']['executed'][] = $sql;

	return $GLOBALS['boost_dst']['pdo']->prepare($sql)->execute($params);
}

function boost_get_rrd_filename_and_template($local_data_id) {
	return array('rrd_path' => '/rra/7.rrd', 'rrd_template' => 'v');
}

function boost_get_input_field_names($local_data_id, $templated) {
	return array();
}

function boost_get_unused_data_source_names($local_data_id) {
	return array();
}

function boost_rrdtool_function_update($local_data_id, $rrd_path, $rrd_tmpl, $outbuf, $pipe) {
	$GLOBALS['boost_dst']['updates'][] = $outbuf;

	/* a recovered sample arrives while RRDtool is busy, inside the repeated local time */
	$pdo = $GLOBALS['boost_dst']['pdo'];
	$pdo->exec("SET time_zone = '+00:00'");
	$pdo->prepare("INSERT INTO poller_output_boost VALUES (7, 'v', ?, '9')")->execute(array($GLOBALS['boost_dst']['concurrent']));
	$pdo->prepare('SET time_zone = ?')->execute(array($GLOBALS['boost_dst']['zone']));

	return 'OK';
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
	$source = file_get_contents(dirname(__DIR__, 2) . '/lib/boost.php');

	if ($source === false || preg_match('/^function boost_process_poller_output\(.*?^}\R/ms', $source, $matches, PREG_OFFSET_CAPTURE) !== 1) {
		throw new \RuntimeException('Unable to extract boost_process_poller_output().');
	}

	foreach (array('BOOST_TIMER_START' => 1, 'BOOST_TIMER_END' => 2, 'POLLER_VERBOSITY_MEDIUM' => 3, 'POLLER_VERBOSITY_HIGH' => 4) as $name => $value) {
		if (!defined($name)) {
			define($name, $value);
		}
	}

	$temporary = tempnam(sys_get_temp_dir(), 'boost-dst-');
	file_put_contents($temporary, '<?php namespace ' . __NAMESPACE__ . ';' . str_repeat("\n", substr_count(substr($source, 0, $matches[0][1]), "\n")) . str_replace(
		array("set_error_handler('boost_error_handler')", "include_once(\$config['library_path'] . '/rrd.php');"),
		array("set_error_handler('BoostOnDemandDeleteDstMariaDbFixture\\\\boost_error_handler')", ''),
		$matches[0][0]
	));
	/* keep the line numbers of the source, so coverage is reported against it */
	$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath(dirname(__DIR__, 2) . '/lib/boost.php');

	try {
		require $temporary;
	} finally {
		unlink($temporary);
	}
}

beforeEach(function () {
	$host     = getenv('BOOST_DB_HOST') ?: '127.0.0.1';
	$port     = getenv('BOOST_DB_PORT') ?: '3306';
	$database = getenv('BOOST_DB_NAME') ?: 'cacti_boost_contract';
	$pdo      = new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",
		getenv('BOOST_DB_USER') ?: 'root', getenv('BOOST_DB_PASSWORD') ?: '',
		array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));

	if ($pdo->query("SELECT CONVERT_TZ('2026-11-01 05:30:00', '+00:00', 'America/New_York')")->fetchColumn() === null) {
		$this->markTestSkipped('The server has no time zone tables.');
	}

	$pdo->exec("SET SESSION sql_mode = ''");
	$pdo->exec('DROP TABLE IF EXISTS poller_output_boost');
	$pdo->exec('DROP TABLE IF EXISTS data_local');
	$pdo->exec('CREATE TABLE data_local (id int unsigned NOT NULL, data_template_id int unsigned NOT NULL, PRIMARY KEY (id)) ENGINE=InnoDB');
	$pdo->exec("CREATE TABLE poller_output_boost (
		local_data_id int(10) unsigned NOT NULL default '0',
		rrd_name varchar(19) NOT NULL default '',
		time timestamp NOT NULL default '0000-00-00 00:00:00',
		output varchar(512) NOT NULL,
		PRIMARY KEY USING BTREE (local_data_id, time, rrd_name)) ENGINE=InnoDB");
	$pdo->exec('INSERT INTO data_local VALUES (7, 1)');

	$GLOBALS['config']    = array('library_path' => '');
	$GLOBALS['boost_dst'] = array('pdo' => $pdo, 'executed' => array(), 'updates' => array());
});

afterEach(function () {
	if (isset($GLOBALS['boost_dst']['pdo'])) {
		$GLOBALS['boost_dst']['pdo']->exec('DROP TABLE IF EXISTS poller_output_boost');
		$GLOBALS['boost_dst']['pdo']->exec('DROP TABLE IF EXISTS data_local');
	}
});

/*
 * Seeds the UTC sample times, runs on-demand Boost in the session time zone and returns the
 * handled count, the RRDtool update and the rows left, read back in UTC.
 */
function boostDstRun($zone, $samples, $concurrent) {
	$pdo = $GLOBALS['boost_dst']['pdo'];
	$pdo->exec("SET time_zone = '+00:00'");

	foreach ($samples as $index => $time) {
		$pdo->prepare("INSERT INTO poller_output_boost VALUES (7, 'v', ?, ?)")->execute(array($time, (string) ($index + 1)));
	}

	$pdo->prepare('SET time_zone = ?')->execute(array($zone));
	$GLOBALS['boost_dst']['zone']       = $zone;
	$GLOBALS['boost_dst']['concurrent'] = $concurrent;

	$level = error_reporting();

	try {
		$handled = boost_process_poller_output(7, 'pipe');
	} catch (\Throwable $e) {
		restore_error_handler();
		error_reporting($level);

		throw $e;
	}

	$pdo->exec("SET time_zone = '+00:00'");

	return array(
		$handled,
		$GLOBALS['boost_dst']['updates'],
		$pdo->query('SELECT time, output FROM poller_output_boost ORDER BY time')->fetchAll(PDO::FETCH_NUM),
	);
}

test('every row read in the repeated fall-back hour is deleted and a concurrent one is kept', function () {
	/* 05:30 UTC is 01:30 EDT and 06:30 UTC is 01:30 EST */
	[$handled, $updates, $remaining] = boostDstRun('America/New_York',
		array('2026-11-01 05:30:00', '2026-11-01 06:30:00', '2026-11-01 07:30:00'), '2026-11-01 06:00:00');

	expect($handled)->toBe(3)
		->and($updates)->toBe(array(' 1793511000:1 1793514600:2 1793518200:3'))
		->and($remaining)->toBe(array(array('2026-11-01 06:00:00', '9')));
});

test('rows read before a three hour fall-back are deleted and a concurrent one is kept', function () {
	/* the clocks went back at 16:00 UTC, so local times up to three hours later occur twice */
	[$handled, $updates, $remaining] = boostDstRun('Antarctica/Casey',
		array('2023-03-08 14:30:00', '2023-03-08 15:00:00'), '2023-03-08 14:45:00');

	expect($handled)->toBe(2)
		->and($updates)->toBe(array(' 1678285800:1 1678287600:2'))
		->and($remaining)->toBe(array(array('2023-03-08 14:45:00', '9')));
});
