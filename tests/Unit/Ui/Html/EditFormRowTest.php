<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function edit_form_row_probe(string $page, string $function, string $filter, array $request, array $session = []) : array {
	return cacti_test_isolated_probe(
		dirname(__DIR__, 3) . '/Fixtures/Core/EditFormRowProbe.php',
		[$page, $function, $filter, json_encode($request), json_encode($session)]
	);
}

test('a form for a new object does not open the one that was edited before', function (string $page, string $function, string $filter, string $session, array $request) {
	$stored = [$session . '_id' => '1', $session . '_host_template_id' => '5'];
	$new    = edit_form_row_probe($page, $function, $filter, $request, $stored);

	expect($new['filtered'])->toBe(['id' => 0, 'host_template_id' => 0]);

	$edit = edit_form_row_probe($page, $function, $filter, ['id' => '1'] + $request, $stored);

	expect($edit['filtered']['id'])->toBe(1);
})->with([
	'graph item' => ['graphs.php', 'item_edit', 'create_item_filter', 'sess_graphs', ['local_graph_id' => '2', 'host_id' => '1']],
	'graph'      => ['graphs.php', 'graph_edit', '', 'sess_graph_edit', ['host_id' => '1']],
	'device'     => ['host.php', 'host_edit', 'create_host_edit_filter', 'sess_host_edit', []],
]);

test('a device form keeps the Device Template that the request names', function () {
	expect(edit_form_row_probe('host.php', 'host_edit', 'create_host_edit_filter', ['host_template_id' => '7'], ['sess_host_edit_host_template_id' => '5'])['filtered']['host_template_id'])->toBe(7);
});

test('a graph template item form opens the item, or an empty form for an unknown one', function (string $id, int $item) {
	$form = edit_form_row_probe('graph_templates.php', 'item_edit', '', ['id' => $id, 'graph_template_id' => '3']);

	expect((int) $form['hidden']['graph_template_item_id'])->toBe($item)
		->and($form['hidden']['graph_template_id'])->toBe('3');
})->with([['1', 1], ['77', 0], ['0', 0]]);
