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

namespace CactiGraphDuplicateMissingRowFixture;

/*
 * A graph or graph template without its graph_templates_graph row cannot be
 * duplicated: the copy would be saved with empty settings. The unchanged
 * api_duplicate_graph() must refuse before it starts a transaction or saves
 * anything.
 */

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function cacti_sizeof($array) : int {
	return is_array($array) ? count($array) : 0;
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	if (str_contains($sql, 'FROM graph_local')) {
		return ['id' => 5, 'graph_template_id' => 2, 'host_id' => 1, 'snmp_query_id' => 0, 'snmp_query_graph_id' => 0, 'snmp_index' => ''];
	}

	if (preg_match('/FROM graph_templates\s+WHERE id/', $sql) === 1) {
		return ['id' => 2, 'name' => 'Traffic', 'multiple' => ''];
	}

	return [];
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return [];
}

function db_fetch_cell_prepared(string $sql, array $params = []) : int {
	return 0;
}

function graph_template_input_column_is_allowed(string $column) : bool {
	return true;
}

function update_graph_title_cache(int $local_graph_id) : void {
}

function db_begin_transaction() : bool {
	$GLOBALS['duplicate_calls'][] = 'begin';

	return true;
}

function db_rollback_transaction() : void {
	$GLOBALS['duplicate_calls'][] = 'rollback';
}

function sql_save(array $save, string $table) : int {
	$GLOBALS['duplicate_calls'][] = 'save ' . $table;

	return 9;
}

cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/api_graph.php', 'api_duplicate_graph', __NAMESPACE__);

function duplicate_graph(int $local_graph_id, int $graph_template_id) : array {
	$GLOBALS['duplicate_calls'] = [];

	return [api_duplicate_graph($local_graph_id, $graph_template_id, 'Copy', false), $GLOBALS['duplicate_calls']];
}

test('a graph without its graph settings row is not duplicated', function () {
	expect(duplicate_graph(5, 0))->toBe([false, []]);
});

test('a graph template without its graph settings row is not duplicated', function () {
	expect(duplicate_graph(0, 2))->toBe([false, []]);
});
