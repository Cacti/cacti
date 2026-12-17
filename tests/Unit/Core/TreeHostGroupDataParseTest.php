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

test('well formed host grouping selectors are parsed', function () {
	expect(html_tree_parse_host_group_data('gt:5'))->toBe(['type' => 'gt', 'id' => 5, 'index' => ''])
		->and(html_tree_parse_host_group_data('dq:0'))->toBe(['type' => 'dq', 'id' => 0, 'index' => ''])
		->and(html_tree_parse_host_group_data('dqi:3:eth0'))->toBe(['type' => 'dqi', 'id' => 3, 'index' => 'eth0'])
		->and(html_tree_parse_host_group_data('dqi:3:'))->toBe(['type' => 'dqi', 'id' => 3, 'index' => ''])
		->and(html_tree_parse_host_group_data('dqi:3'))->toBe(['type' => 'dqi', 'id' => 3, 'index' => '']);
});

test('malformed host grouping selectors fall back to no grouping', function () {
	$none = ['type' => '', 'id' => 0, 'index' => ''];

	foreach (['', 'gt', 'gt:', 'gt:abc', 'gt:1x', 'gt:-1', 'dq', 'dq:abc', 'dqi', 'dqi:x:1', 'zz:5', null, ['gt:5'], 5] as $value) {
		expect(html_tree_parse_host_group_data($value))->toBe($none, var_export($value, true));
	}
});

test('the tree content paths parse hgd through the helper and cast node ids', function () {
	$source = file_get_contents(dirname(__DIR__, 3) . '/lib/html_tree.php');

	expect(substr_count($source, 'html_tree_parse_host_group_data('))->toBe(3)
		->and($source)->not->toContain('$host_group_data_array')
		->and($source)->toContain('$tree_id = (int) $node_part;')
		->and($source)->toContain('$node_id = (int) $node_part;');
});
