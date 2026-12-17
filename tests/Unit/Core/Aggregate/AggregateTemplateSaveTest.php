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
 * Saving an Aggregate Template copies its settings to the Aggregate Graphs
 * that follow it, and a save names the template by a whole number. The probe
 * runs the unchanged page code of aggregate_templates.php against SQLite.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function aggregate_template_probe(array $scenario): array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/AggregateTemplateSaveProbe.php', array(json_encode($scenario)));
}

function aggregate_template_saved(array $changes): array {
	$settings = array('gprint_prefix' => '', 'gprint_format' => 'on', 'graph_type' => 0, 'total' => 1, 'total_type' => 1, 'total_prefix' => '', 'order_type' => 1);

	return aggregate_template_probe(array(
		'call'    => 'save',
		'db'      => array(
			'aggregate_graph_templates' => array(array('id' => 1, 'name' => 'Traffic', 'graph_template_id' => 3, 'user_id' => 1) + $settings),
			'aggregate_graphs'          => array(
				array('id' => 1, 'aggregate_template_id' => 1, 'template_propogation' => 'on', 'local_graph_id' => 10) + $settings,
				array('id' => 2, 'aggregate_template_id' => 1, 'template_propogation' => '', 'local_graph_id' => 11) + $settings,
			),
		),
		'request' => array('id' => '1', 'name' => 'Traffic', 'graph_template_id_prev' => '3', 'gprint_format' => 'on') + $changes + array_map('strval', $settings),
	));
}

/*
 * The direct UPDATE covers the graphs that follow the template; the rebuild by
 * push_out_aggregates() that comes after it is recorded here, not run.
 */
test('the direct update copies every changed setting of a template to the graphs that follow it', function (string $setting, string $value) {
	$verdict = aggregate_template_saved(array($setting => $value));

	expect($verdict['refused'])->toBeNull()
		->and($verdict['result'])->toBeTrue()
		->and($verdict['tables']['aggregate_graph_templates'][0][$setting])->toBe($value)
		->and($verdict['tables']['aggregate_graphs'][0][$setting])->toBe($value)
		->and($verdict['pushed'])->toBe(array('1'));
})->with(array(
	'total type'   => array('total_type', '2'),
	'total'        => array('total', '2'),
	'total prefix' => array('total_prefix', 'All'),
	'order type'   => array('order_type', '2'),
	'graph type'   => array('graph_type', '2'),
	'GPRINT prefix' => array('gprint_prefix', 'x'),
));

test('a save naming a template by more than a whole number is refused', function (string $id) {
	$verdict = aggregate_template_probe(array('call' => 'dispatch', 'request' => array('action' => 'save', 'id' => $id, 'graph_template_id_prev' => '3')));

	expect($verdict['refused'])->toBe('refused id');
})->with(array('trailing letters' => array('123abc'), 'decimal' => array('1.5')));

test('a save naming a template by a whole number is dispatched', function (string $id, string $action) {
	$verdict = aggregate_template_probe(array('call' => 'dispatch', 'request' => array('action' => 'save', 'id' => $id, 'graph_template_id_prev' => '0')));

	expect($verdict['refused'])->toBeNull()
		->and($verdict['action'])->toBe($action);
})->with(array('existing' => array('123', 'save'), 'new' => array('0', 'edit')));
