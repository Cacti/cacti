<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * On-demand Boost builds one RRDtool update from several stored samples. One
 * sample without a usable value must become U and not spoil the other samples.
 */

namespace BoostInvalidOutputFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function boost_error_handler($errno, $errmsg, $filename = '', $linenum = 0, $vars = array()) {
	throw new \ErrorException($errmsg, 0, $errno, $filename, $linenum);
}

function read_config_option($name, $force = false) {
	return array('boost_rrd_update_max_records_per_select' => 1000, 'boost_rrd_update_string_length' => $GLOBALS['boost_invalid_length'])[$name] ?? '';
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	return $GLOBALS['boost_invalid_rows'];
}

function db_fetch_cell($sql) {
	return 100000;
}

function db_execute_prepared($sql, $params = array(), $log = true) {
	return true;
}

function boost_get_rrd_filename_and_template($local_data_id) {
	return array('rrd_path' => '/rra/7.rrd', 'rrd_template' => $GLOBALS['boost_invalid_template']);
}

function boost_get_input_field_names($local_data_id, $templated) {
	return $GLOBALS['boost_invalid_fields'];
}

function boost_get_unused_data_source_names($local_data_id) {
	return array('spare' => 'spare');
}

function boost_rrdtool_function_update($local_data_id, $rrd_path, $rrd_tmpl, $outbuf, $pipe) {
	$GLOBALS['boost_invalid_updates'][] = $rrd_tmpl . $outbuf;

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

$source = file_get_contents(dirname(__DIR__, 4) . '/lib/boost.php');

if ($source === false || preg_match('/^function boost_process_poller_output\(.*?^}\R/ms', $source, $matches) !== 1) {
	throw new \RuntimeException('Unable to extract boost_process_poller_output().');
}

$temporary = tempnam(sys_get_temp_dir(), 'boost-source-');
file_put_contents($temporary, '<?php namespace ' . __NAMESPACE__ . ';' . str_replace(
	array("set_error_handler('boost_error_handler')", "include_once(\$config['library_path'] . '/rrd.php');"),
	array("set_error_handler('BoostInvalidOutputFixture\\\\boost_error_handler')", ''),
	$matches[0]
));

try {
	require $temporary;
} finally {
	unlink($temporary);
}

/* Runs the stored samples, given as array(time, name, output), and returns the updates sent to RRDtool. */
function updates($samples, $template = '', $length = 2000, $fields = array('in' => 'ds_in', 'out' => 'ds_out', 'other' => 'spare')) {
	foreach (array('BOOST_TIMER_START' => 1, 'BOOST_TIMER_END' => 2, 'POLLER_VERBOSITY_MEDIUM' => 3, 'POLLER_VERBOSITY_HIGH' => 4) as $name => $value) {
		if (!defined($name)) {
			define($name, $value);
		}
	}

	$GLOBALS['boost_invalid_updates']  = array();
	$GLOBALS['boost_invalid_length']   = $length;
	$GLOBALS['boost_invalid_template'] = $template;
	$GLOBALS['boost_invalid_fields']   = $fields;
	$GLOBALS['boost_invalid_rows']     = array();

	foreach ($samples as $sample) {
		$GLOBALS['boost_invalid_rows'][] = array('local_data_id' => 7, 'data_template_id' => 1, 'timestamp' => $sample[0], 'rrd_name' => $sample[1], 'output' => $sample[2]);
	}

	$level = error_reporting();

	try {
		boost_process_poller_output(7, 'pipe');
	} catch (\Throwable $e) {
		restore_error_handler();
		error_reporting($level);

		throw $e;
	}

	return $GLOBALS['boost_invalid_updates'];
}

test('valid output keeps its update string', function () {
	expect(updates(array(array(300, '', 'in:1 out:2 other:9'), array(600, '', 'in:3 out:0x10'))))->toBe(array('ds_in:ds_out 300:1:2 600:3:16'));
	expect(updates(array(array(300, 'a', '1'), array(300, 'b', '2'), array(600, 'a', 'U'), array(600, 'b', '4')), 'a:b'))->toBe(array('a:b 300:1:2 600:U:4'));
});

test('invalid output of a multiple value script becomes U', function () {
	expect(updates(array(array(300, '', 'in:1 out:2'), array(600, '', 'timeout'), array(900, '', 'in:5 out:6'))))->toBe(array('ds_in:ds_out 300:1:2 600:U:U 900:5:6'));
});

test('invalid output before the first valid output sets a complete template', function () {
	expect(updates(array(array(300, '', 'timeout'), array(600, '', 'out:2 in:1'))))->toBe(array('ds_in:ds_out 300:U:U 600:1:2'));
});

test('output with another order or a missing field keeps the template order', function () {
	expect(updates(array(array(300, '', 'in:1 out:2'), array(600, '', 'out:4 in:3'), array(900, '', 'out:6'))))->toBe(array('ds_in:ds_out 300:1:2 600:3:4 900:U:6'));
});

test('a field that the first sample lacks is kept in later samples', function () {
	$fields = array('a' => 'a', 'b' => 'b', 'c' => 'c', 'other' => 'spare');

	expect(updates(array(array(300, '', 'a:1 c:3'), array(600, '', 'a:4 b:5 c:6'), array(900, '', 'a:7 b:8 c:9')), '', 2000, $fields))->toBe(array('a:b:c 300:1:U:3 600:4:5:6 900:7:8:9'));
	expect(updates(array(array(300, '', 'a:1 c:3'), array(600, '', 'c:6 a:4')), '', 2000, $fields))->toBe(array('a:b:c 300:1:U:3 600:4:U:6'));
});

test('invalid output of one named value becomes U for that value only', function () {
	expect(updates(array(array(300, 'a', '1'), array(300, 'b', 'No Such Instance'), array(600, 'a', '3'), array(600, 'b', '4')), 'a:b'))->toBe(array('a:b 300:1:U 600:3:4'));
	expect(updates(array(array(300, 'a', '1'), array(300, 'b', 'Error: timeout')), 'a:b'))->toBe(array('a:b 300:1:U'));
});

test('a long update is split between samples', function () {
	expect(updates(array(array(300, 'a', '1'), array(600, 'a', '2')), 'a', 3))->toBe(array('a 300:1', 'a 600:2'));
});

test('rows are passed on as read, as the primary key already keeps one row per time and name', function () {
	/* the query cannot return a repeated key; a repeated row given anyway is not filtered */
	expect(updates(array(array(300, 'a', '1'), array(300, 'a', '1'), array(600, 'a', '2')), 'a'))->toBe(array('a 300:1:1 600:2'))
		->and(updates(array(array(0, 'a', '5'), array(300, 'a', '6')), 'a'))->toBe(array('a 0:5 300:6'));
});
