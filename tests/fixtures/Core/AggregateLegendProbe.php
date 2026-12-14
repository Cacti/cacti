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
 * Copies one graph's items into an aggregate graph and prints the legend texts
 * that were saved, as JSON.
 *
 * argv: JSON list of legend texts.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root   = dirname(__DIR__, 3);
$config = array('base_path' => $root);
$items  = array();
$saved  = array();

foreach (json_decode($argv[1], true) as $index => $text) {
	$items[] = array('id' => $index + 1, 'graph_type_id' => 9, 'cdef_id' => 0, 'color_id' => 0, 'hard_return' => 'on',
		'consolidation_function_id' => 1, 'sequence' => $index + 1, 'text_format' => $text);
}

require $root . '/include/global_constants.php';
require $root . '/lib/variables.php';
require $root . '/lib/aggregate.php';
require $root . '/lib/api_aggregate.php';

function cacti_log(...$args) {
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function cacti_count($value) {
	return cacti_sizeof($value);
}

function read_config_option($name) {
	return '';
}

function get_uptime($host) {
	return '';
}

function api_plugin_hook_function($name, $value = null) {
	return $value;
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	return strpos($sql, 'graph_templates_item') !== false ? $GLOBALS['items'] : array();
}

function db_fetch_row_prepared($sql, $params = array()) {
	if (strpos($sql, 'graph_local') !== false) {
		return array('host_id' => 3, 'graph_template_id' => 0, 'snmp_query_id' => 0, 'snmp_index' => '');
	}

	$host = array_fill_keys(array('hostname', 'site_name', 'notes', 'location', 'polling_time', 'avg_time', 'cur_time',
		'availability', 'snmp_version', 'snmp_auth_protocol', 'snmp_priv_protocol', 'ping_method', 'ping_port', 'ping_timeout',
		'ping_retries', 'snmp_port', 'snmp_timeout', 'max_oids', 'external_id', 'bulk_walk_size', 'device_threads'), '');

	return array('id' => 3, 'description' => 'router', 'snmp_community' => 'sample-community', 'snmp_username' => 'sample-user',
		'snmp_password' => 'sample-password', 'snmp_priv_passphrase' => 'sample-passphrase', 'snmp_context' => 'sample-context',
		'snmp_engine_id' => 'sample-engine') + $host;
}

function sql_save($save, $table) {
	$GLOBALS['saved'][] = $save['text_format'];

	return 1;
}

$struct_graph_item = array();
$graph_item_types  = array();

aggregate_graphs_insert_graph_items(5, 4, 0, array(), array(), 1, 0, array(), array(), array(), 0, '', 'on', AGGREGATE_TOTAL_NONE);

print json_encode($saved, JSON_THROW_ON_ERROR);
