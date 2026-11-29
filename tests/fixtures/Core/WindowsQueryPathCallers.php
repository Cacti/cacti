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

namespace CactiWindowsQueryPathCallersFixture;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);
require_once dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require_once $root . '/include/global_constants.php';
require_once $root . '/lib/functions.php';
require_once $root . '/lib/data_query.php';

$GLOBALS['config'] = array(
	'is_web'               => false,
	'poller_id'            => 1,
	'library_path'         => $root . '/lib',
	'base_path'            => 'C:/Program Files (x86)/Cacti',
	'cacti_server_os'      => 'win32',
	'config_options_array' => array(
		'path_php_binary' => 'C:/PHP/php.exe',
		'log_destination' => 0,
		'log_verbosity'   => POLLER_VERBOSITY_NONE,
		'selective_debug' => ''
	)
);

$GLOBALS['dq_caller_state'] = array(
	'type_id'        => DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER,
	'xml'            => array(),
	'shell_commands' => array(),
	'poller_items'   => array()
);

function db_fetch_row_prepared($sql, $params = array(), $log = true, $db_conn = false) {
	if (strpos($sql, 'FROM data_template_data') !== false) {
		return array(
			'id'                    => 10,
			'type_id'               => $GLOBALS['dq_caller_state']['type_id'],
			'data_template_data_id' => 20,
			'data_template_id'      => 30,
			'active'                => 'on',
			'rrd_step'              => 300,
			'name'                  => 'Windows Script Query'
		);
	}

	if (strpos($sql, 'FROM host') !== false) {
		return array(
			'id'       => 0,
			'hostname' => '127.0.0.1'
		);
	}

	return array();
}

function db_fetch_assoc_prepared($sql, $params = array(), $log = true, $db_conn = false) {
	if (strpos($sql, 'FROM snmp_query_graph_rrd') !== false) {
		return array(
			array(
				'snmp_field_name'      => 'ifOut',
				'data_template_rrd_id' => 40
			)
		);
	}

	return array();
}

function db_fetch_cell_prepared($sql, $params = array(), $col_name = '', $log = true, $db_conn = false) {
	if (strpos($sql, 'poller_id') !== false) {
		return 1;
	}

	if (strpos($sql, 'FROM data_template_data') !== false) {
		return 21;
	}

	return 0;
}

function data_query_field_list($data_template_data_id) {
	return array('output_type' => '1');
}

function get_data_query_array($snmp_query_id) {
	return $GLOBALS['dq_caller_state']['xml'];
}

function data_input_whitelist_check($data_input_id) {
	return true;
}

function get_data_source_item_name($data_template_rrd_id) {
	return 'traffic_out';
}

function api_poller_cache_item_add($host_id, $host_field_override, $local_data_id, $rrd_step, $poller_action_id, $data_source_item_name, $num_rrd_items, $arg1 = '', $arg2 = '', $arg3 = '') {
	$item = array(
		'action' => $poller_action_id,
		'arg1'   => $arg1
	);

	$GLOBALS['dq_caller_state']['poller_items'][] = $item;

	return $item;
}

function shell_exec($command) {
	$GLOBALS['dq_caller_state']['shell_commands'][] = $command;

	return '42';
}

function dsv_log($label, $value = '') {
}

function prepare_validate_result($output) {
	return $output;
}

\cacti_fixture_source_function($root . '/lib/functions.php', 'test_data_source', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/utility.php', 'update_poller_cache', __NAMESPACE__);

$valid_xml = array(
	'script_path'     => '"|path_cacti|/scripts/query.php"',
	'script_function' => 'ss_query',
	'arg_prepend'     => 'prepend',
	'arg_get'         => 'get',
	'fields'          => array(
		'ifOut' => array('query_name' => 'out')
	)
);

$invalid_xml = array(
	'script_path'     => 'C:/Cacti[Lab]/query.php',
	'script_function' => 'ss_query',
	'arg_prepend'     => 'prepend',
	'arg_get'         => 'get',
	'fields'          => array(
		'ifOut' => array('query_name' => 'out')
	)
);

$run_test_data_source = static function ($type_id, $xml) {
	$GLOBALS['dq_caller_state']['type_id']        = $type_id;
	$GLOBALS['dq_caller_state']['xml']            = $xml;
	$GLOBALS['dq_caller_state']['shell_commands'] = array();

	$result = test_data_source(30, 0, 1, 'idx1');

	return array(
		'result'   => $result,
		'commands' => $GLOBALS['dq_caller_state']['shell_commands']
	);
};

$run_update_poller_cache = static function ($type_id, $xml, $local_data_id) {
	$GLOBALS['dq_caller_state']['type_id']      = $type_id;
	$GLOBALS['dq_caller_state']['xml']          = $xml;
	$GLOBALS['dq_caller_state']['poller_items'] = array();

	$items = update_poller_cache(array(
		'id'               => $local_data_id,
		'host_id'          => 0,
		'snmp_query_id'    => 1,
		'snmp_index'       => 'idx1',
		'data_template_id' => 30
	), false);

	return array(
		'items'    => $items,
		'recorded' => $GLOBALS['dq_caller_state']['poller_items']
	);
};

$verdict = array(
	'test_data_source' => array(
		'script_server_valid'   => $run_test_data_source(DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER, $valid_xml),
		'script_server_invalid' => $run_test_data_source(DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER, $invalid_xml),
		'script_query_valid'    => $run_test_data_source(DATA_INPUT_TYPE_SCRIPT_QUERY, $valid_xml),
		'script_query_invalid'  => $run_test_data_source(DATA_INPUT_TYPE_SCRIPT_QUERY, $invalid_xml)
	),
	'update_poller_cache' => array(
		'script_server_valid'   => $run_update_poller_cache(DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER, $valid_xml, 101),
		'script_server_invalid' => $run_update_poller_cache(DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER, $invalid_xml, 102),
		'script_query_valid'    => $run_update_poller_cache(DATA_INPUT_TYPE_SCRIPT_QUERY, $valid_xml, 103),
		'script_query_invalid'  => $run_update_poller_cache(DATA_INPUT_TYPE_SCRIPT_QUERY, $invalid_xml, 104)
	)
);

print json_encode($verdict, JSON_THROW_ON_ERROR) . "\n";
