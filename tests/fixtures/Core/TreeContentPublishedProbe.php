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
 * Runs the unchanged tree content block of graph_view.php for one tree and
 * reports whether it redirected to permission_denied.php or rendered the tree.
 * The block exits on a denial, so each case runs in its own process.
 *
 *   php TreeContentPublishedProbe.php published|unpublished|forbidden|node|hidden_node
 */

namespace CactiTreeContentPublishedProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);
$case = $argv[1] ?? 'published';

$GLOBALS['fixture_case']      = $case;
$GLOBALS['fixture_allowed']   = $case !== 'forbidden';
$GLOBALS['fixture_published'] = $case === 'unpublished' ? 0 : 1;
$GLOBALS['fixture_headers']   = [];
$GLOBALS['fixture_rendered']  = [];

function is_tree_allowed($tree_id) {
	return $GLOBALS['fixture_allowed'];
}

function is_tree_item_allowed($item_id) {
	return $GLOBALS['fixture_case'] !== 'hidden_node';
}

function db_fetch_cell_prepared($sql, $params = []) {
	return $GLOBALS['fixture_published'];
}

function header($header) {
	$GLOBALS['fixture_headers'][] = $header;
}

function grow_right_pane_tree($tree_id, $leaf_id, $host_group_data) {
	$GLOBALS['fixture_rendered'][] = (int) $tree_id;
}

register_shutdown_function(static function () : void {
	print json_encode([
		'denied'   => in_array('Location: permission_denied.php', $GLOBALS['fixture_headers'], true),
		'rendered' => $GLOBALS['fixture_rendered'],
	], JSON_THROW_ON_ERROR) . "\n";
});

$block = "/case 'tree_content':.*?\\n(\\tif \\(\\\$tree_id > 0\\) \\{\\n.*?\\n\\t\\})\\n/ms";

\cacti_fixture_source_block($root . '/graph_view.php', __NAMESPACE__, $block, ['tree_id' => 7, 'node_id' => str_contains($case, 'node') ? 20 : 0, 'hgdata' => 0]);
