<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/*
 * Templates and live graphs and data sources share their item tables, so each page
 * must only change the rows of the object that its request names.
 */

function template_live_row_probe(string $page, string $handler, array $request) : array {
	return cacti_test_isolated_probe(
		dirname(__DIR__, 3) . '/fixtures/Core/TemplateLiveRowProbe.php',
		[$page, $handler, json_encode($request)]
	);
}

$data_template = [
	'save_component_template' => '1',
	'data_template_id'        => '1',
	'data_template_data_id'   => '1',
	'data_template_rrd_id'    => '1',
	'template_name'           => 'probe',
	'name'                    => 'probe',
	'data_input_id'           => '1',
	'data_source_type_id'     => '1',
	'data_source_profile_id'  => '1',
	'rrd_maximum'             => 'U',
	'rrd_minimum'             => '0',
	'data_source_name'        => 'probe'
];

$data_source = [
	'save_component_data_source'  => '1',
	'local_data_id'               => '11',
	'data_template_data_id'       => '11',
	'current_rrd'                 => '11',
	'local_data_template_data_id' => '0',
	'data_template_id'            => '0',
	'_data_template_id'           => '0',
	'host_id'                     => '1',
	'_host_id'                    => '1',
	'data_input_id'               => '1',
	'_data_input_id'              => '1',
	'name'                        => 'probe',
	'data_source_path'            => '',
	'data_source_profile_id'      => '1',
	'rrd_step'                    => '300',
	'rrd_heartbeat'               => '600',
	'data_source_type_id'         => '1',
	'rrd_maximum'                 => 'U',
	'rrd_minimum'                 => '0',
	'data_source_name'            => 'probe'
];

$graph_item = [
	'save_component_item'          => '1',
	'local_graph_id'               => '11',
	'graph_template_item_id'       => '11',
	'graph_template_id'            => '1',
	'local_graph_template_item_id' => '1',
	'sequence'                     => '1',
	'graph_type_id'                => '1',
	'task_item_id'                 => '0',
	'color_id'                     => '0',
	'alpha'                        => 'FF',
	'cdef_id'                      => '0',
	'vdef_id'                      => '0',
	'consolidation_function_id'    => '1',
	'text_format'                  => '',
	'value'                        => '',
	'gprint_id'                    => '0'
];

$graph_template_item = ['graph_template_item_id' => '1'] + $graph_item;

$graph_template = ['save_component_template' => '1', 'graph_template_id' => '1', 'graph_template_graph_id' => '1', 'name' => 'probe', 'title' => 'probe'];

$graph = ['save_component_graph' => '1', 'local_graph_id' => '11', 'graph_template_graph_id' => '11', 'graph_template_id' => '0', 'host_id' => '1', 'host_id_prev' => '1', 'title' => 'probe'];

$graph_input = ['save_component_input' => '1', 'graph_template_input_id' => '1', 'graph_template_id' => '1', 'name' => 'probe', 'description' => '', 'column_name' => 'color_id', 'i_1' => 'on'];

test('a remove or move handler only changes a row of the object it names', function (string $page, string $handler, string $owner, int $object, int $own, array $others, string $result) {
	$table = ['data_templates.php' => 'data_template_rrd', 'data_sources.php' => 'data_template_rrd', 'graph_templates.php' => 'graph_templates_item', 'graphs.php' => 'graph_templates_item'][$page];
	$table = $handler === 'input_remove' ? 'graph_template_input' : $table;

	$kept = template_live_row_probe($page, $handler, ['id' => $own, $owner => $object]);

	expect($kept[$result])->toBe([$result === 'moved' ? $own : $table . ':' . $own])
		->and($kept['messages'])->toBe([]);

	foreach ($others as $other) {
		$refused = template_live_row_probe($page, $handler, ['id' => $other, $owner => $object]);

		expect($refused['gone'])->toBe([])
			->and($refused['moved'])->toBe([])
			->and($refused['messages'])->toHaveCount(1);
	}
})->with([
	'data template item remove'   => ['data_templates.php', 'template_rrd_remove', 'data_template_id', 1, 1, [2, 11, 77], 'gone'],
	'data source item remove'     => ['data_sources.php', 'ds_rrd_remove', 'local_data_id', 11, 11, [1, 12, 77], 'gone'],
	'graph template item remove'  => ['graph_templates.php', 'item_remove', 'graph_template_id', 1, 1, [2, 11, 77], 'gone'],
	'graph template item up'      => ['graph_templates.php', 'item_moveup', 'graph_template_id', 1, 1, [2, 11, 77], 'moved'],
	'graph template item down'    => ['graph_templates.php', 'item_movedown', 'graph_template_id', 1, 1, [2, 11, 77], 'moved'],
	'graph template input remove' => ['graph_templates.php', 'input_remove', 'graph_template_id', 1, 1, [2, 77], 'gone'],
	'graph item remove'           => ['graphs.php', 'item_remove', 'local_graph_id', 11, 11, [1, 12, 77], 'gone'],
	'graph item up'               => ['graphs.php', 'item_moveup', 'local_graph_id', 11, 11, [1, 12, 77], 'moved'],
	'graph item down'             => ['graphs.php', 'item_movedown', 'local_graph_id', 11, 11, [1, 12, 77], 'moved'],
]);

