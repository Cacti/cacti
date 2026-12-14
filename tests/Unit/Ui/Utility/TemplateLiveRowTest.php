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

test('a remove or move handler only changes a row of the object it names', function (string $page, string $handler, string $owner, int $object, int $own, array $others, string $result) {
	$kept = template_live_row_probe($page, $handler, array('id' => $own, $owner => $object));

	expect($kept[$result])->toBe(array($result === 'moved' ? $own : ($page === 'data_templates.php' || $page === 'data_sources.php' ? 'data_template_rrd:' : 'graph_templates_item:') . $own))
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
	'graph item remove'           => array('graphs_items.php', 'item_remove', 'local_graph_id', 11, 11, array(1, 12, 77), 'gone'),
	'graph item up'               => array('graphs_items.php', 'item_moveup', 'local_graph_id', 11, 11, array(1, 12, 77), 'moved'),
	'graph item down'             => array('graphs_items.php', 'item_movedown', 'local_graph_id', 11, 11, array(1, 12, 77), 'moved'),
));

test('a save only overwrites the rows of the object it names', function (string $page, array $request, array $saved, array $mismatches) {
	$kept = template_live_row_probe($page, 'form_save', $request);

	expect($kept['saved'])->toBe($saved);

	foreach ($mismatches as $mismatch) {
		$refused = template_live_row_probe($page, 'form_save', $mismatch + $request);

		expect($refused['saved'])->toBe(array())
			->and($refused['messages'])->toHaveCount(1);
	}
})->with(array(
	'data template' => array('data_templates.php', $data_template, array('data_template_data:1', 'data_template_rrd:1'), array(
		array('data_template_data_id' => '11'), array('data_template_rrd_id' => '11'), array('data_template_rrd_id' => '2'), array('data_template_id' => '0'))),
	'data source'   => array('data_sources.php', $data_source, array('data_template_data:11', 'data_template_rrd:11'), array(
		array('data_template_data_id' => '1'), array('current_rrd' => '1'), array('current_rrd' => '12'), array('local_data_id' => '0'))),
	'graph item'    => array('graphs_items.php', $graph_item, array('graph_templates_item:11'), array(
		array('graph_template_item_id' => '1'), array('graph_template_item_id' => '12'), array('local_graph_id' => '0'))),
));

test('new objects and templated data sources still save', function () use ($data_template, $data_source, $graph_item) {
	$new_template = template_live_row_probe('data_templates.php', 'form_save', array('data_template_id' => '0', 'data_template_data_id' => '0', 'data_template_rrd_id' => '0') + $data_template);
	$new_source   = template_live_row_probe('data_sources.php', 'form_save', array('local_data_id' => '0', 'data_template_data_id' => '0', 'current_rrd' => '0') + $data_source);
	$new_item     = template_live_row_probe('graphs_items.php', 'form_save', array('graph_template_item_id' => '0') + $graph_item);

	/* a templated data source saves every item it has and does not use current_rrd */
	$templated = template_live_row_probe('data_sources.php', 'form_save', array('data_template_id' => '1', '_data_template_id' => '1', 'current_rrd' => '77', 'rrd_maximum_11' => 'U',
		'rrd_minimum_11' => '0', 'rrd_heartbeat_11' => '600', 'data_source_type_id_11' => '1', 'data_source_name_11' => 'probe') + $data_source);

	expect($new_template['messages'])->toBe(array(1, 1, 1))
		->and($new_source['messages'])->toBe(array(1, 1))
		->and($new_item['messages'])->toBe(array(1))
		->and($templated['saved'])->toBe(array('data_template_data:11', 'data_template_rrd:11'))
		->and($templated['messages'])->toBe(array(1, 1));
});
