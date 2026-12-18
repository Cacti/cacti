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
 * The graph and data source forms save a parent row (graph_local, data_local)
 * and then the rows that belong to it. A parent that fails to save must stop
 * the dependent saves instead of writing rows for an ID that does not exist.
 * The unchanged form_save() functions run in a child process with a fake
 * request.
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

function form_save_probe(string $script, array $request, array $fail = [], array $ids = []) : array {
	return cacti_test_isolated_probe(
		dirname(__DIR__, 2) . '/fixtures/Core/SaveFailureProbe.php',
		[$script, json_encode(['request' => $request, 'fail' => $fail, 'ids' => $ids])]
	);
}

function graph_form(array $extra = []) : array {
	return array_merge([
		'save_component_graph'    => '1',
		'host_id'                 => '1',
		'graph_template_id'       => '5',
		'title'                   => 'Traffic',
		'local_graph_id'          => '0',
		'graph_template_graph_id' => '0',
	], $extra);
}

function data_source_form(array $extra = []) : array {
	return array_merge([
		'save_component_data_source' => '1',
		'host_id'                    => '1',
		'name'                       => 'Traffic',
	], $extra);
}

test('a graph that cannot be saved does not get its settings saved', function () {
	$verdict = form_save_probe('graphs', graph_form(), ['graph_local']);

	expect($verdict['saves'])->toBe(['graph_local'])
		->and($verdict['messages'])->toContain(2)
		->and($verdict['config'])->not->toContain('time_last_change_graph')
		->and($verdict['calls'])->not->toContain('update_graph_title_cache');
});

test('a new graph saves its settings under the new graph', function () {
	$verdict = form_save_probe('graphs', graph_form(), [], ['graph_local' => 41, 'graph_templates_graph' => 42]);

	expect($verdict['saves'])->toBe(['graph_local', 'graph_templates_graph'])
		->and($verdict['config'])->toContain('time_last_change_graph')
		->and($verdict['calls'])->toContain('update_graph_title_cache');
});

test('a data source that cannot be saved does not get its settings saved', function () {
	$verdict = form_save_probe('data_sources', data_source_form(), ['data_local']);

	expect($verdict['saves'])->toBe(['data_local'])
		->and($verdict['messages'])->toContain(2)
		->and($verdict['config'])->not->toContain('time_last_change_data_source');
});

test('a new data source that cannot be saved is not given a template or a poller entry', function () {
	$verdict = form_save_probe('data_sources', [
		'save_component_data_source_new' => '1',
		'host_id'                        => '1',
		'data_template_id'               => '3',
	], ['data_local']);

	expect($verdict['saves'])->toBe(['data_local'])
		->and($verdict['messages'])->toContain(2)
		->and($verdict['calls'])->not->toContain('change_data_template')
		->and($verdict['calls'])->not->toContain('push_out_host');
});

test('a new data source from a template gets its template, title and poller entry', function () {
	$verdict = form_save_probe('data_sources', [
		'save_component_data_source_new' => '1',
		'host_id'                        => '1',
		'data_template_id'               => '3',
	], [], ['data_local' => 7]);

	expect($verdict['saves'])->toBe(['data_local'])
		->and($verdict['messages'])->not->toContain(2)
		->and($verdict['calls'])->toContain('change_data_template', 'update_data_source_title_cache', 'push_out_host')
		->and($verdict['config'])->toContain('time_last_change_data_source');
});

test('saving a new data source records the time of the change', function () {
	$verdict = form_save_probe('data_sources', data_source_form(), [], ['data_local' => 7, 'data_template_data' => 8]);

	expect($verdict['saves'])->toContain('data_local')->toContain('data_template_data')
		->and($verdict['config'])->toContain('time_last_change_data_source');
});

test('saving an existing data source records the time of the change', function () {
	$verdict = form_save_probe('data_sources', data_source_form(['local_data_id' => '7', 'data_template_data_id' => '8']), [], ['data_local' => 7, 'data_template_data' => 8]);

	expect($verdict['saves'])->toContain('data_template_data')
		->and($verdict['config'])->toContain('time_last_change_data_source');
});
