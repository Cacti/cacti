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
 * Scheduled Boost: boost_process_local_data_ids() runs against the real RRD
 * metadata functions of lib/boost.php. A failed metadata lookup must keep the
 * archived samples, and the debug output of non-templated multi-output fields
 * must not index the field map by the sample value.
 */

namespace BoostLocalDataIdsReviewFixture;

$root = dirname(__DIR__, 4);

function boost_error_handler($errno, $errmsg, $filename = '', $linenum = 0, $vars = array()) {
	throw new \ErrorException($errmsg, 0, $errno, $filename, $linenum);
}

function boost_refresh_rrdtool_version() {
	return '1.7.2';
}

function get_rrdtool_version() {
	return '1.7.2';
}

function cacti_version_compare($left, $right, $operator) {
	return version_compare($left, $right, $operator);
}

function read_config_option($name, $force = false) {
	return $GLOBALS['boost_ldi']['settings'][$name] ?? '';
}

function boost_is_valid_archive_table($table) {
	return true;
}

function array_rekey($array, $key, $key_value) {
	$output = array();

	foreach ((array) $array as $item) {
		if (is_array($key_value)) {
			$output[$item[$key]] = array_intersect_key($item, array_flip($key_value));
		} else {
			$output[$item[$key]] = $item[$key_value];
		}
	}

	return $output;
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	$GLOBALS['boost_ldi']['queries'][] = $sql;

	if (str_contains($sql, 'poller_data_template_field_mappings')) {
		return $GLOBALS['boost_ldi']['mappings'];
	}

	if (str_contains($sql, 'data_input AS di')) {
		return $GLOBALS['boost_ldi']['stream_rows'];
	}

	if (str_contains($sql, 'poller_item AS pi')) {
		return $GLOBALS['boost_ldi']['poller_item_rows'];
	}

	return array();
}

function db_fetch_row_prepared($sql, $params = array()) {
	return array('range_handler' => 1, 'range_start' => 7, 'range_end' => 7, 'expected_rows' => cacti_sizeof($GLOBALS['boost_ldi']['archive']));
}

function db_fetch_cell_prepared($sql, $params = array()) {
	return 1;
}

function db_execute_prepared($sql, $params = array(), $log = true) {
	$GLOBALS['boost_ldi']['executed'][] = $sql;

	return true;
}

function boost_fetch_archive_range($table, $start, $end) {
	return $GLOBALS['boost_ldi']['archive'];
}

function boost_expand_stream_rrd_path($local_data_id, $path) {
	return '/rra/stream_' . $local_data_id . '.rrd';
}

function boost_get_unused_data_source_names($local_data_id) {
	return array();
}

function boost_get_input_field_names($local_data_id, $templated) {
	return $GLOBALS['boost_ldi']['input_fields'];
}

function boost_process_output($local_data_id, $outarray, $rrd_path, $rrd_tmplp, $rrdtool_pipe) {
	$GLOBALS['boost_ldi']['outputs'][] = array('local_data_id' => $local_data_id, 'rrd_path' => $rrd_path, 'values' => $outarray);

	return true;
}

function boost_backend_circuit_open() {
	return false;
}

function boost_timer($name, $type) {
}

