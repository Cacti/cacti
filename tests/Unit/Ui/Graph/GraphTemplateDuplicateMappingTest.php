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

namespace CactiGraphTemplateDuplicateMappingFixture;

/*
 * Duplicating a graph template copies its data query graph mappings. The
 * copies of a template mapped twice, such as In/Out Bits and In/Out Bits
 * (64-bit), must keep names that tell them apart. The unchanged mapping block
 * of api_duplicate_graph() runs with recorded saves.
 */

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return str_contains($sql, 'FROM snmp_query_graph') && !str_contains($sql, 'snmp_query_graph_') ? $GLOBALS['dq_mapping_rows'] : [];
}

function db_fetch_cell_prepared(string $sql, array $params = []) : string {
	return $GLOBALS['dq_template_name'] ?? 'Copy of Traffic';
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	return true;
}

function get_hash_data_query(int $id, string $type) : string {
	return 'hash';
}

function sql_save(array $save, string $table) : int {
	if ($table == 'snmp_query_graph') {
		$GLOBALS['dq_mapping_names'][] = $save['name'];
	}

	return 9;
}

function dq_mapping_copy(array $rows) : array {
	$GLOBALS['dq_mapping_rows']  = $rows;
	$GLOBALS['dq_mapping_names'] = [];

	cacti_fixture_source_block(dirname(__DIR__, 4) . '/lib/api_graph.php', __NAMESPACE__,
		"/^(\t\t\\\$data_query_graphs = db_fetch_assoc_prepared\\('SELECT \\*\n\t\t\tFROM snmp_query_graph\n.*?\n\t\t\}\n)/ms",
		['_graph_template_id' => 65, 'graph_template_id' => 380]);

	return $GLOBALS['dq_mapping_names'];
}

test('copied data query graph mappings keep names that tell them apart', function () {
	expect(dq_mapping_copy([
		['id' => 1, 'snmp_query_id' => 1, 'name' => 'In/Out Bits'],
		['id' => 2, 'snmp_query_id' => 1, 'name' => 'In/Out Bits (64-bit)'],
	]))->toBe(['Copy of Traffic (In/Out Bits)', 'Copy of Traffic (In/Out Bits (64-bit))']);
});

test('a single copied data query graph mapping is named after the new graph template', function () {
	expect(dq_mapping_copy([['id' => 1, 'snmp_query_id' => 1, 'name' => 'In/Out Bits']]))->toBe(['Copy of Traffic']);
});

test('copied mapping names fit the column and keep the suffix that tells them apart', function () {
	$GLOBALS['dq_template_name'] = str_repeat('é', 95);

	$names = dq_mapping_copy([
		['id' => 1, 'snmp_query_id' => 1, 'name' => 'Traffic In'],
		['id' => 2, 'snmp_query_id' => 1, 'name' => 'Traffic Out'],
	]);

	unset($GLOBALS['dq_template_name']);

	expect(array_map('mb_strlen', $names))->toBe([100, 100])
		->and($names[0])->toEndWith(' (Traffic In)')
		->and($names[1])->toEndWith(' (Traffic Out)');
});

test('mapping names too long to wrap are copied as they are', function () {
	$long = [str_repeat('x', 99) . 'A', str_repeat('x', 99) . 'B'];

	expect(dq_mapping_copy([
		['id' => 1, 'snmp_query_id' => 1, 'name' => $long[0]],
		['id' => 2, 'snmp_query_id' => 1, 'name' => $long[1]],
	]))->toBe($long);
});
