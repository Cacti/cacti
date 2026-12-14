<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * dsstats_poller_output() stores one rate per sample. The type, step, maximum
 * and previous value belong to one name of one Data Source, not to the name.
 */

namespace DsstatsPollerOutputTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/dsstats.php', 'dsstats_format_sql_numeric', __NAMESPACE__);

function db_qstr($value) {
	return "'" . addslashes($value) . "'";
}

function read_config_option($name, $force = false) {
	return ($name == 'dsstats_enable' ? 'on' : 300);
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function cacti_log($message, $output = false, $environ = 'CMDPHP') {
	$GLOBALS['dsstats_output_log'][] = $message;
}

function dsstats_error_handler($errno, $errmsg, $filename, $linenum, $vars = array()) {
	throw new \ErrorException($errmsg, 0, $errno, $filename, $linenum);
}

function db_fetch_assoc($sql) {
	$lasts = strpos($sql, 'data_source_stats_hourly_last') !== false;

	if (strpos($sql, 'data_source_type_id') === false && !$lasts) {
		return array();
	}

	$rows = array();

	foreach ($GLOBALS['dsstats_output_sources'] as $row) {
		if (preg_match('/WHERE (?:dtr\.)?local_data_id IN \(([0-9, ]+)\)/', $sql, $ids) !== 1 || in_array((string) $row['local_data_id'], explode(', ', $ids[1]), true)) {
			$rows[] = $lasts ? array('local_data_id' => $row['local_data_id'], 'rrd_name' => $row['data_source_name'], 'value' => $row['last_value']) : $row;
		}
	}

	return $rows;
}

function db_fetch_row_prepared($sql, $params = array()) {
	foreach ($GLOBALS['dsstats_output_sources'] as $row) {
		if ($row['local_data_id'] == $params[0] && (!isset($params[1]) || strcasecmp($row['data_source_name'], $params[1]) == 0)) {
			return $row;
		}
	}

	return array();
}

function db_fetch_cell_prepared($sql, $params = array()) {
	foreach ($GLOBALS['dsstats_output_sources'] as $row) {
		if ($row['local_data_id'] == $params[0] && (!isset($params[1]) || $row['data_source_name'] == $params[1])) {
			if (strpos($sql, 'rrd_step') !== false) {
				return $row['rrd_step'];
			}

			return strpos($sql, 'data_source_type_id') !== false ? $row['data_source_type_id'] : $row['last_value'];
		}
	}

	return '';
}

function db_execute($sql) {
	$GLOBALS['dsstats_output_writes'][] = $sql;

	return true;
}

$source = file_get_contents(dirname(__DIR__, 4) . '/lib/dsstats.php');

if ($source === false || preg_match('/^function dsstats_poller_output\(.*?^}\R/ms', $source, $matches) !== 1) {
	throw new \RuntimeException('Unable to extract dsstats_poller_output().');
}

$temporary = tempnam(sys_get_temp_dir(), 'dsstats-source-');
file_put_contents($temporary, '<?php namespace DsstatsPollerOutputTest;' . str_replace("set_error_handler('dsstats_error_handler')", "set_error_handler('DsstatsPollerOutputTest\\\\dsstats_error_handler')", $matches[0]));

try {
	require $temporary;
} finally {
	unlink($temporary);
}

function source($local_data_id, $type, $step, $last, $name = 'traffic', $maximum = 'U') {
	return array(
		'local_data_id'       => $local_data_id,
		'data_source_name'    => $name,
		'data_source_type_id' => $type,
		'rrd_step'            => $step,
		'rrd_maximum'         => $maximum,
		'last_value'          => $last,
	);
}

/* Runs one batch and returns the stored rates by 'id:name:time' and the stored last values by 'id:name'. */
function run_batch($sources, $updates) {
	$GLOBALS['dsstats_output_sources'] = $sources;
	$GLOBALS['dsstats_output_writes']  = array();
	$GLOBALS['dsstats_output_log']     = array();

	try {
		dsstats_poller_output($updates);
	} catch (\Throwable $e) {
		restore_error_handler();

		throw $e;
	}

	$result = array('rates' => array(), 'lasts' => array());

	foreach ($GLOBALS['dsstats_output_writes'] as $sql) {
		if (strpos($sql, 'hourly_cache') !== false) {
			preg_match_all("/\((\d+), '(\w+)', '([^']+)', ([^)]+)\)/", $sql, $rows, PREG_SET_ORDER);

			foreach ($rows as $row) {
				$result['rates'][$row[1] . ':' . $row[2] . ':' . strtotime($row[3])] = $row[4];
			}
		} else {
			preg_match_all("/\((\d+), '(\w+)', ([^,]+), ([^)]+)\)/", $sql, $rows, PREG_SET_ORDER);

			foreach ($rows as $row) {
				$result['lasts'][$row[1] . ':' . $row[2]] = $row[3];
			}
		}
	}

	return $result;
}

test('two Data Sources with the same name keep their own type and step', function () {
	$result = run_batch(
		array(source(1, 2, 300, '1000'), source(2, 1, 60, '1000'), source(3, 2, 60, '1000')),
		array(
			array('local_data_id' => 1, 'times' => array(3000 => array('traffic' => '4000'))),
			array('local_data_id' => 2, 'times' => array(3000 => array('traffic' => '4000'))),
			array('local_data_id' => 3, 'times' => array(3000 => array('traffic' => '4000'))),
		)
	);

	expect($result['rates'])->toBe(array('1:traffic:3000' => '10', '2:traffic:3000' => '4000', '3:traffic:3000' => '50'));
});

test('the maximum of the Data Source limits a wrapped counter', function () {
	$result = run_batch(
		array(source(4, 2, 1, '4294967290', 'traffic', '5'), source(5, 2, 1, '4294967290', 'traffic', '100')),
		array(
			array('local_data_id' => 4, 'times' => array(3000 => array('traffic' => '10'))),
			array('local_data_id' => 5, 'times' => array(3000 => array('traffic' => '10'))),
		)
	);

	expect($result['rates'])->toBe(array('4:traffic:3000' => 'NULL', '5:traffic:3000' => '16'));
});

test('several samples in one batch each start from the sample before', function ($type) {
	$result = run_batch(
		array(source(6, $type, 300, '1000')),
		array(array('local_data_id' => 6, 'times' => array(
			3000 => array('traffic' => '4000'),
			3300 => array('traffic' => '7000'),
			3600 => array('traffic' => 'U'),
			3900 => array('traffic' => '13000'),
			4200 => array('traffic' => '16000'),
		)))
	);

	expect($result['rates'])->toBe(array(
		'6:traffic:3000' => '10',
		'6:traffic:3300' => '10',
		'6:traffic:3600' => 'NULL',
		'6:traffic:3900' => 'NULL',
		'6:traffic:4200' => '10',
	));
	expect($result['lasts']['6:traffic'])->toBe('16000');
})->with(array('COUNTER' => 2, 'DERIVE' => 3, 'DCOUNTER' => 6, 'DDERIVE' => 7));

test('an unknown sample of a rounding type is stored as NULL', function ($type) {
	$result = run_batch(
		array(source(7, $type, 300, '1000')),
		array(array('local_data_id' => 7, 'times' => array(3000 => array('traffic' => 'U'))))
	);

	expect($result['rates'])->toBe(array('7:traffic:3000' => 'NULL'))
		->and($result['lasts'])->toBe(array('7:traffic' => 'NULL'));
})->with(array('DCOUNTER' => 6, 'DDERIVE' => 7));

test('a Data Source without a step has no rate', function ($type) {
	$result = run_batch(
		array(source(8, $type, 0, '1000')),
		array(array('local_data_id' => 8, 'times' => array(3000 => array('traffic' => '4000'))))
	);

	expect($result['rates'])->toBe(array('8:traffic:3000' => 'NULL'))
		->and($result['lasts'])->toBe(array('8:traffic' => '4000'));
})->with(array('COUNTER' => 2, 'DERIVE' => 3));

test('an unknown type does not reuse the rate of the sample before', function () {
	$result = run_batch(
		array(source(9, 1, 300, null, 'gauge'), source(10, 99, 300, null, 'odd')),
		array(
			array('local_data_id' => 9, 'times' => array(3000 => array('gauge' => '42'))),
			array('local_data_id' => 10, 'times' => array(3000 => array('odd' => '7'))),
		)
	);

	expect($result['rates'])->toBe(array('9:gauge:3000' => '42', '10:odd:3000' => 'NULL'))
		->and($GLOBALS['dsstats_output_log'][0])->toContain("'99'");
});

test('a name that the Data Source does not define does not use the type of another name', function () {
	$result = run_batch(
		array(source(11, 1, 300, null, 'gauge'), source(11, 2, 300, '1000', 'Traffic')),
		array(array('local_data_id' => 11, 'times' => array(3000 => array('traffic' => '4000', 'other' => '7'))))
	);

	expect($result['rates'])->toBe(array('11:traffic:3000' => '10', '11:other:3000' => 'NULL'));
});