test('a save only overwrites the rows of the object it names', function (string $page, array $request, array $saved, array $mismatches) {
	$kept = template_live_row_probe($page, 'form_save', $request);

	expect($kept['saved'])->toBe($saved);

	foreach ($mismatches as $mismatch) {
		$refused = template_live_row_probe($page, 'form_save', $mismatch + $request);

		expect($refused['saved'])->toBe([])
			->and($refused['created'])->toBe([])
			->and($refused['messages'])->toHaveCount(1);
	}
})->with([
	'data template' => ['data_templates.php', $data_template, ['data_template_data:1', 'data_template_rrd:1'], [
		['data_template_data_id' => '11'],
		['data_template_rrd_id' => '11'],
		['data_template_rrd_id' => '2'],
		['data_template_id' => '0'],
		['data_template_data_id' => '0']]],
	'data source'   => ['data_sources.php', $data_source, ['data_template_data:11', 'data_template_rrd:11'], [
		['data_template_data_id' => '1'],
		['current_rrd' => '1'],
		['current_rrd' => '12'],
		['local_data_id' => '0'],
		['data_template_data_id' => '0'],
		['local_data_id' => '77', 'data_template_data_id' => '0', 'current_rrd' => '0'],
		['local_data_id' => '0', 'data_template_data_id' => '0', 'current_rrd' => '0', '_data_template_id' => '1'],
		['_data_template_id' => '1']]],
	'graph item'    => ['graphs.php', $graph_item, ['graph_templates_item:11'], [
		['graph_template_item_id' => '1'],
		['graph_template_item_id' => '12'],
		['local_graph_id' => '0'],
		['local_graph_id' => '0', 'graph_template_item_id' => '0'],
		['local_graph_id' => '77', 'graph_template_item_id' => '0']]],
	'graph template item' => ['graph_templates.php', $graph_template_item, ['graph_templates_item:1'], [
		['graph_template_item_id' => '2'],
		['graph_template_item_id' => '11'],
		['graph_template_item_id' => '77'],
		['graph_template_id' => '0']]],
	'graph template' => ['graph_templates.php', $graph_template, ['graph_templates_graph:1'], [
		['graph_template_graph_id' => '2'],
		['graph_template_graph_id' => '11'],
		['graph_template_graph_id' => '77'],
		['graph_template_id' => '0'],
		['graph_template_graph_id' => '0']]],
	'graph'          => ['graphs.php', $graph, ['graph_templates_graph:11'], [
		['graph_template_graph_id' => '1'],
		['graph_template_graph_id' => '12'],
		['graph_template_graph_id' => '77'],
		['local_graph_id' => '0'],
		['graph_template_graph_id' => '0'],
		['local_graph_id' => '77', 'graph_template_graph_id' => '0'],
		['graph_template_id' => '1', 'graph_template_id_prev' => '1'],
		['local_graph_id' => '12', 'graph_template_graph_id' => '12', 'graph_template_id' => '2', 'graph_template_id_prev' => '2']]],
	'graph template input' => ['graph_templates.php', $graph_input, ['graph_template_input:1'], [
		['graph_template_input_id' => '2'],
		['graph_template_input_id' => '77'],
		['i_2' => 'on'],
		['i_11' => 'on']]],
]);

