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
 * Runs the unchanged api_tree_create_node() or api_tree_copy_node() against
 * an SQLite graph tree, tree 1: A(1) > B(2) > C(3), D(4) at the root, and
 * tree 2: E(10), with device 5. Prints the items added, the HTTP status and
 * the response body. A third element of true makes the item save fail.
 *
 *   php TreeParentProbe.php '["create", "tbranch:4"]'
 *   php TreeParentProbe.php '["create", "tbranch:4", true]'
 */

namespace CactiTreeParentProbe;

use TreeSqliteFixture;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require dirname(__DIR__, 2) . '/Helpers/TreeSqliteFixture.php';

$root = dirname(__DIR__, 3);

require $root . '/include/global_constants.php';

TreeSqliteFixture::install(__NAMESPACE__);

foreach (array('api_tree_create_node', 'api_tree_copy_node', 'api_tree_parent_allowed', 'api_tree_branch_exists', 'api_tree_parse_node_data',
	'api_tree_sort_branch', 'api_tree_sort_rows', 'api_tree_sort_inheriting_children', 'api_tree_get_branch_ordering', 'api_tree_item_save',
	'api_tree_object_exists') as $function) {
	\cacti_fixture_source_function($root . '/lib/api_tree.php', $function, __NAMESPACE__);
}

$GLOBALS['tree_parent_status'] = 0;

function form_input_validate($value, $field, $regex, $allow_nulls, $custom_message = 3) {
	return $value;
}

function is_error_message() {
	return false;
}

function raise_message($id, $message = '', $level = 0) {
}

function input_validate_input_number($value, $name = '') {
	if (!is_numeric($value) && $value != '') {
		throw new \RuntimeException("invalid $name");
	}
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') {
	return true;
}

function set_config_option($name, $value, $remote = false) {
}

function __($text, ...$args) {
	return $text;
}

function header($header, $replace = true, $code = 0) {
}

function http_response_code($code = 0) {
	$GLOBALS['tree_parent_status'] = $code;

	return true;
}

function cacti_sizeof($value) {
	return is_array($value) || $value instanceof \Countable ? count($value) : 0;
}

function is_device_allowed($device_id, $user_id = 0) {
	return false;
}

function is_graph_allowed($local_graph_id, $user_id = 0) {
	return false;
}

function get_allowed_sites(...$args) {
	return array();
}

function cacti_count($value) {
	return cacti_sizeof($value);
}

function sql_save($save, $table) {
	if ($GLOBALS['tree_parent_save_fails']) {
		return false;
	}

	TreeSqliteFixture::items(array(array_intersect_key($save, array_flip(array('parent', 'position', 'graph_tree_id', 'local_graph_id', 'host_id', 'site_id', 'title')))));

	return (int) TreeSqliteFixture::$pdo->lastInsertId();
}

[$action, $parent, $fails, $tree, $node] = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR) + array(2 => false, 3 => 1, 4 => 'thost:5');

$GLOBALS['tree_parent_save_fails'] = $fails;

TreeSqliteFixture::reset(5000);
TreeSqliteFixture::$pdo->exec("INSERT INTO graph_tree (id, name, sort_type) VALUES (1, 'one', 1), (2, 'two', 1)");
TreeSqliteFixture::$pdo->exec("INSERT INTO host (id, description) VALUES (5, 'a device')");
/* graph 7 and site 2 exist as well, none of them viewable by the user: a Trees user may still place them */
TreeSqliteFixture::$pdo->exec("CREATE TABLE graph_local (id INTEGER PRIMARY KEY)");
TreeSqliteFixture::$pdo->exec("INSERT INTO graph_local (id) VALUES (7)");
TreeSqliteFixture::$pdo->exec("INSERT INTO sites (id, name) VALUES (2, 'a site')");
TreeSqliteFixture::items(array(
	array('id' => 1, 'parent' => 0, 'position' => 1, 'graph_tree_id' => 1, 'title' => 'A'),
	array('id' => 2, 'parent' => 1, 'position' => 1, 'graph_tree_id' => 1, 'title' => 'B'),
	array('id' => 3, 'parent' => 2, 'position' => 1, 'graph_tree_id' => 1, 'title' => 'C'),
	array('id' => 4, 'parent' => 0, 'position' => 2, 'graph_tree_id' => 1, 'title' => 'D'),
	array('id' => 10, 'parent' => 0, 'position' => 1, 'graph_tree_id' => 2, 'title' => 'E'),
	/* left behind by tree 3, which was deleted */
	array('id' => 20, 'parent' => 0, 'position' => 1, 'graph_tree_id' => 3, 'title' => 'F'),
	/* a device, a graph and a site leaf below D, which show no stored children */
	array('id' => 30, 'parent' => 4, 'position' => 1, 'graph_tree_id' => 1, 'title' => '', 'host_id' => 7),
	array('id' => 31, 'parent' => 4, 'position' => 2, 'graph_tree_id' => 1, 'title' => '', 'local_graph_id' => 9),
	array('id' => 32, 'parent' => 4, 'position' => 3, 'graph_tree_id' => 1, 'title' => '', 'site_id' => 2),
));

$before = TreeSqliteFixture::parents();

ob_start();

if ($action === 'create') {
	api_tree_create_node(1, $parent, 0, 'N');
} elseif ($action === 'item_save') {
	/* the Place on a Tree action of the device list */
	api_tree_item_save(0, $tree, TREE_ITEM_TYPE_HOST, $parent, '', 0, 5, 0, 1, 1, false);
} else {
	api_tree_copy_node(1, $node, $parent, 0);
}

$output = ob_get_clean();

print json_encode(array('added' => array_values(array_diff_key(TreeSqliteFixture::parents(), $before)), 'status' => $GLOBALS['tree_parent_status'], 'output' => $output));
