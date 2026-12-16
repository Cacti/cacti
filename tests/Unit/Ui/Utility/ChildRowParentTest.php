<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/*
 * Rule items, color template items, data query graphs and suggested values, CDEF and VDEF
 * items, profile RRAs, SNMP option items and data input fields name both their own row and their parent, so a handler must only
 * change a row of that parent.
 */

function child_row_probe(string $page, string $handler, array $request) : array {
	return cacti_test_isolated_probe(
		dirname(__DIR__, 3) . '/fixtures/Core/TemplateLiveRowProbe.php',
		[$page, $handler, json_encode($request)]
	);
}

$rule_item = ['id' => '1', 'item_id' => '1', 'field' => 'h.description', 'sequence' => '1'];

test('a save only overwrites a child row of the parent it names', function (string $page, array $request, array $saved, array $mismatches) {
	expect(child_row_probe($page, 'form_save', $request)['saved'])->toBe($saved);

	foreach ($mismatches as $mismatch) {
		$refused = child_row_probe($page, 'form_save', $mismatch + $request);

		expect($refused['saved'])->toBe([])
			->and($refused['messages'])->toHaveCount(1);
	}
})->with([
	'color template item' => ['color_templates.php', ['save_component_item' => '1', 'color_template_id' => '1', 'color_template_item_id' => '1', 'color_id' => '1', 'sequence' => '1'],
		['color_template_items:1'], [['color_template_item_id'                 => '2'], ['color_template_item_id' => '77']]],
	'data query graph template' => ['data_queries.php', ['save_component_snmp_query_item' => '1', 'id' => '1', 'snmp_query_id' => '1', 'graph_template_id' => '1', 'graph_template_id_prev' => '1'],
		['snmp_query_graph:1'], [['id'                                                       => '2'], ['id' => '77']]],
	'graph rule item' => ['automation_graph_rules.php', ['save_component_automation_graph_rule_item' => '1'] + $rule_item, ['automation_graph_rule_items:1'], [
		['item_id' => '2'], ['item_id' => '77']]],
	'graph rule match item' => ['automation_graph_rules.php', ['save_component_automation_match_item' => '1'] + $rule_item, ['automation_match_rule_items:1'], [
		['item_id' => '2'], ['item_id' => '3'], ['item_id' => '77']]],
	'tree rule match item' => ['automation_tree_rules.php', ['save_component_automation_match_item' => '1', 'item_id' => '3'] + $rule_item, ['automation_match_rule_items:3'], [
		['item_id' => '1'], ['item_id' => '2'], ['item_id' => '77']]],
	'tree rule item' => ['automation_tree_rules.php', ['save_component_automation_tree_rule_item' => '1'] + $rule_item, ['automation_tree_rule_items:1'], [
		['item_id' => '2'], ['item_id' => '77']]],
]);

test('a new child row still saves', function (string $page, array $request) {
	expect(child_row_probe($page, 'form_save', $request)['messages'])->toBe([1]);
})->with([
	'color template item'       => ['color_templates.php', ['save_component_item' => '1', 'color_template_id' => '1', 'color_template_item_id' => '0', 'color_id' => '1', 'sequence' => '1']],
	'data query graph template' => ['data_queries.php', ['save_component_snmp_query_item' => '1', 'id' => '0', 'snmp_query_id' => '1', 'graph_template_id' => '1', 'graph_template_id_prev' => '1']],
	'graph rule item'           => ['automation_graph_rules.php', ['save_component_automation_graph_rule_item' => '1', 'item_id' => '0'] + $rule_item],
	'graph rule match item'     => ['automation_graph_rules.php', ['save_component_automation_match_item' => '1', 'item_id' => '0'] + $rule_item],
	'tree rule match item'      => ['automation_tree_rules.php', ['save_component_automation_match_item' => '1', 'item_id' => '0'] + $rule_item],
	'tree rule item'            => ['automation_tree_rules.php', ['save_component_automation_tree_rule_item' => '1', 'item_id' => '0'] + $rule_item],
]);

$snmp_item = ['save_component_automation_snmp_item' => '1', 'id' => '1', 'item_id' => '1', 'sequence' => '1', 'snmp_version' => '2', 'snmp_auth_protocol' => '', 'snmp_priv_protocol' => ''];