test('new objects and templated data sources still save', function () use ($data_template, $data_source, $graph_item) {
	$new_template = template_live_row_probe('data_templates.php', 'form_save', ['data_template_id' => '0', 'data_template_data_id' => '0', 'data_template_rrd_id' => '0'] + $data_template);
	$new_source   = template_live_row_probe('data_sources.php', 'form_save', ['local_data_id' => '0', 'data_template_data_id' => '0', 'current_rrd' => '0'] + $data_source);
	$new_item     = template_live_row_probe('graphs.php', 'form_save', ['graph_template_item_id' => '0'] + $graph_item);

	// the graph, not the form, names the template of a new item
	$adopted = template_live_row_probe('graphs.php', 'form_save', ['local_graph_id' => '12', 'graph_template_item_id' => '0', 'graph_template_id' => '2'] + $graph_item);

	// a templated data source saves every item it has and does not use current_rrd
	$templated = template_live_row_probe('data_sources.php', 'form_save', [
		'local_data_id'          => '12',
		'data_template_data_id'  => '12',
		'data_template_id'       => '1',
		'_data_template_id'      => '1',
		'current_rrd'            => '77',
		'rrd_maximum_12'         => 'U',
		'rrd_minimum_12'         => '0',
		'rrd_heartbeat_12'       => '600',
		'data_source_type_id_12' => '1',
		'data_source_name_12'    => 'probe'
	] + $data_source);

	expect($new_template['messages'])->toBe([1, 1, 1])
		->and($new_source['messages'])->toBe([1, 1])
		->and($new_item['messages'])->toBe([1])
		->and($adopted['messages'])->toBe([1])
		->and($adopted['created'])->toBe(['graph_templates_item:12:1'])
		->and($templated['saved'])->toBe(['data_template_data:12', 'data_template_rrd:12'])
		->and($templated['messages'])->toBe([1, 1]);
});

test('a new graph, graph template or graph template item still saves', function (string $page, array $request, array $messages) {
	expect(template_live_row_probe($page, 'form_save', $request)['messages'])->toBe($messages);
})->with([
	'graph template'            => ['graph_templates.php', ['graph_template_id' => '0', 'graph_template_graph_id' => '0'] + $graph_template, [1, 1]],
	'graph template item'       => ['graph_templates.php', ['graph_template_item_id' => '0'] + $graph_template_item, [1]],
	'item without an id'        => ['graph_templates.php', ['graph_template_item_id' => ''] + $graph_template_item, [1]],
	'graph'                     => ['graphs.php', ['local_graph_id' => '0', 'graph_template_graph_id' => '0'] + $graph, [1]],
	'graph of a data query'     => ['graphs.php', ['local_graph_id' => '12', 'graph_template_graph_id' => '12', 'graph_template_id' => '1_5', 'graph_template_id_prev' => '1_5'] + $graph, [1]],
	'graph template input'      => ['graph_templates.php', ['graph_template_input_id' => '0'] + $graph_input, [1]],
]);

test('an item with an input error opens the same item again', function (string $page, array $request, string $redirect) {
	$result = template_live_row_probe($page, 'form_save', ['probe_input_error' => '1'] + $request);

	expect($result['saved'])->toBe([])
		->and($result['redirect'])->toBe($redirect);
})->with([
	'graph item'              => ['graphs.php', $graph_item, 'graphs.php?action=item_edit&id=11&local_graph_id=11'],
	'new graph item'          => ['graphs.php', ['graph_template_item_id' => '0'] + $graph_item, 'graphs.php?action=item_edit&id=0&local_graph_id=11'],
	'graph template item'     => ['graph_templates.php', ['graph_template_item_id' => '2', 'graph_template_id' => '2'] + $graph_template_item, 'graph_templates.php?action=item_edit&id=2&graph_template_id=2'],
	'new graph template item' => ['graph_templates.php', ['graph_template_item_id' => '0', 'graph_template_id' => '2'] + $graph_template_item, 'graph_templates.php?action=item_edit&id=0&graph_template_id=2'],
]);
