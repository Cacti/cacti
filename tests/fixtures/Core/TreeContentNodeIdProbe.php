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
 * Runs the unchanged node parsing and permission block of the tree content
 * case of graph_view.php for one node request value, and reports whether it
 * redirected to permission_denied.php, which items it checked and what it
 * rendered. Tree 7 holds branch 20, which the user may see, and branch 21,
 * which the tree navigation hides. The branch lookup reads its id the way
 * MySQL casts a string, so a loosely parsed id reaches the stored item.
 * The block exits on a denial, so each case runs in its own process.
 *
 *   php TreeContentNodeIdProbe.php <node>
 */

namespace CactiTreeContentNodeIdProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

$GLOBALS['fixture_node']     = $argv[1] ?? '';
$GLOBALS['fixture_headers']  = [];
$GLOBALS['fixture_checked']  = [];
$GLOBALS['fixture_rendered'] = [];

function isset_request_var($name) {
	return $name === 'node';
}

function get_nfilter_request_var($name, $default = '') {
	return $name === 'node' ? $GLOBALS['fixture_node'] : $default;
}

/* sanitize_search_string() counts its replacement table with cacti_count() */
function cacti_count($array) {
	return count($array);
}

function is_tree_allowed($tree_id) {
	return true;
}

function is_tree_item_allowed($item_id) {
	$GLOBALS['fixture_checked'][] = $item_id;

	return (int) $item_id === 20;
}

function db_fetch_cell_prepared($sql, $params = []) {
	if (strpos($sql, 'graph_tree_items') !== false) {
		return in_array((int) ltrim((string) $params[0]), [20, 21], true) ? 7 : 0;
	}

	/* the published tree count */
	return 1;
}

function header($header) {
	$GLOBALS['fixture_headers'][] = $header;
}

function grow_right_pane_tree($tree_id, $leaf_id, $host_group_data) {
	$GLOBALS['fixture_rendered'][] = [$tree_id, $leaf_id];
}

register_shutdown_function(static function () : void {
	print json_encode([
		'denied'   => in_array('Location: permission_denied.php', $GLOBALS['fixture_headers'], true),
		'checked'  => $GLOBALS['fixture_checked'],
		'rendered' => $GLOBALS['fixture_rendered'],
	], JSON_THROW_ON_ERROR) . "\n";
});

\cacti_fixture_source_function($root . '/lib/functions.php', 'sanitize_search_string', __NAMESPACE__);
\cacti_fixture_source_function($root . '/graph_view.php', 'graph_view_tree_content_node', __NAMESPACE__);

$block = "/case 'tree_content':.*?\\n(\\tif \\(isset_request_var\\('node'\\)\\) \\{\\n.*?\\n\\tif \\(\\\$tree_id > 0\\) \\{\\n.*?\\n\\t\\})\\n/ms";

\cacti_fixture_source_block($root . '/graph_view.php', __NAMESPACE__, $block, ['tree_id' => 0, 'node_id' => 0, 'hgdata' => 0]);
