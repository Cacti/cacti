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

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/*
 * Templates and live graphs and data sources share their item tables, so each page
 * must only change the rows of the object that its request names.
 */

function template_live_row_probe(string $page, string $handler, array $request): array {
	return cacti_test_isolated_probe(
		dirname(__DIR__, 3) . '/fixtures/Core/TemplateLiveRowProbe.php',
		array($page, $handler, json_encode($request))
	);
}

$data_template = array('save_component_template' => '1', 'data_template_id' => '1', 'data_template_data_id' => '1', 'data_template_rrd_id' => '1',
	'template_name' => 'probe', 'name' => 'probe', 'data_input_id' => '1', 'data_source_type_id' => '1', 'data_source_profile_id' => '1',
	'rrd_maximum' => 'U', 'rrd_minimum' => '0', 'data_source_name' => 'probe');

$data_source = array('save_component_data_source' => '1', 'local_data_id' => '11', 'data_template_data_id' => '11', 'current_rrd' => '11',
	'local_data_template_data_id' => '0', 'data_template_id' => '0', '_data_template_id' => '0', 'host_id' => '1', '_host_id' => '1',
	'data_input_id' => '1', '_data_input_id' => '1', 'name' => 'probe', 'data_source_path' => '', 'data_source_profile_id' => '1',
	'rrd_step' => '300', 'rrd_heartbeat' => '600', 'data_source_type_id' => '1', 'rrd_maximum' => 'U', 'rrd_minimum' => '0',
	'data_source_name' => 'probe');

$graph_item = array('save_component_item' => '1', 'local_graph_id' => '11', 'graph_template_item_id' => '11', 'graph_template_id' => '1',
	'local_graph_template_item_id' => '1', 'sequence' => '1', 'graph_type_id' => '1', 'task_item_id' => '0', 'color_id' => '0', 'alpha' => 'FF',
	'cdef_id' => '0', 'vdef_id' => '0', 'consolidation_function_id' => '1', 'text_format' => '', 'value' => '', 'gprint_id' => '0');

$graph_template = array('save_component_template' => '1', 'graph_template_id' => '1', 'graph_template_graph_id' => '1', 'name' => 'probe', 'title' => 'probe');

$graph = array('save_component_graph' => '1', 'local_graph_id' => '11', 'graph_template_graph_id' => '11', 'graph_template_id' => '0', 'host_id' => '1', 'host_id_prev' => '1', 'title' => 'probe');

$rule_item = array('id' => '1', 'item_id' => '1', 'field' => 'h.description', 'sequence' => '1');

test('a remove or move handler only changes a row of the object it names', function (string $page, string $handler, string $owner, int $object, int $own, array $others, string $result) {
	$table = array('data_templates.php' => 'data_template_rrd', 'data_sources.php' => 'data_template_rrd', 'graph_templates_inputs.php' => 'graph_template_input')[$page] ?? 'graph_templates_item';
	$kept = template_live_row_probe($page, $handler, array('id' => $own, $owner => $object));

	expect($kept[$result])->toBe(array($result === 'moved' ? $own : $table . ':' . $own))
		->and($kept['messages'])->toBe(array());

	foreach ($others as $other) {
		$refused = template_live_row_probe($page, $handler, array('id' => $other, $owner => $object));

		expect($refused['gone'])->toBe(array())
			->and($refused['moved'])->toBe(array())
			->and($refused['messages'])->toHaveCount(1);
	}
})->with(array(
	'data template item remove'   => array('data_templates.php', 'template_rrd_remove', 'data_template_id', 1, 1, array(2, 11, 77), 'gone'),
	'data source item remove'     => array('data_sources.php', 'ds_rrd_remove', 'local_data_id', 11, 11, array(1, 12, 77), 'gone'),
	'graph template item remove'  => array('graph_templates_items.php', 'item_remove', 'graph_template_id', 1, 1, array(2, 11, 77), 'gone'),
	'graph template item up'      => array('graph_templates_items.php', 'item_moveup', 'graph_template_id', 1, 1, array(2, 11, 77), 'moved'),
	'graph template item down'    => array('graph_templates_items.php', 'item_movedown', 'graph_template_id', 1, 1, array(2, 11, 77), 'moved'),
	'graph template input remove' => array('graph_templates_inputs.php', 'input_remove', 'graph_template_id', 1, 1, array(2, 77), 'gone'),
	'graph item remove'           => array('graphs_items.php', 'item_remove', 'local_graph_id', 11, 11, array(1, 12, 77), 'gone'),
	'graph item up'               => array('graphs_items.php', 'item_moveup', 'local_graph_id', 11, 11, array(1, 12, 77), 'moved'),
	'graph item down'             => array('graphs_items.php', 'item_movedown', 'local_graph_id', 11, 11, array(1, 12, 77), 'moved'),
));