function cacti_log($message, $output = false, $environ = '', $level = 0) {
	$GLOBALS['boost_ldi']['logs'][] = $message;
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function is_hexadecimal($value) {
	return preg_match('/^0x[0-9a-f]+$/i', $value) === 1;
}

function boostLdiLoad($root) {
	if (function_exists(__NAMESPACE__ . '\\boost_process_local_data_ids')) {
		return;
	}

	$sources = array(
		$root . '/poller_boost.php' => array('boost_process_local_data_ids'),
		$root . '/lib/boost.php'    => array(
			'boost_reset_rrd_metadata_page_cache',
			'boost_prime_rrd_metadata_cache',
			'boost_get_rrd_filename_and_template',
			'boost_get_stream_rrd_metadata',
		),
	);

	foreach ($sources as $file => $functions) {
		$source = file_get_contents($file);

		foreach ($functions as $function) {
			if ($source === false || preg_match('/^function ' . preg_quote($function, '/') . '\(.*?^}\R/ms', $source, $matches, PREG_OFFSET_CAPTURE) !== 1) {
				throw new \RuntimeException("Unable to extract $function().");
			}

			$temporary = tempnam(sys_get_temp_dir(), 'boost-ldi-');
			file_put_contents($temporary, '<?php namespace ' . __NAMESPACE__ . ';' . str_repeat("\n", substr_count(substr($source, 0, $matches[0][1]), "\n")) . str_replace(
				array("set_error_handler('boost_error_handler')", "include_once(\$config['library_path'] . '/rrd.php');"),
				array("set_error_handler('" . __NAMESPACE__ . "\\\\boost_error_handler')", ''),
				$matches[0][0]
			));
			/* keep the line numbers of the source, so coverage is reported against it */
			$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath($file);

			try {
				require $temporary;
			} finally {
				unlink($temporary);
			}
		}
	}
}

/* Runs one scheduled child range for Local Data ID 7 and returns its result. */
function boostLdiRun() {
	$level = error_reporting();

	ob_start();

	try {
		return boost_process_local_data_ids(1, 'pipe');
	} catch (\Throwable $e) {
		restore_error_handler();
		error_reporting($level);

		throw $e;
	} finally {
		$GLOBALS['boost_ldi']['printed'] = ob_get_clean();
	}
}

beforeEach(function () use ($root) {
	boostLdiLoad($root);

	$GLOBALS['config']           = array('library_path' => $root . '/lib');
	$GLOBALS['archive_table']    = 'poller_output_boost_arch_1';
	$GLOBALS['range_start']      = 1;
	$GLOBALS['range_end']        = 10;
	$GLOBALS['run_id']           = str_repeat('a', 32);
	$GLOBALS['max_run_duration'] = 1200;
	$GLOBALS['current_lock']     = false;
	$GLOBALS['debug']            = false;
	$GLOBALS['get_memory']       = false;

	$GLOBALS['boost_ldi'] = array(
		'settings'         => array('boost_rrd_update_string_length' => 2000, 'boost_rrd_update_interval' => 60),
		'archive'          => array(),
		'mappings'         => array(),
		'poller_item_rows' => array(),
		'stream_rows'      => array(),
		'input_fields'     => array(),
		'queries'          => array(),
		'executed'         => array(),
		'outputs'          => array(),
		'logs'             => array(),
		'printed'          => '',
	);
});

test('a failed Stream metadata lookup retains the archived samples instead of discarding them', function () {
	/* a Stream data source has no poller items, so its metadata comes from the Stream lookup, which fails */
	$GLOBALS['boost_ldi']['archive'] = array(
		array('local_data_id' => 7, 'data_template_id' => 0, 'timestamp' => '100', 'rrd_name' => 'value', 'output' => '1'),
	);
	$GLOBALS['boost_ldi']['stream_rows'] = false;

	expect(boostLdiRun())->toBe(-1)
		->and($GLOBALS['boost_ldi']['outputs'])->toBe(array())
		->and(implode("\n", $GLOBALS['boost_ldi']['executed']))->not->toContain('DELETE FROM poller_output_boost_local_data_ids');
});

test('every archived source is primed before the loop reads its RRD file', function () {
	$GLOBALS['boost_ldi']['archive'] = array(
		array('local_data_id' => 7, 'data_template_id' => 0, 'timestamp' => '100', 'rrd_name' => 'value', 'output' => '1'),
	);
	$GLOBALS['boost_ldi']['stream_rows'] = array(
		array('local_data_id' => 7, 'data_template_id' => 0, 'data_source_name' => 'value', 'data_source_path' => '<path_rra>/s.rrd', 'unused' => 0),
	);

	expect(boostLdiRun())->toBe(1)
		->and($GLOBALS['boost_ldi']['outputs'])->toHaveCount(1)
		->and($GLOBALS['boost_ldi']['outputs'][0]['rrd_path'])->toBe('/rra/stream_7.rrd');

	/* the per-source lookup ran from the primed cache: one poller item and one Stream query in total */
	$lookups = array_filter($GLOBALS['boost_ldi']['queries'], static fn ($sql) => str_contains($sql, 'data_input AS di') || str_contains($sql, 'poller_item AS pi'));

	expect($lookups)->toHaveCount(2);
});

test('non-templated multi-output debug output maps each field by its name', function () {
	$GLOBALS['boost_ldi']['settings']['path_boost_log'] = '/var/log/boost.log';
	$GLOBALS['boost_ldi']['archive'] = array(
		array('local_data_id' => 7, 'data_template_id' => 0, 'timestamp' => '100', 'rrd_name' => '', 'output' => 'in:5 out:6'),
	);
	$GLOBALS['boost_ldi']['poller_item_rows'] = array(
		array('local_data_id' => 7, 'data_template_id' => 0, 'data_source_name' => 'ds_in', 'rrd_name' => '', 'rrd_path' => '/rra/7.rrd', 'unused' => 0),
		array('local_data_id' => 7, 'data_template_id' => 0, 'data_source_name' => 'ds_out', 'rrd_name' => '', 'rrd_path' => '/rra/7.rrd', 'unused' => 0),
	);
	$GLOBALS['boost_ldi']['input_fields'] = array('in' => 'ds_in', 'out' => 'ds_out');

	expect(boostLdiRun())->toBe(1)
		->and($GLOBALS['boost_ldi']['printed'])->toContain("[map in->ds_in]")
		->and($GLOBALS['boost_ldi']['printed'])->toContain("[map out->ds_out]")
		->and(substr_count($GLOBALS['boost_ldi']['printed'], '[map in->ds_in]'))->toBe(1)
		->and($GLOBALS['boost_ldi']['printed'])->not->toContain('[map 5->')
		->and($GLOBALS['boost_ldi']['printed'])->not->toContain('[map 6->')
		->and($GLOBALS['boost_ldi']['outputs'][0]['values'][0])->toMatchArray(array('timestamp' => '100', 'ds_in' => '5', 'ds_out' => '6'));
});

test('non-templated multi-output fields without a mapped data source are not counted as values', function () {
	$GLOBALS['boost_ldi']['archive'] = array(
		array('local_data_id' => 7, 'data_template_id' => 0, 'timestamp' => '100', 'rrd_name' => '', 'output' => 'spare:5 other:6'),
		array('local_data_id' => 7, 'data_template_id' => 0, 'timestamp' => '200', 'rrd_name' => '', 'output' => 'in:7 spare:8'),
	);
	$GLOBALS['boost_ldi']['poller_item_rows'] = array(
		array('local_data_id' => 7, 'data_template_id' => 0, 'data_source_name' => 'ds_in', 'rrd_name' => '', 'rrd_path' => '/rra/7.rrd', 'unused' => 0),
	);
	$GLOBALS['boost_ldi']['input_fields'] = array('in' => 'ds_in');

	/* the first sample holds no field of the RRD file, so only the second one is written */
	expect(boostLdiRun())->toBe(2)
		->and($GLOBALS['boost_ldi']['outputs'])->toHaveCount(1)
		->and($GLOBALS['boost_ldi']['outputs'][0]['values'])->toBe(array(array('timestamp' => '200', 'ds_in' => '7')));
});

/* last: boost_process_local_data_ids() keeps the template field mappings in a static for the process */
test('templated multi-output debug output maps each field by its name', function () {
	$GLOBALS['boost_ldi']['settings']['path_boost_log'] = '/var/log/boost.log';
	$GLOBALS['boost_ldi']['mappings'] = array(
		array('keyname' => '4_in', 'data_source_name' => 'ds_in'),
	);
	$GLOBALS['boost_ldi']['archive'] = array(
		array('local_data_id' => 7, 'data_template_id' => 4, 'timestamp' => '100', 'rrd_name' => '', 'output' => 'in:5'),
	);
	$GLOBALS['boost_ldi']['poller_item_rows'] = array(
		array('local_data_id' => 7, 'data_template_id' => 4, 'data_source_name' => 'ds_in', 'rrd_name' => '', 'rrd_path' => '/rra/7.rrd', 'unused' => 0),
	);

	expect(boostLdiRun())->toBe(1)
		->and($GLOBALS['boost_ldi']['printed'])->toContain('[map in->ds_in]')
		->and($GLOBALS['boost_ldi']['printed'])->not->toContain('[map ds_in->');
});
