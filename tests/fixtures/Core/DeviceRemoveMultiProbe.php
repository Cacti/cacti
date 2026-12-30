<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Runs api_device_remove_multi() on the JSON value of the first argument and
 * prints the database queries it made.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$config  = array('base_path' => dirname(__DIR__, 3), 'is_web' => false);
$queries = array();

function api_plugin_hook_function($hook, $data = null) {
	return $data;
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	$GLOBALS['queries'][] = array('sql' => $sql, 'params' => $params);

	return array();
}

function db_fetch_cell_prepared($sql, $params = array()) {
	return 1;
}

function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['queries'][] = array('sql' => $sql, 'params' => $params);

	return true;
}

foreach (array('functions', 'poller', 'api_graph', 'api_data_source', 'api_device') as $library) {
	require_once $config['base_path'] . '/lib/' . $library . '.php';
}

api_device_remove_multi(json_decode($argv[1], true));

print json_encode($queries);
