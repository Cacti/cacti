<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 4) . '/lib/rrd.php';

if (!function_exists('__')) {
	function __() {
		$args   = func_get_args();
		$format = array_shift($args);

		return $args ? vsprintf($format, $args) : $format;
	}
}

test('rrdtool_tune_ds_add_spec builds a DS spec with numeric limits', function () {
	expect(rrdtool_tune_ds_add_spec('traffic_in', 'COUNTER', 600, 0, 100))
		->toBe('DS:traffic_in:COUNTER:600:0:100');

	expect(rrdtool_tune_ds_add_spec('load', 'DERIVE', 300, -5, 5))
		->toBe('DS:load:DERIVE:300:-5:5');
});

test('rrdtool_tune_ds_add_spec falls back to U for non numeric limits', function () {
	expect(rrdtool_tune_ds_add_spec('x', 'GAUGE', 300, 'U', 'NaN'))->toBe('DS:x:GAUGE:300:U:U');
	expect(rrdtool_tune_ds_add_spec('x', 'GAUGE', 300, '', ''))->toBe('DS:x:GAUGE:300:U:U');
});

test('rrdtool_tune_ds_add_spec normalizes a 0/0 range to 0:U', function () {
	expect(rrdtool_tune_ds_add_spec('x', 'GAUGE', 300, 0, 0))->toBe('DS:x:GAUGE:300:0:U');
	expect(rrdtool_tune_ds_add_spec('x', 'COUNTER', 600, '0', '0'))->toBe('DS:x:COUNTER:600:0:U');
});

test('rrdtool_cacti_compare_ds reports a missing data source and an add tune', function () {
	$diff  = array();
	$cacti = array(
		'in'  => array('type' => 'COUNTER', 'minimal_heartbeat' => 600, 'min' => 0, 'max' => 'U'),
		'out' => array('type' => 'COUNTER', 'minimal_heartbeat' => 600, 'min' => 0, 'max' => 'U'),
	);
	$file  = array('in' => array('type' => 'COUNTER'));

	rrdtool_cacti_compare_ds($diff, '/rra/x.rrd', $cacti, $file);

	expect($diff['ds_count'])->toContain('requires 2');
	expect($diff['ds_count'])->toContain('will be added');
	expect($diff['ds']['out']['error'])->toContain('missing from the RRDfile');
	expect($diff['tune'])->toHaveCount(1);
	expect($diff['tune'][0])->toContain('DS:out:COUNTER:600:0:U');
});

test('rrdtool_cacti_compare_ds reports an extra data source and a DEL tune', function () {
	$diff  = array();
	$cacti = array('in' => array('type' => 'COUNTER', 'minimal_heartbeat' => 600, 'min' => 0, 'max' => 'U'));
	$file  = array('in' => array('type' => 'COUNTER'), 'legacy' => array('type' => 'GAUGE'));

	rrdtool_cacti_compare_ds($diff, '/rra/x.rrd', $cacti, $file);

	expect($diff['ds_count'])->toContain('will be removed');
	expect($diff['ds']['legacy']['error'])->toContain('not required by the Graph');
	expect($diff['tune'])->toHaveCount(1);
	expect($diff['tune'][0])->toContain('DEL:legacy');
});

test('rrdtool_cacti_compare_ds is silent when the data sources match', function () {
	$diff  = array();
	$cacti = array('in' => array('type' => 'COUNTER', 'minimal_heartbeat' => 600, 'min' => 0, 'max' => 'U'));
	$file  = array('in' => array('type' => 'COUNTER'));

	rrdtool_cacti_compare_ds($diff, '/rra/x.rrd', $cacti, $file);

	expect($diff)->toBe(array());
});

test('rrdtool_cacti_compare_max reports a maximum the RRDfile lost and tunes it back', function () {
	$diff = array();

	rrdtool_cacti_compare_max($diff, '/rra/x.rrd', 'load_1min', array('type' => 'GAUGE', 'min' => 0, 'max' => 'U'), array('max' => '5.0000000000e+02'));

	expect($diff['ds']['load_1min']['max'])->toContain("should be 'U'")
		->and($diff['tune'])->toBe(array('/rra/x.rrd --maximum load_1min:U'));

	$diff = array();

	rrdtool_cacti_compare_max($diff, '/rra/x.rrd', 'traffic_in', array('type' => 'COUNTER', 'min' => 0, 'max' => '1000000000'), array('max' => 'NaN'));

	expect($diff['tune'])->toBe(array('/rra/x.rrd --maximum traffic_in:1000000000'));
});

test('rrdtool_cacti_compare_max accepts the maximum the RRDfile was created with', function ($cacti, $file_max) {
	$diff = array();

	rrdtool_cacti_compare_max($diff, '/rra/x.rrd', 'ds', $cacti, array('max' => $file_max));

	expect($diff)->toBe(array());
})->with(array(
	'same number'           => array(array('type' => 'GAUGE', 'min' => 0, 'max' => '100'), '1.0000000000e+02'),
	'undefined'             => array(array('type' => 'GAUGE', 'min' => 0, 'max' => 'U'), 'NaN'),
	'gauge 0/0 becomes U'   => array(array('type' => 'GAUGE', 'min' => 0, 'max' => '0'), 'NaN'),
	'counter 0/0 becomes 1' => array(array('type' => 'COUNTER', 'min' => 0, 'max' => '0'), '1.0000000000e+00'),
	'unresolved query'      => array(array('type' => 'COUNTER', 'min' => 0, 'max' => '|query_ifSpeed|'), '1.0000000000e+07'),
));