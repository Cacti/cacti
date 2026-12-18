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

require_once dirname(__DIR__, 3) . '/Helpers/BoostOnDemandHarness.php';

/* Runs the stored samples, given as array(time, name, output), and returns the updates sent to RRDtool. */
function updates($samples, $template = '', $length = 2000, $fields = array('in' => 'ds_in', 'out' => 'ds_out', 'other' => 'spare')) {
	$rows = array();

	foreach ($samples as $sample) {
		$rows[] = array('local_data_id' => 7, 'data_template_id' => 1, 'timestamp' => $sample[0], 'rrd_name' => $sample[1], 'output' => $sample[2]);
	}

	\BoostOnDemandHarness\reset(array(
		'settings' => array('boost_rrd_update_max_records_per_select' => 1000, 'boost_rrd_update_string_length' => $length),
		'rows'     => $rows,
		'template' => $template,
		'fields'   => $fields,
		'unused'   => array('spare' => 'spare'),
	));

	\BoostOnDemandHarness\run();

	return $GLOBALS['boost_on_demand']['commands'];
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
