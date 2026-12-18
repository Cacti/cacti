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
 * Runs the unchanged tree creation block of cli/add_tree.php with the highest
 * tree sequence and the save result given by the scenario, and prints the row
 * it saved, what it printed and its exit status.
 *
 *   php AddTreeCreateProbe.php '{"max_sequence":4,"saved_id":9}'
 */

namespace CactiAddTreeCreateProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root     = dirname(__DIR__, 3);
$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

$GLOBALS['probe'] = array('saved' => null, 'sorted' => null);

function db_fetch_cell($sql) {
	return $GLOBALS['scenario']['max_sequence'];
}

function db_fetch_cell_prepared($sql, $params = array()) {
	return false;
}

function sql_save($array, $table) {
	$GLOBALS['probe']['saved'] = $array;

	return $GLOBALS['scenario']['saved_id'];
}

function api_tree_sort_branch($leaf_id, $tree_id) {
	$GLOBALS['probe']['sorted'] = $tree_id;
}

function display_help() {
}

ob_start();

register_shutdown_function(function () {
	$GLOBALS['probe']['output'] = ob_get_clean();

	print json_encode($GLOBALS['probe'], JSON_THROW_ON_ERROR);

	/* the block ends the process, with status 1 on a failed save; the verdict reports it */
	exit(0);
});

\cacti_fixture_source_block($root . '/cli/add_tree.php', __NAMESPACE__, '/^(\t\t\$treeOpts = array\(\);\n.*?\n\t\texit\(0\);\n)/ms', array(
	'name'        => 'r7 tree',
	'sortMethod'  => 'alpha',
	'sortMethods' => array('manual' => 1, 'alpha' => 2, 'natural' => 4, 'numeric' => 3),
));
