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

/* New Graphs asks for the open fields of each graph template it creates from, and skips a
 * graph template that was removed after the page was drawn without a PHP warning. */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function new_graphs_custom_data(int $graph_template_id) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/NewGraphsCustomDataProbe.php', array((string) $graph_template_id));
}

test('New Graphs skips a graph template that no longer exists without a warning', function () {
	$missing = new_graphs_custom_data(99999);

	expect($missing['warnings'])->toBe(array())
		->and($missing['fields'])->toBe(array())
		->and($missing['sections'])->toBe(array());
});

test('New Graphs still asks for the fields of an existing graph template', function () {
	$existing = new_graphs_custom_data(5);

	expect($existing['warnings'])->toBe(array())
		->and($existing['sections'])->toBe(array('Graph [Template: Probe Template]', 'Graph Items [Template: Probe Template]'))
		->and($existing['fields'])->toBe(array(0, 0));
});
