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

/* The graph item editor gives every field a value, also the Data Source list when the page
 * has no graph and so draws no Data Source autocomplete. */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function graph_item_edit_fields(string $theme, string $autocomplete, string $local_graph_id) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/GraphItemEditFieldsProbe.php', array($theme, $autocomplete, $local_graph_id));
}

test('the Data Source list of an item without a graph has a value when autocomplete is on', function (string $local_graph_id) {
	$result = graph_item_edit_fields('modern', '1', $local_graph_id);

	expect($result['fields']['task_item_id'])->toBe(array('method' => 'drop_sql', 'value' => 12))
		->and($result['fields']['color_id']['value'])->toBe(3);
})->with(['0', '']);

test('the Data Source autocomplete keeps the name of the selected data source as its value', function () {
	$result = graph_item_edit_fields('modern', '1', '5');

	expect($result['fields']['task_item_id'])->toBe(array('method' => 'drop_callback', 'value' => 'Probe DS (traffic_in)'))
		->and($result['fields']['text_format']['value'])->toBe('In')
		->and($result['warnings'])->toBe(array());
});

test('the classic theme and a disabled autocomplete keep the Data Source list with the item value', function (string $theme, string $autocomplete) {
	$result = graph_item_edit_fields($theme, $autocomplete, '5');

	expect($result['fields']['task_item_id'])->toBe(array('method' => 'drop_sql', 'value' => 12));
})->with([['classic', '1'], ['modern', '0']]);
