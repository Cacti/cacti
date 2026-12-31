<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

namespace TrafficLegendMigrationTest;

use PDO;
use PDOException;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

const SCRIPT = __DIR__ . '/../../../../cli/update_traffic_legends_max_peak.php';

foreach (array('traffic_legend_plan', 'traffic_legend_peak_hash', 'traffic_legend_update_graph', 'update_interface_traffic_legends') as $function) {
	cacti_fixture_source_function(SCRIPT, $function, __NAMESPACE__);
}

// Exercise the command's SQL in isolation. Only the transaction and row lock syntax differ.
function database(bool $reset = false): PDO {
	static $db;

	if ($reset || !$db) {
		$db = new PDO('sqlite::memory:');
	}

	return $db;
}

function db_execute($sql) {
	return database()->exec($sql === 'START TRANSACTION' ? 'BEGIN' : $sql) !== false;
}

function db_execute_prepared($sql, $params) {
	return database()->prepare($sql)->execute($params);
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	$statement = database()->prepare(str_replace(' FOR UPDATE', '', $sql));
	$statement->execute($params);

	return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function db_fetch_cell_prepared($sql, $params) {
	return db_fetch_assoc_prepared($sql, $params)[0]['id'] ?? false;
}

function sql_save($row, $table) {
	expect($table)->toBe('graph_templates_item');
	$columns = implode(', ', array_keys($row));
	$values  = implode(', ', array_fill(0, count($row), '?'));
	db_execute_prepared("REPLACE INTO graph_templates_item ($columns) VALUES ($values)", array_values($row));

	return database()->lastInsertId();
}

// Two directions from the stock bits/sec template, one matching graph, one customised graph.
function seed_traffic_graphs() {
	$db = database(true);
	$db->exec("CREATE TABLE graph_templates (id INTEGER, hash TEXT);
		CREATE TABLE graph_local (id INTEGER, graph_template_id INTEGER);
		CREATE TABLE graph_template_input_defs (graph_template_input_id INTEGER, graph_template_item_id INTEGER,
			PRIMARY KEY (graph_template_input_id, graph_template_item_id));
		CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, graph_template_id INTEGER, local_graph_id INTEGER,
			local_graph_template_item_id INTEGER, hash TEXT, task_item_id INTEGER, graph_type_id INTEGER,
			consolidation_function_id INTEGER, cdef_id INTEGER, text_format TEXT, hard_return TEXT, sequence INTEGER);
		INSERT INTO graph_templates VALUES (42, '5deb0d66c81262843dce5f3861be9966'), (43, 'custom');
		INSERT INTO graph_local VALUES (7, 42), (8, 42);
		INSERT INTO graph_template_input_defs VALUES (1, 5), (2, 10);
		INSERT INTO graph_templates_item VALUES
			(1, 42, 0, 0, '', 1, 4, 3, 2, '', '', 1),
			(2, 42, 0, 0, '', 1, 7, 1, 2, 'Inbound', '', 2),
			(3, 42, 0, 0, '', 1, 9, 4, 2, 'Current:', '', 3),
			(4, 42, 0, 0, '', 1, 9, 1, 2, 'Average:', '', 4),
			(5, 42, 0, 0, '55acbcc33f46ee6d754e8e81d1b54808', 1, 9, 3, 2, 'Maximum:', 'on', 5),
			(6, 42, 0, 0, '', 2, 4, 3, 2, '', '', 6),
			(7, 42, 0, 0, '', 2, 7, 1, 2, 'Outbound', '', 7),
			(8, 42, 0, 0, '', 2, 9, 4, 2, 'Current:', '', 8),
			(9, 42, 0, 0, '', 2, 9, 1, 2, 'Average:', '', 9),
			(10, 42, 0, 0, '671e989be7cbf12c623b4e79d91c7bed', 2, 9, 3, 2, 'Maximum:', 'on', 10);
		INSERT INTO graph_templates_item
			SELECT 100 * g.id + t.id, 42, g.id, t.id, '', t.task_item_id + 20, t.graph_type_id,
				t.consolidation_function_id, t.cdef_id, t.text_format, t.hard_return, t.sequence
			FROM graph_templates_item AS t CROSS JOIN graph_local AS g;
		UPDATE graph_templates_item SET text_format = 'Local maximum:' WHERE id = 805");
}

test('traffic legends preview without writes, keep the two series distinct and skip custom layouts', function () {
	seed_traffic_graphs();
	$all    = 'SELECT * FROM graph_templates_item ORDER BY id';
	$custom = 'SELECT * FROM graph_templates_item WHERE local_graph_id = 8 ORDER BY id';
	$before = db_fetch_assoc_prepared($all);
	$local  = db_fetch_assoc_prepared($custom);
	$counts = array('templates' => 1, 'graphs' => 1, 'skipped' => 1);

	expect(update_interface_traffic_legends(false, 1))->toBe($counts);
	expect(db_fetch_assoc_prepared($all))->toBe($before);
	expect(update_interface_traffic_legends(true, 1))->toBe($counts);
	expect(db_fetch_assoc_prepared($custom))->toBe($local);

	$links = array();
	foreach (array(0, 7) as $gid) {
		$rows = db_fetch_assoc_prepared('SELECT * FROM graph_templates_item WHERE local_graph_id = ? ORDER BY sequence', array($gid));
		expect($rows)->toHaveCount(12);

		foreach (array(0, 6) as $start) {
			$average = $rows[$start + 3];
			$line    = $rows[$start + 4];
			$peak    = $rows[$start + 5];

			expect($average['text_format'])->toBe('Max average:');
			expect($line['graph_type_id'])->toBe(4);
			expect($line['consolidation_function_id'])->toBe(3);
			expect(trim($peak['text_format']))->toBe('Max peak:');
			expect($peak['task_item_id'])->toBe($line['task_item_id']);
			expect($peak['cdef_id'])->toBe($average['cdef_id']);
			if (!$gid) {
				$links[$start] = $peak['id'];
				expect(db_fetch_assoc_prepared('SELECT * FROM graph_template_input_defs WHERE graph_template_item_id = ?', array($peak['id'])))->toHaveCount(1);
			} else {
				expect($peak['local_graph_template_item_id'])->toBe($links[$start]);
			}
		}
	}

	$after = db_fetch_assoc_prepared($all);
	update_interface_traffic_legends(true);
	expect(db_fetch_assoc_prepared($all))->toBe($after);
});

test('a failed graph rolls back and a second run resumes from the updated template', function () {
	seed_traffic_graphs();
	$sql = 'SELECT * FROM graph_templates_item WHERE local_graph_id = 7 ORDER BY id';
	$before = db_fetch_assoc_prepared($sql);
	database()->exec("CREATE TRIGGER fail_peak BEFORE INSERT ON graph_templates_item WHEN NEW.local_graph_id = 7
		BEGIN SELECT RAISE(ABORT, 'peak insert failed'); END");

	expect(fn() => update_interface_traffic_legends(true))->toThrow(PDOException::class, 'peak insert failed');
	expect(db_fetch_assoc_prepared($sql))->toBe($before);
	database()->exec('DROP TRIGGER fail_peak');
	expect(update_interface_traffic_legends(true))->toBe(array('templates' => 0, 'graphs' => 1, 'skipped' => 2));
	expect(db_fetch_assoc_prepared($sql))->toHaveCount(12);
});

test('a template whose Maximum item has no graph input is skipped and the next one is still updated', function (int $missing, bool $apply) {
	seed_traffic_graphs();
	$db = database();

	// A second stock template that follows the first one, then break the first.
	$db->exec("INSERT INTO graph_templates VALUES (44, '1742b2066384637022d178cc5072905a');
		INSERT INTO graph_templates_item
			SELECT id + 1000, 44, 0, 0, hash, task_item_id + 40, graph_type_id, consolidation_function_id,
				cdef_id, text_format, hard_return, sequence
			FROM graph_templates_item WHERE graph_template_id = 42 AND local_graph_id = 0;
		INSERT INTO graph_template_input_defs VALUES (3, 1005), (4, 1010);
		DELETE FROM graph_template_input_defs WHERE graph_template_item_id = $missing");

	$broken = 'SELECT * FROM graph_templates_item WHERE graph_template_id = 42 ORDER BY id';
	$inputs = 'SELECT * FROM graph_template_input_defs WHERE graph_template_item_id < 1000';
	$before = array(db_fetch_assoc_prepared($broken), db_fetch_assoc_prepared($inputs));

	ob_start();

	try {
		$counts = update_interface_traffic_legends($apply);
	} finally {
		$output = ob_get_clean();
	}

	expect($counts)->toBe(array('templates' => 1, 'graphs' => 0, 'skipped' => 3));
	expect($output)->toBe("NOTE: Item $missing of template 42 has no graph input. The template is left unchanged.\n");
	expect(array(db_fetch_assoc_prepared($broken), db_fetch_assoc_prepared($inputs)))->toBe($before);
	expect(db_fetch_assoc_prepared('SELECT * FROM graph_templates_item WHERE graph_template_id = 44'))->toHaveCount($apply ? 12 : 10);
})->with(array('Inbound' => 5, 'Outbound' => 10))->with(array('preview' => false, 'apply' => true));
