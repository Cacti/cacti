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
		array('graph_template_graph_id' => '0'), array('local_graph_id' => '77', 'graph_template_graph_id' => '0'))),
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

test('a child item is removed only from the parent it belongs to', function (string $page, string $handler, string $parent, string $key, string $table) {
	expect(template_live_row_probe($page, $handler, array($parent => '1', $key => '1'))['gone'])->toBe(array($table . ':1'))
		->and(template_live_row_probe($page, $handler, array($parent => '1', $key => '2'))['gone'])->toBe(array());
})->with(array(
	'cdef item'            => array('cdef.php', 'cdef_item_remove', 'cdef_id', 'id', 'cdef_items'),
	'vdef item'            => array('vdef.php', 'vdef_item_remove', 'vdef_id', 'id', 'vdef_items'),
	'automation snmp item' => array('automation_snmp.php', 'automation_snmp_item_remove', 'id', 'item_id', 'automation_snmp_items'),
));

test('a data source item is added only to a data source that exists', function () {
	expect(template_live_row_probe('data_sources.php', 'ds_rrd_add', array('id' => '11'))['created'])->toBe(array('data_template_rrd:11:0'));

	foreach (array('0', '77') as $missing) {
		$refused = template_live_row_probe('data_sources.php', 'ds_rrd_add', array('id' => $missing));

		expect($refused['created'])->toBe(array())
			->and($refused['messages'])->toHaveCount(1);
	}
});