test('a save only overwrites the rows of the object it names', function (string $page, array $request, array $saved, array $mismatches, string $handler = 'form_save') {
	$kept = template_live_row_probe($page, $handler, $request);

	expect($kept['saved'])->toBe($saved);

	foreach ($mismatches as $mismatch) {
		$refused = template_live_row_probe($page, $handler, $mismatch + $request);

		expect($refused['saved'])->toBe(array())
			->and($refused['created'])->toBe(array())
			->and($refused['messages'])->toHaveCount(1);
	}
})->with(array(
	'data template' => array('data_templates.php', $data_template, array('data_template_data:1', 'data_template_rrd:1'), array(
		array('data_template_data_id' => '11'), array('data_template_rrd_id' => '11'), array('data_template_rrd_id' => '2'), array('data_template_id' => '0'),
		array('data_template_data_id' => '0'))),
	'data source'   => array('data_sources.php', $data_source, array('data_template_data:11', 'data_template_rrd:11'), array(
		array('data_template_data_id' => '1'), array('current_rrd' => '1'), array('current_rrd' => '12'), array('local_data_id' => '0'),
		array('data_template_data_id' => '0'), array('local_data_id' => '77', 'data_template_data_id' => '0', 'current_rrd' => '0'),
		array('local_data_id' => '0', 'data_template_data_id' => '0', 'current_rrd' => '0', '_data_template_id' => '1'), array('_data_template_id' => '1'))),
	'graph item'    => array('graphs_items.php', $graph_item, array('graph_templates_item:11'), array(
		array('graph_template_item_id' => '1'), array('graph_template_item_id' => '12'), array('local_graph_id' => '0'),
		array('local_graph_id' => '0', 'graph_template_item_id' => '0'), array('local_graph_id' => '77', 'graph_template_item_id' => '0'))),
	'graph template' => array('graph_templates.php', $graph_template, array('graph_templates_graph:1'), array(
		array('graph_template_graph_id' => '2'), array('graph_template_graph_id' => '11'), array('graph_template_graph_id' => '77'), array('graph_template_id' => '0'),
		array('graph_template_graph_id' => '0'))),
	'graph'          => array('graphs.php', $graph, array('graph_templates_graph:11'), array(
		array('graph_template_graph_id' => '1'), array('graph_template_graph_id' => '12'), array('graph_template_graph_id' => '77'), array('local_graph_id' => '0'),
		array('graph_template_graph_id' => '0'), array('local_graph_id' => '77', 'graph_template_graph_id' => '0'),
		array('graph_template_id' => '1', 'graph_template_id_prev' => '1'), array('local_graph_id' => '12', 'graph_template_graph_id' => '12', 'graph_template_id' => '2', 'graph_template_id_prev' => '2'))),
	'graph template input' => array('graph_templates_inputs.php', array('save_component_input' => '1', 'graph_template_input_id' => '1', 'graph_template_id' => '1', 'name' => 'probe', 'description' => '', 'column_name' => 'color_id', 'i_1' => 'on'),
		array('graph_template_input:1'), array(array('graph_template_input_id' => '2'), array('graph_template_input_id' => '77'), array('i_2' => 'on'), array('i_11' => 'on'))),
	'color template item' => array('color_templates_items.php', array('save_component_item' => '1', 'color_template_id' => '1', 'color_template_item_id' => '1', 'color_id' => '1', 'sequence' => '1'),
		array('color_template_items:1'), array(array('color_template_item_id' => '2'), array('color_template_item_id' => '77')), 'aggregate_color_item_form_save'),
	'data query graph template' => array('data_queries.php', array('save_component_snmp_query_item' => '1', 'id' => '1', 'snmp_query_id' => '1', 'graph_template_id' => '1', 'graph_template_id_prev' => '1'),
		array('snmp_query_graph:1'), array(array('id' => '2'), array('id' => '77'))),
	'graph rule item' => array('automation_graph_rules.php', array('save_component_automation_graph_rule_item' => '1') + $rule_item, array('automation_graph_rule_items:1'), array(
		array('item_id' => '2'), array('item_id' => '77')), 'save'),
	'graph rule match item' => array('automation_graph_rules.php', array('save_component_automation_match_item' => '1') + $rule_item, array('automation_match_rule_items:1'), array(
		array('item_id' => '2'), array('item_id' => '3'), array('item_id' => '77')), 'save'),
	'tree rule match item' => array('automation_tree_rules.php', array('save_component_automation_match_item' => '1', 'item_id' => '3') + $rule_item, array('automation_match_rule_items:3'), array(
		array('item_id' => '1'), array('item_id' => '2'), array('item_id' => '77')), 'automation_tree_rules_form_save'),
	'tree rule item' => array('automation_tree_rules.php', array('save_component_automation_tree_rule_item' => '1') + $rule_item, array('automation_tree_rule_items:1'), array(
		array('item_id' => '2'), array('item_id' => '77')), 'automation_tree_rules_form_save'),
));

