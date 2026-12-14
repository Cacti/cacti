<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace RrdIpcMetricSerializationTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function rrdtool_warn_outside_rra($path) {
	return false;
}

function read_config_option($name) {
	return 0;
}

function file_exists($path) {
	return true;
}

function get_rrdtool_version() {
	return '1.8.0';
}

function cacti_log($message) {
	$GLOBALS['rrd_ipc_log'][] = $message;
}

function rrdtool_execute($command, ...$args) {
	$GLOBALS['rrd_ipc_commands'][] = $command;

	return 'OK u:0.00 s:0.00 r:0.00';
}

foreach (array('rrdtool_function_update', 'rrdtool_response_ok') as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrd.php', $function, __NAMESPACE__);
}

/**
 * Update one RRDfile and return the commands that reach RRDtool.
 *
 * @param array $values The value of each data source name
 *
 * @return array The commands
 */
function rrd_update_commands(array $values) {
	$GLOBALS['rrd_ipc_commands'] = array();
	$GLOBALS['rrd_ipc_log']      = array();

	rrdtool_function_update(array(
		'/rra/5.rrd' => array(
			'local_data_id'    => 5,
			'data_template_id' => 0,
			'times'            => array(1700000000 => $values),
		),
	));

	return $GLOBALS['rrd_ipc_commands'];
}

test('a collected value reaches RRDtool as one number or as unknown', function ($value, $sent) {
	expect(rrd_update_commands(array('traffic_in' => $value, 'traffic_out' => 2)))
		->toBe(array('update /rra/5.rrd --skip-past-updates --template traffic_in:traffic_out 1700000000:' . $sent . ':2'));
})->with(array(
	'integer'                   => array(42, '42'),
	'decimal'                   => array('1.5', '1.5'),
	'64 bit counter'            => array('18446744073709551615', '18446744073709551615'),
	'surrounding white space'   => array(" 7\r\n", '7'),
	'empty'                     => array('', 'U'),
	'white space only'          => array(" \n", 'U'),
	'null'                      => array(null, 'U'),
	'false'                     => array(false, 'U'),
	'text'                      => array('NaN', 'U'),
	'a second value'            => array('1:2', 'U'),
	'a second command'          => array("1\nupdate /rra/6.rrd N:9", 'U'),
	'a comma as decimal point'  => array('1,5', 'U'),
));

test('a data source name that would change the command is refused', function () {
	expect(rrd_update_commands(array("traffic_in\ninfo /rra/6.rrd" => 1)))->toBe(array())
		->and($GLOBALS['rrd_ipc_log'])->toBe(array('ERROR: Invalid RRD update data source name for local_data_id: 5.'));
});
