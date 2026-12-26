<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * #7448: the tree 'hgd' selector was split on ':' and its parts passed straight
 * to get_host_graph_list(), so 'hgd=gt' or 'hgd=dqi:5' handed null to a string
 * parameter and the tree content request died with an uncaught TypeError.
 */

namespace Cacti\Test\TreeHostGroupDataParse;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/html_tree.php', 'html_tree_parse_host_group_data', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/html_tree.php', 'html_tree_get_content', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/functions.php', 'parse_tree_node', __NAMESPACE__);

/* tree 1 is published, and branch 5 belongs to it */
const FIXTURE_BRANCH_TREES = [5 => 1];

function draw_tree_filter() : void {
}

function top_graph_header() : void {
}

function bottom_footer() : void {
}

function is_view_allowed(string $view) : bool {
	return true;
}

function is_tree_allowed(mixed $tree_id) : bool {
	return true;
}

function is_tree_item_allowed(mixed $node_id) : bool {
	return true;
}

function kill_session_var(string $name) : void {
}

function header(string $header) : void {
	$GLOBALS['tree_content']['headers'][] = $header;
}

function isrv(string $name) : bool {
	return array_key_exists($name, $GLOBALS['tree_content']['request']);
}

function ierv(string $name) : bool {
	return empty($GLOBALS['tree_content']['request'][$name]);
}

function grv(string $name) : mixed {
	return $GLOBALS['tree_content']['request'][$name] ?? '';
}

function gnrv(string $name) : mixed {
	return $GLOBALS['tree_content']['request'][$name] ?? '';
}

function srv(string $name, mixed $value) : void {
	$GLOBALS['tree_content']['request'][$name] = $value;
}

function sanitize_search_string(mixed $value) : string {
	return (string) $value;
}

function sanitize_uri(string $uri) : string {
	return $uri;
}

function read_user_setting(string $name, mixed $default = false) : mixed {
	return $default;
}

function get_current_graph_start() : int {
	return 0;
}

function get_current_graph_end() : int {
	return 0;
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	$GLOBALS['tree_content']['queries'][] = $params;

	if (str_contains($sql, 'FROM graph_tree_items')) {
		return FIXTURE_BRANCH_TREES[$params[0]] ?? false;
	}

	return $params[0] === 1 ? 1 : 0;
}

function grow_right_pane_tree(int $tree_id, int $node_id, string $hgdata) : void {
	$GLOBALS['tree_content']['grown'][] = [$tree_id, $node_id];
}

function tree_content_render(array $request) : array {
	$GLOBALS['tree_content'] = ['request' => $request, 'headers' => [], 'queries' => [], 'grown' => []];
	$_SESSION                = [];
	$_SERVER['REQUEST_URI']  = '/cacti/graph_view.php?action=tree_content';

	ob_start();

	try {
		html_tree_get_content();
	} finally {
		ob_end_clean();
	}

	return $GLOBALS['tree_content'];
}

test('well formed host grouping selectors are parsed', function () {
	expect(html_tree_parse_host_group_data('gt:5'))->toBe(['type' => 'gt', 'id' => 5, 'index' => ''])
		->and(html_tree_parse_host_group_data('dq:0'))->toBe(['type' => 'dq', 'id' => 0, 'index' => ''])
		->and(html_tree_parse_host_group_data('dqi:3:eth0'))->toBe(['type' => 'dqi', 'id' => 3, 'index' => 'eth0'])
		->and(html_tree_parse_host_group_data('dqi:3:'))->toBe(['type' => 'dqi', 'id' => 3, 'index' => ''])
		->and(html_tree_parse_host_group_data('dqi:3'))->toBe(['type' => 'dqi', 'id' => 3, 'index' => '']);
});

test('a data query index keeps its own colons', function (string $index) {
	expect(html_tree_parse_host_group_data('dqi:3:' . $index))->toBe(['type' => 'dqi', 'id' => 3, 'index' => $index]);
})->with(['2001:db8::1', '00:1a:2b:3c:4d:5e', '::']);

test('malformed host grouping selectors fall back to no grouping', function () {
	$none = ['type' => '', 'id' => 0, 'index' => ''];

	foreach (['', 'gt', 'gt:', 'gt:abc', 'gt:1x', 'gt:-1', 'dq', 'dq:abc', 'dqi', 'dqi:x:1', 'zz:5', null, ['gt:5'], 5] as $value) {
		expect(html_tree_parse_host_group_data($value))->toBe($none, var_export($value, true));
	}
});

test('the tree content paths parse hgd through the helper', function () {
	$source = file_get_contents(dirname(__DIR__, 3) . '/lib/html_tree.php');

	expect(substr_count($source, 'html_tree_parse_host_group_data('))->toBe(4)
		->and($source)->not->toContain('$host_group_data_array');
});

test('valid tree and branch nodes render their content pane', function () {
	expect(tree_content_render(['node' => 'tree_anchor-1', 'hgd' => ''])['grown'])->toBe([[1, 0]])
		->and(tree_content_render(['node' => 'tbranch-5', 'hgd' => ''])['grown'])->toBe([[1, 5]]);
});

test('malformed or missing node ids select no tree or branch', function (string $node) {
	$result = tree_content_render(['node' => $node, 'hgd' => '']);

	expect($result['grown'])->toBe([])
		->and($result['headers'])->toBe([])
		->and($result['queries'])->not->toContain([1])
		->and($result['queries'])->not->toContain([5]);
})->with([
	'tree_anchor-1x',
	'tbranch-5x',
	'tree_anchor-',
	'tbranch-',
	'tree_anchor',
	'tbranch',
	'tree_anchor- 1',
	'tbranch-+5',
]);