test('a child row is only moved or removed through its own parent', function (string $page, string $handler, array $request, array $expected, array $mismatches) {
	$kept = template_live_row_probe($page, $handler, $request);

	expect(array_intersect_key($kept, array('moved' => 1, 'gone' => 1, 'messages' => 1)))->toEqual($expected + array('moved' => array(), 'gone' => array(), 'messages' => array()));

	foreach ($mismatches as $mismatch) {
		$refused = template_live_row_probe($page, $handler, $mismatch + $request);

		/* the color handlers leave an unknown item alone without a message */
		expect($refused['gone'])->toBe(array())
			->and($refused['moved'])->toBe(array())
			->and($refused['messages'])->toHaveCount(strpos($handler, 'aggregate_color_item_move') === 0 ? 0 : 1);
	}
})->with(function () {
	require_once dirname(__DIR__, 4) . '/include/global_constants.php';

	foreach (array(
		array('automation_graph_rules.php', 'automation_graph_rules_item', AUTOMATION_RULE_TYPE_GRAPH_ACTION, 'automation_graph_rule_items', 1, array(2, 77)),
		array('automation_graph_rules.php', 'automation_graph_rules_item', AUTOMATION_RULE_TYPE_GRAPH_MATCH, 'automation_match_rule_items', 1, array(2, 3, 77)),
		array('automation_tree_rules.php', 'automation_tree_rules_item', AUTOMATION_RULE_TYPE_TREE_ACTION, 'automation_tree_rule_items', 1, array(2, 77)),
		array('automation_tree_rules.php', 'automation_tree_rules_item', AUTOMATION_RULE_TYPE_TREE_MATCH, 'automation_match_rule_items', 3, array(1, 2, 77))
	) as list($page, $handler, $rule_type, $table, $own, $others)) {
		$request    = array('id' => 1, 'item_id' => $own, 'rule_type' => $rule_type);
		$mismatches = array_map(function ($id) { return array('item_id' => $id); }, $others);

		yield "$page $table down"   => array($page, $handler . '_movedown', $request, array('moved' => array($own)), $mismatches);
		yield "$page $table up"     => array($page, $handler . '_moveup', $request, array('moved' => array($own)), $mismatches);
		yield "$page $table remove" => array($page, $handler . '_remove', $request, array('gone' => array("$table:$own")), $mismatches);
	}

	foreach (array('gsv' => 'snmp_query_graph_sv', 'dssv' => 'snmp_query_graph_rrd_sv') as $type => $table) {
		$request    = array('id' => 1, 'snmp_query_graph_id' => 1, 'snmp_query_id' => 1, 'data_template_id' => 1, 'field_name' => 'title');
		$mismatches = array(array('id' => 2), array('id' => 77));

		yield "$table down"   => array('data_queries.php', "data_query_item_movedown_$type", $request, array('moved' => array(1)), $mismatches);
		yield "$table up"     => array('data_queries.php', "data_query_item_moveup_$type", $request, array('moved' => array(1)), $mismatches);
		yield "$table remove" => array('data_queries.php', "data_query_item_remove_$type", $request, array('gone' => array("$table:1")), $mismatches);
	}

	foreach (array(
		array('cdef.php', 'item_movedown', 'item_moveup', 'cdef_item_remove', 'cdef_item_dnd', 'cdef_item', 'cdef_items', 'cdef_id', 'id'),
		array('vdef.php', 'item_movedown', 'item_moveup', 'vdef_item_remove', 'vdef_item_dnd', 'vdef_item', 'vdef_items', 'vdef_id', 'id'),
		array('automation_snmp.php', 'automation_snmp_item_movedown', 'automation_snmp_item_moveup', 'automation_snmp_item_remove', 'automation_snmp_item_dnd', 'snmp_item', 'automation_snmp_items', 'id', 'item_id')
	) as list($page, $down, $up, $remove, $order, $list, $table, $parent, $key)) {
		$request    = array($parent => 1, $key => 1);
		$mismatches = array(array($key => 2), array($key => 77));

		yield "$table down"   => array($page, $down, $request, array('moved' => array(1)), $mismatches);
		yield "$table up"     => array($page, $up, $request, array('moved' => array(1)), $mismatches);
		yield "$table remove" => array($page, $remove, $request, array('gone' => array("$table:1")), $mismatches);

		/* the rows of another parent in the new order keep their place */
		yield "$table order"  => array($page, $order, array('id' => 1, $list => array('line2', 'line1')), array('moved' => array(1)), array());
	}

	yield 'data source profile rra remove' => array('data_source_profiles.php', 'profile_item_remove', array('id' => 1, 'profile_id' => 1), array('gone' => array('data_source_profiles_rra:1')), array(array('id' => 2), array('id' => 77)));
	yield 'data input field remove'        => array('data_input.php', 'field_remove', array('id' => 1, 'data_input_id' => 1), array('gone' => array('data_input_fields:1')), array(array('id' => 2), array('id' => 77)));
	yield 'data query graph template remove' => array('data_queries.php', 'data_query_item_remove', array('id' => 1, 'snmp_query_id' => 1),
		array('gone' => array('snmp_query_graph:1', 'snmp_query_graph_sv:1', 'snmp_query_graph_rrd_sv:1')), array(array('id' => 2), array('id' => 77)));
	yield 'color template item down'   => array('color_templates_items.php', 'aggregate_color_item_movedown', array('color_template_id' => 1, 'color_template_item_id' => 1), array('moved' => array(1, 3)),
		array(array('color_template_item_id' => 2), array('color_template_item_id' => 77)));
	yield 'color template item up'     => array('color_templates_items.php', 'aggregate_color_item_moveup', array('color_template_id' => 1, 'color_template_item_id' => 3), array('moved' => array(3, 1)),
		array(array('color_template_item_id' => 2), array('color_template_item_id' => 77)));
	yield 'color template item order'  => array('color_templates_items.php', 'color_templates_item_dnd', array('id' => 1, 'color_item' => array('line2', 'line1')), array('moved' => array(1)), array());
	yield 'color template item remove' => array('color_templates_items.php', 'aggregate_color_item_remove', array('id' => 1, 'color_id' => 1), array('gone' => array('color_template_items:1')),
		array(array('color_id' => 2), array('color_id' => 77)));
});