$child_items = [
	'cdef item'               => ['cdef.php', 'form_save', ['save_component_item' => '1', 'id' => '1', 'cdef_id' => '1', 'type' => '1', 'value' => '1'], 'cdef_items', 'id'],
	'vdef item'               => ['vdef.php', 'vdef_form_save', ['save_component_item' => '1', 'id' => '1', 'vdef_id' => '1', 'type' => '1', 'value' => '1'], 'vdef_items', 'id'],
	'data source profile rra' => ['data_source_profiles.php', 'form_save', ['save_component_rra' => '1', 'id' => '1', 'profile_id' => '1', 'steps' => '1', 'rows' => '10', 'timespan' => '60'], 'data_source_profiles_rra', 'id'],
	'automation snmp item'    => ['automation_snmp.php', 'form_save', $snmp_item, 'automation_snmp_items', 'item_id'],
	'data input field'        => ['data_input.php', 'form_save', ['save_component_field' => '1', 'id' => '1', 'data_input_id' => '1', 'input_output' => 'out', 'data_name' => 'probe', 'sequence' => '1'], 'data_input_fields', 'id'],
];

test('a child item is saved only for the parent it belongs to', function (string $page, string $handler, array $request, string $table, string $key) {
	expect(child_row_probe($page, $handler, $request)['saved'])->toBe([$table . ':1']);

	foreach (['2', '77'] as $other) {
		$refused = child_row_probe($page, $handler, [$key => $other] + $request);

		expect($refused['saved'])->toBe([])
			->and($refused['messages'])->toHaveCount(1);
	}

	$new = child_row_probe($page, $handler, [$key => '0'] + $request);

	expect($new['saved'])->toBe([])
		->and($new['messages'])->toBe([1]);
})->with($child_items);

