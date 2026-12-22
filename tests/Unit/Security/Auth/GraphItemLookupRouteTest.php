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
 * Graph Management has one lookup for the data sources of a graph item. It must
 * list only items on devices the user may view, so the page has to send the
 * request to get_allowed_ajax_graph_items(), with the filters of the form.
 */

namespace GraphItemLookupRouteTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function grv(string $name, mixed $default = '') : mixed {
	return $GLOBALS['item_route_request'][$name] ?? $default;
}

function gfrv(string $name, int $filter = FILTER_VALIDATE_INT, array $options = []) : mixed {
	return filter_var(grv($name), $filter);
}

function ierv(string $name) : bool {
	return empty(grv($name));
}

function get_allowed_ajax_graph_items(bool $include_none = true, string $sql_where = '') : array {
	$GLOBALS['item_route_calls'][] = [$include_none, $sql_where];

	return [];
}

function get_ajax_graph_items() : void {
	$GLOBALS['item_route_calls'][] = 'unrestricted';
}

/**
 * Send one request through the action dispatch of graphs.php.
 *
 * @param array<string, int|string> $request The request variables.
 *
 * @return array The lookups the page called.
 */
function item_route_calls(array $request) : array {
	$GLOBALS['item_route_request'] = $request;
	$GLOBALS['item_route_calls']   = [];

	require cacti_fixture_source_region(dirname(__DIR__, 4) . '/graphs.php', '/^(switch \(grv\(\'action\'\)\) \{\n.*?^\}\n)/ms', __NAMESPACE__);

	return $GLOBALS['item_route_calls'];
}

test('the graph item lookup lists permitted items only', function () : void {
	expect(item_route_calls(['action' => 'ajax_graph_items']))->toBe([[true, '']]);
});

test('the graph item lookup keeps the filters of the form', function () : void {
	expect(item_route_calls(['action' => 'ajax_graph_items', 'host_id' => '7', 'data_template_id' => '4']))
		->toBe([[true, 'dl.host_id=7 AND dtd.data_template_id=4']])
		->and(item_route_calls(['action' => 'ajax_graph_items', 'host_id' => '7', 'rrd_id' => '12']))
		->toBe([[true, 'dl.host_id=7']]);
});

test('no page handles one action twice in its dispatch', function () : void {
	$repeated = [];

	foreach (glob(dirname(__DIR__, 4) . '/*.php') ?: [] as $file) {
		preg_match_all('/^switch ?\(.*?^\}/ms', (string) file_get_contents($file), $switches);

		foreach ($switches[0] as $switch) {
			preg_match_all('/^\tcase (.+):/m', $switch, $cases);

			foreach (array_filter(array_count_values($cases[1]), fn (int $count) : bool => $count > 1) as $case => $count) {
				$repeated[] = basename($file) . ' ' . $case;
			}
		}
	}

	expect($repeated)->toBe([]);
});