test('new objects and templated data sources still save', function () use ($data_template, $data_source, $graph_item) {
	$new_template = template_live_row_probe('data_templates.php', 'form_save', array('data_template_id' => '0', 'data_template_data_id' => '0', 'data_template_rrd_id' => '0') + $data_template);
	$new_source   = template_live_row_probe('data_sources.php', 'form_save', array('local_data_id' => '0', 'data_template_data_id' => '0', 'current_rrd' => '0') + $data_source);
	$new_item     = template_live_row_probe('graphs_items.php', 'form_save', array('graph_template_item_id' => '0') + $graph_item);

	/* the graph, not the form, names the template of a new item */
	$adopted = template_live_row_probe('graphs_items.php', 'form_save', array('local_graph_id' => '12', 'graph_template_item_id' => '0', 'graph_template_id' => '2') + $graph_item);

	/* a templated data source saves every item it has and does not use current_rrd */
	$templated = template_live_row_probe('data_sources.php', 'form_save', array('local_data_id' => '12', 'data_template_data_id' => '12', 'data_template_id' => '1', '_data_template_id' => '1', 'current_rrd' => '77', 'rrd_maximum_12' => 'U',
		'rrd_minimum_12' => '0', 'rrd_heartbeat_12' => '600', 'data_source_type_id_12' => '1', 'data_source_name_12' => 'probe') + $data_source);

	expect($new_template['messages'])->toBe(array(1, 1, 1))
		->and($new_source['messages'])->toBe(array(1, 1))
		->and($new_item['messages'])->toBe(array(1))
		->and($adopted['messages'])->toBe(array(1))
		->and($adopted['created'])->toBe(array('graph_templates_item:12:1'))
		->and($templated['saved'])->toBe(array('data_template_data:12', 'data_template_rrd:12'))
		->and($templated['messages'])->toBe(array(1, 1));
});

