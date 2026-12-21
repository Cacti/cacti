<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

/*
 * The graph and data source forms save a parent row (graph_local, data_local)
 * and then the rows that belong to it. A parent that fails to save must stop
 * the dependent saves instead of writing rows for an ID that does not exist.
 * The unchanged form_save() functions run in a child process with a fake
 * request.
 */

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

test('a new data source from a template is given its template, title and poller entry', function () {
	$verdict = form_save_probe('data_sources', [
		'save_component_data_source_new' => '1',
		'host_id'                        => '1',
		'data_template_id'               => '3',
	], [], ['data_local' => 7]);

	expect($verdict['saves'])->toBe(['data_local'])
		->and($verdict['messages'])->toBe([])
		->and($verdict['calls'])->toBe(['change_data_template', 'update_data_source_title_cache', 'push_out_host', 'update_poller_cache'])
		->and($verdict['config'])->toBe(['time_last_change_data_source']);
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

function form_actions_probe(string $script, array $request, array $items, bool $duplicate_fails) : array {
	return cacti_test_isolated_probe(
		dirname(__DIR__, 2) . '/fixtures/Core/SaveFailureProbe.php',
		[$script, json_encode(['function' => 'form_actions', 'request' => $request, 'items' => $items, 'duplicate_fails' => $duplicate_fails])]
	);
}

test('duplicating graphs reports each graph that could not be duplicated', function () {
	$verdict = form_actions_probe('graphs', ['selected_items' => 'x', 'drp_action' => '3', 'title_format' => '<graph_title> (1)'], [5, 6], true);

	expect($verdict['calls'])->toBe(['api_duplicate_graph 5 0', 'api_duplicate_graph 6 0'])
		->and($verdict['messages'])->toBe(['graph_duplicate_failed_5', 'graph_duplicate_failed_6']);
});

test('duplicating graphs that succeed raises no error', function () {
	$verdict = form_actions_probe('graphs', ['selected_items' => 'x', 'drp_action' => '3', 'title_format' => '<graph_title> (1)'], [5], false);

	expect($verdict['calls'])->toBe(['api_duplicate_graph 5 0'])
		->and($verdict['messages'])->toBe([]);
});

test('duplicating graph templates reports each template that could not be duplicated', function () {
	$verdict = form_actions_probe('graph_templates', ['selected_items' => 'x', 'drp_action' => '2', 'title_format' => '<template_title> (1)'], [2, 3], true);

	expect($verdict['calls'])->toBe(['api_duplicate_graph 0 2', 'api_duplicate_graph 0 3'])
		->and($verdict['messages'])->toBe(['graph_template_duplicate_failed_2', 'graph_template_duplicate_failed_3']);
});