test('a child row is only moved, ordered or removed through its own parent', function (string $page, string $handler, array $request, array $expected, array $mismatches) {
	$kept = child_row_probe($page, $handler, $request);

	expect(array_intersect_key($kept, ['moved' => 1, 'gone' => 1, 'messages' => 1]))->toEqual($expected + ['moved' => [], 'gone' => [], 'messages' => []]);

	foreach ($mismatches as $mismatch) {
		$refused = child_row_probe($page, $handler, $mismatch + $request);

		// the color handlers leave an unknown item alone without a message
		expect($refused['gone'])->toBe([])
			->and($refused['moved'])->toBe([])
			->and($refused['messages'])->toHaveCount(str_starts_with($handler, 'color_item_move') ? 0 : 1);
	}
})->with(function () {
	require_once dirname(__DIR__, 4) . '/include/global_constants.php';

	foreach ([
		['automation_graph_rules.php', 'automation_graph_rules_item', AUTOMATION_RULE_TYPE_GRAPH_ACTION, 'automation_graph_rule_items', 1, [2, 77]],
		['automation_graph_rules.php', 'automation_graph_rules_item', AUTOMATION_RULE_TYPE_GRAPH_MATCH, 'automation_match_rule_items', 1, [2, 3, 77]],
		['automation_tree_rules.php', 'automation_tree_rules_item', AUTOMATION_RULE_TYPE_TREE_ACTION, 'automation_tree_rule_items', 1, [2, 77]],
		['automation_tree_rules.php', 'automation_tree_rules_item', AUTOMATION_RULE_TYPE_TREE_MATCH, 'automation_match_rule_items', 3, [1, 2, 77]],
	] as [$page, $handler, $rule_type, $table, $own, $others]) {
		$request    = ['id' => 1, 'item_id' => $own, 'rule_type' => $rule_type];
		$mismatches = array_map(static fn (int $id) : array => ['item_id' => $id], $others);

		yield "$page $table down"   => [$page, $handler . '_movedown', $request, ['moved' => [$own]], $mismatches];

		yield "$page $table up"     => [$page, $handler . '_moveup', $request, ['moved' => [$own]], $mismatches];

		yield "$page $table remove" => [$page, $handler . '_remove', $request, ['gone' => ["$table:$own"]], $mismatches];
	}

	$others = [['id' => 2], ['id' => 77]];

	foreach (['gsv' => 'snmp_query_graph_sv', 'dssv' => 'snmp_query_graph_rrd_sv'] as $type => $table) {
		$request = ['id' => 1, 'snmp_query_graph_id' => 1, 'snmp_query_id' => 1, 'data_template_id' => 1, 'field_name' => 'title'];

		yield "$table down"   => ['data_queries.php', "data_query_item_movedown_$type", $request, ['moved' => [1]], $others];

		yield "$table up"     => ['data_queries.php', "data_query_item_moveup_$type", $request, ['moved' => [1]], $others];

		yield "$table remove" => ['data_queries.php', "data_query_item_remove_$type", $request, ['gone' => ["$table:1"]], $others];
	}

	foreach ([
		['cdef.php', '', 'cdef_item', 'cdef_item', 'cdef_items', 'cdef_id', 'id'],
		['vdef.php', '', 'vdef_item', 'vdef_item', 'vdef_items', 'vdef_id', 'id'],
		['automation_snmp.php', 'automation_snmp_', 'automation_snmp_item', 'snmp_item', 'automation_snmp_items', 'id', 'item_id'],
	] as [$page, $move, $handler, $list, $table, $parent, $key]) {
		$request    = [$parent => 1, $key => 1];
		$mismatches = [[$key => 2], [$key => 77]];

		yield "$table down"   => [$page, $move . 'item_movedown', $request, ['moved' => [1]], $mismatches];

		yield "$table up"     => [$page, $move . 'item_moveup', $request, ['moved' => [1]], $mismatches];

		yield "$table remove" => [$page, $handler . '_remove', $request, ['gone' => ["$table:1"]], $mismatches];

		// the rows of another parent in the new order keep their place
		yield "$table order"  => [$page, $handler . '_dnd', ['id' => 1, $list => ['line2', 'line1']], ['moved' => [1]], []];
	}

	yield 'data source profile rra remove'   => ['data_source_profiles.php', 'profile_item_remove', ['id' => 1, 'profile_id' => 1], ['gone' => ['data_source_profiles_rra:1']], $others];

	yield 'data input field remove'          => ['data_input.php', 'field_remove', ['id' => 1, 'data_input_id' => 1], ['gone' => ['data_input_fields:1']], $others];

	yield 'data query graph template remove' => ['data_queries.php', 'data_query_item_remove', ['id' => 1, 'snmp_query_id' => 1],
		['gone' => ['snmp_query_graph:1', 'snmp_query_graph_sv:1', 'snmp_query_graph_rrd_sv:1']], $others];

	yield 'color template item down'   => ['color_templates.php', 'color_item_movedown', ['color_template_id' => 1, 'color_template_item_id' => 1], ['moved' => [1, 3]],
		[['color_template_item_id' => 2], ['color_template_item_id' => 77]]];

	yield 'color template item up'     => ['color_templates.php', 'color_item_moveup', ['color_template_id' => 1, 'color_template_item_id' => 3], ['moved' => [3, 1]],
		[['color_template_item_id' => 2], ['color_template_item_id' => 77]]];

	yield 'color template item order'  => ['color_templates.php', 'color_templates_item_dnd', ['id' => 1, 'color_item' => ['line2', 'line1']], ['moved' => [1]], []];

	yield 'color template item remove' => ['color_templates.php', 'color_item_remove', ['id' => 1, 'color_id' => 1], ['gone' => ['color_template_items:1']],
		[['color_id' => 2], ['color_id' => 77]]];
});

test('a data source item is added only to a data source that exists', function () {
	expect(child_row_probe('data_sources.php', 'ds_rrd_add', ['id' => '11'])['created'])->toBe(['data_template_rrd:11:0']);

	foreach (['0', '77'] as $missing) {
		$refused = child_row_probe('data_sources.php', 'ds_rrd_add', ['id' => $missing]);

		expect($refused['created'])->toBe([])
			->and($refused['messages'])->toHaveCount(1);
	}
});

test('an SNMP option item with an input error opens the same item again', function () use ($snmp_item) {
	$result = child_row_probe('automation_snmp.php', 'form_save', ['id' => '2', 'item_id' => '2', 'probe_input_error' => '1'] + $snmp_item);

	expect($result['saved'])->toBe([])
		->and($result['redirect'])->toBe('automation_snmp.php?action=item_edit&id=2&item_id=2');

	$result = child_row_probe('automation_snmp.php', 'form_save', ['item_id' => '0', 'probe_input_error' => '1'] + $snmp_item);

	expect($result['redirect'])->toBe('automation_snmp.php?action=item_edit&id=1&item_id=0');
});