test('a new graph, graph template or child item still saves', function (string $page, string $handler, array $request, array $messages) {
	expect(template_live_row_probe($page, $handler, $request)['messages'])->toBe($messages);
})->with(array(
	'graph template'            => array('graph_templates.php', 'form_save', array('graph_template_id' => '0', 'graph_template_graph_id' => '0') + $graph_template, array(1, 1)),
	'graph'                     => array('graphs.php', 'form_save', array('local_graph_id' => '0', 'graph_template_graph_id' => '0') + $graph, array(1)),
	'graph of a data query'     => array('graphs.php', 'form_save', array('local_graph_id' => '12', 'graph_template_graph_id' => '12', 'graph_template_id' => '1_5', 'graph_template_id_prev' => '1_5') + $graph, array(1)),
	'graph template input'      => array('graph_templates_inputs.php', 'form_save', array('save_component_input' => '1', 'graph_template_input_id' => '0', 'graph_template_id' => '1', 'name' => 'probe', 'description' => '', 'column_name' => 'color_id', 'i_1' => 'on'), array(1)),
	'color template item'       => array('color_templates_items.php', 'aggregate_color_item_form_save', array('save_component_item' => '1', 'color_template_id' => '1', 'color_template_item_id' => '0', 'color_id' => '1', 'sequence' => '1'), array(1)),
	'data query graph template' => array('data_queries.php', 'form_save', array('save_component_snmp_query_item' => '1', 'id' => '0', 'snmp_query_id' => '1', 'graph_template_id' => '1', 'graph_template_id_prev' => '1'), array(1)),
	'graph rule item'           => array('automation_graph_rules.php', 'save', array('save_component_automation_graph_rule_item' => '1', 'item_id' => '0') + $rule_item, array(1)),
	'graph rule match item'     => array('automation_graph_rules.php', 'save', array('save_component_automation_match_item' => '1', 'item_id' => '0') + $rule_item, array(1)),
	'tree rule match item'      => array('automation_tree_rules.php', 'automation_tree_rules_form_save', array('save_component_automation_match_item' => '1', 'item_id' => '0') + $rule_item, array(1)),
	'tree rule item'            => array('automation_tree_rules.php', 'automation_tree_rules_form_save', array('save_component_automation_tree_rule_item' => '1', 'item_id' => '0') + $rule_item, array(1)),
));

$snmp_item = array('save_component_automation_snmp_item' => '1', 'id' => '1', 'item_id' => '1', 'sequence' => '1', 'snmp_version' => '2', 'snmp_auth_protocol' => '', 'snmp_priv_protocol' => '');

$child_items = array(
	'cdef item'               => array('cdef.php', 'form_save', array('save_component_item' => '1', 'id' => '1', 'cdef_id' => '1', 'type' => '1', 'value' => '1'), 'cdef_items', 'id'),
	'vdef item'               => array('vdef.php', 'vdef_form_save', array('save_component_item' => '1', 'id' => '1', 'vdef_id' => '1', 'type' => '1', 'value' => '1'), 'vdef_items', 'id'),
	'data source profile rra' => array('data_source_profiles.php', 'form_save', array('save_component_rra' => '1', 'id' => '1', 'profile_id' => '1', 'steps' => '1', 'rows' => '10', 'timespan' => '60'), 'data_source_profiles_rra', 'id'),
	'automation snmp item'    => array('automation_snmp.php', 'form_automation_snmp_save', $snmp_item, 'automation_snmp_items', 'item_id'),
	'data input field'        => array('data_input.php', 'form_save', array('save_component_field' => '1', 'id' => '1', 'data_input_id' => '1', 'input_output' => 'out', 'data_name' => 'probe', 'sequence' => '1'), 'data_input_fields', 'id'),
);

test('a child item is saved only for the parent it belongs to', function (string $page, string $handler, array $request, string $table, string $key) {
	expect(template_live_row_probe($page, $handler, $request)['saved'])->toBe(array($table . ':1'));

	foreach (array('2', '77') as $other) {
		$refused = template_live_row_probe($page, $handler, array($key => $other) + $request);

		expect($refused['saved'])->toBe(array())
			->and($refused['messages'])->toHaveCount(1);
	}

	$new = template_live_row_probe($page, $handler, array($key => '0') + $request);

	expect($new['saved'])->toBe(array())
		->and($new['messages'])->toBe(array(1));
})->with($child_items);

test('a data source item is added only to a data source that exists', function () {
	expect(template_live_row_probe('data_sources.php', 'ds_rrd_add', array('id' => '11'))['created'])->toBe(array('data_template_rrd:11:0'));

	foreach (array('0', '77') as $missing) {
		$refused = template_live_row_probe('data_sources.php', 'ds_rrd_add', array('id' => $missing));

		expect($refused['created'])->toBe(array())
			->and($refused['messages'])->toHaveCount(1);
	}
});
