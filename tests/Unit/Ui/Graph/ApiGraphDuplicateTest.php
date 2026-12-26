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

declare(strict_types = 1);

/*
 * Copying a graph or a graph template, and the smaller graph API helpers,
 * against sqlite copies of the graph tables. A copy must be complete (items,
 * inputs and data query mappings follow), must point at its own rows rather
 * than the original's, and a template with a damaged input must not be copied
 * at all.
 */

require_once dirname(__DIR__, 3) . '/Fixtures/Core/TemplateExchangeFixture.php';
require_once dirname(__DIR__, 4) . '/lib/api_graph.php';
require_once dirname(__DIR__, 4) . '/lib/graph_template_input.php';
require_once dirname(__DIR__, 4) . '/lib/variables.php';

/**
 * Creates the graph tables with every column the duplicate code copies.
 */
function api_graph_dup_schema(PDO $conn): void {
	global $struct_graph, $struct_graph_item;

	$graph = ['id INTEGER PRIMARY KEY', 'local_graph_id INTEGER DEFAULT 0', 'local_graph_template_graph_id INTEGER DEFAULT 0', 'graph_template_id INTEGER DEFAULT 0', 'title_cache TEXT'];

	foreach ($struct_graph as $field => $array) {
		if ($array['method'] !== 'spacer') {
			$graph[] = "$field TEXT";
			$graph[] = "t_$field TEXT";
		}
	}

	$item = ['id INTEGER PRIMARY KEY', 'hash TEXT', 'local_graph_id INTEGER DEFAULT 0', 'graph_template_id INTEGER DEFAULT 0', 'local_graph_template_item_id INTEGER DEFAULT 0'];

	foreach (array_keys($struct_graph_item) as $field) {
		$item[] = "$field TEXT";
	}

	$conn->exec('CREATE TABLE graph_templates_graph (' . implode(', ', array_unique($graph)) . ')');
	$conn->exec('CREATE TABLE graph_templates_item (' . implode(', ', array_unique($item)) . ')');
	$conn->exec('CREATE TABLE graph_local (id INTEGER PRIMARY KEY, graph_template_id INTEGER, host_id INTEGER, snmp_query_id INTEGER, snmp_index TEXT)');
	$conn->exec('CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, hash TEXT, name TEXT, multiple TEXT)');
	$conn->exec('CREATE TABLE graph_template_input (id INTEGER PRIMARY KEY, hash TEXT, graph_template_id INTEGER, name TEXT, description TEXT, column_name TEXT)');
	$conn->exec('CREATE TABLE graph_template_input_defs (graph_template_input_id INTEGER, graph_template_item_id INTEGER)');
	$conn->exec('CREATE TABLE snmp_query_graph (id INTEGER PRIMARY KEY, hash TEXT, snmp_query_id INTEGER, name TEXT, graph_template_id INTEGER)');
	$conn->exec('CREATE TABLE snmp_query_graph_rrd (snmp_query_graph_id INTEGER, data_template_id INTEGER, data_template_rrd_id INTEGER, snmp_field_name TEXT)');
	$conn->exec('CREATE TABLE snmp_query_graph_rrd_sv (id INTEGER PRIMARY KEY, hash TEXT, snmp_query_graph_id INTEGER, data_template_id INTEGER, sequence INTEGER, field_name TEXT, text TEXT)');
	$conn->exec('CREATE TABLE snmp_query_graph_sv (id INTEGER PRIMARY KEY, hash TEXT, snmp_query_graph_id INTEGER, sequence INTEGER, field_name TEXT, text TEXT)');
	$conn->exec('CREATE TABLE data_template (id INTEGER PRIMARY KEY, hash TEXT)');
	$conn->exec('CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY, hash TEXT, local_data_id INTEGER DEFAULT 0, data_source_name TEXT)');
}

/**
 * Seeds graph template 1 ("Traffic") with two items and one input over item 1.
 */
function api_graph_dup_seed_template(PDO $conn): void {
	$conn->exec("INSERT INTO graph_templates (id, hash, name, multiple) VALUES (1, '" . str_repeat('a', 32) . "', 'Traffic', '')");
	$conn->exec("INSERT INTO graph_templates_graph (id, local_graph_id, graph_template_id, title, title_cache, t_title) VALUES (1, 0, 1, '|host_description| - Traffic', '|host_description| - Traffic', '')");
	$conn->exec("INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, graph_type_id, text_format, color_id) VALUES
		(1, '" . str_repeat('1', 32) . "', 0, 1, '7', 'Inbound', '4'),
		(2, '" . str_repeat('2', 32) . "', 0, 1, '4', 'Outbound', '9')");
	$conn->exec("INSERT INTO graph_template_input (id, hash, graph_template_id, name, description, column_name) VALUES (1, '" . str_repeat('3', 32) . "', 1, 'Color', 'Pick one', 'color_id')");
	$conn->exec('INSERT INTO graph_template_input_defs VALUES (1, 1), (1, 2)');
}

beforeEach(function (): void {
	$this->conn  = new TemplateExchangePDO();
	$this->prior = template_exchange_wire($this->conn);

	api_graph_dup_schema($this->conn);

	$this->one = fn (string $sql): mixed => $this->conn->query($sql)->fetchColumn();
});

afterEach(function (): void {
	template_exchange_restore($this->prior);
});

describe('api_duplicate_graph of a graph template', function () {
	beforeEach(function () {
		api_graph_dup_seed_template($this->conn);
	});

	test('copies the template under the requested name with its own hash', function () {
		$id = api_duplicate_graph(0, 1, '<template_title> (copy)');

		expect($id)->toBeInt()->toBeGreaterThan(1)
			->and(($this->one)("SELECT name FROM graph_templates WHERE id = $id"))->toBe('Traffic (copy)')
			->and(($this->one)("SELECT hash FROM graph_templates WHERE id = $id"))->not->toBe(str_repeat('a', 32))
			->and(($this->one)('SELECT name FROM graph_templates WHERE id = 1'))->toBe('Traffic');
	});

	test('copies the template graph and items onto the new template and leaves the original alone', function () {
		$id = api_duplicate_graph(0, 1, '<template_title> (copy)');

		expect(($this->one)("SELECT title FROM graph_templates_graph WHERE graph_template_id = $id AND local_graph_id = 0"))->toBe('|host_description| - Traffic')
			->and($this->conn->query("SELECT text_format, color_id FROM graph_templates_item WHERE graph_template_id = $id ORDER BY id")->fetchAll(PDO::FETCH_ASSOC))
			->toBe([['text_format' => 'Inbound', 'color_id' => '4'], ['text_format' => 'Outbound', 'color_id' => '9']])
			->and(($this->one)('SELECT COUNT(*) FROM graph_templates_item WHERE graph_template_id = 1'))->toEqual(2)
			->and($this->conn->query("SELECT hash FROM graph_templates_item WHERE graph_template_id = $id")->fetchAll(PDO::FETCH_COLUMN))
			->each->not->toBeIn([str_repeat('1', 32), str_repeat('2', 32)]);
	});

	test('points the copied input at the copied items, not the originals', function () {
		$id    = api_duplicate_graph(0, 1, 'Copy');
		$input = (int) ($this->one)("SELECT id FROM graph_template_input WHERE graph_template_id = $id");
		$items = $this->conn->query("SELECT id FROM graph_templates_item WHERE graph_template_id = $id")->fetchAll(PDO::FETCH_COLUMN);
		$defs  = $this->conn->query("SELECT graph_template_item_id FROM graph_template_input_defs WHERE graph_template_input_id = $input")->fetchAll(PDO::FETCH_COLUMN);

		expect($input)->toBeGreaterThan(1)
			->and(array_map('intval', $defs))->toEqualCanonicalizing(array_map('intval', $items))
			->and(($this->one)("SELECT column_name FROM graph_template_input WHERE id = $input"))->toBe('color_id');
	});

	test('maps the data query graphs of the template to the copy only when asked to', function (bool $map, int $copies) {
		$this->conn->exec("INSERT INTO snmp_query_graph (id, hash, snmp_query_id, name, graph_template_id) VALUES (5, '" . str_repeat('4', 32) . "', 2, 'In/Out', 1)");
		$this->conn->exec("INSERT INTO snmp_query_graph_rrd VALUES (5, 3, 4, 'ifInOctets')");
		$this->conn->exec("INSERT INTO snmp_query_graph_sv (id, hash, snmp_query_graph_id, sequence, field_name, text) VALUES (1, '" . str_repeat('5', 32) . "', 5, 1, 'title', '|query_ifName|')");

		$id = api_duplicate_graph(0, 1, 'Copy', $map);

		expect((int) ($this->one)("SELECT COUNT(*) FROM snmp_query_graph WHERE graph_template_id = $id"))->toBe($copies)
			->and((int) ($this->one)('SELECT COUNT(*) FROM snmp_query_graph WHERE graph_template_id = 1'))->toBe(1);

		if ($copies > 0) {
			$new = (int) ($this->one)("SELECT id FROM snmp_query_graph WHERE graph_template_id = $id");

			expect(($this->one)("SELECT name FROM snmp_query_graph WHERE id = $new"))->toBe('Copy')
				->and(($this->one)("SELECT snmp_field_name FROM snmp_query_graph_rrd WHERE snmp_query_graph_id = $new"))->toBe('ifInOctets')
				->and(($this->one)("SELECT text FROM snmp_query_graph_sv WHERE snmp_query_graph_id = $new"))->toBe('|query_ifName|');
		}
	})->with([
		'mapped'   => [true, 1],
		'unmapped' => [false, 0],
	]);

	test('refuses a template whose input names a column graph items do not have, and writes nothing', function () {
		$this->conn->exec("UPDATE graph_template_input SET column_name = 'id; DROP TABLE graph_templates' WHERE id = 1");

		$id = null;

		template_exchange_capture_log(function () use (&$id) {
			$id = api_duplicate_graph(0, 1, 'Copy');
		});

		expect($id)->toBeFalse()
			->and((int) ($this->one)('SELECT COUNT(*) FROM graph_templates'))->toBe(1)
			->and((int) ($this->one)('SELECT COUNT(*) FROM graph_templates_item'))->toBe(2);
	});

	test('refuses a template whose input covers an item of another template', function () {
		$this->conn->exec("INSERT INTO graph_templates (id, hash, name, multiple) VALUES (2, '" . str_repeat('b', 32) . "', 'Other', '')");
		$this->conn->exec("INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id) VALUES (50, '" . str_repeat('6', 32) . "', 0, 2)");
		$this->conn->exec('INSERT INTO graph_template_input_defs VALUES (1, 50)');

		$id = null;

		template_exchange_capture_log(function () use (&$id) {
			$id = api_duplicate_graph(0, 1, 'Copy');
		});

		expect($id)->toBeFalse()
			->and((int) ($this->one)('SELECT COUNT(*) FROM graph_templates'))->toBe(2);
	});

	test('returns false for a template that does not exist', function () {
		expect(api_duplicate_graph(0, 99, 'Copy'))->toBeFalse()
			->and((int) ($this->one)('SELECT COUNT(*) FROM graph_templates'))->toBe(1);
	});
});

describe('api_duplicate_graph of a graph', function () {
	beforeEach(function () {
		api_graph_dup_seed_template($this->conn);

		$this->conn->exec('INSERT INTO graph_local (id, graph_template_id, host_id, snmp_query_id, snmp_index) VALUES (10, 1, 0, 0, \'\')');
		$this->conn->exec("INSERT INTO graph_templates_graph (id, local_graph_id, graph_template_id, title, title_cache, t_title) VALUES (10, 10, 1, 'Core uplink', 'Core uplink', '')");
		$this->conn->exec("INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, local_graph_template_item_id, text_format) VALUES (20, '', 10, 1, 1, 'Inbound'), (21, '', 10, 1, 2, 'Outbound')");
	});

	test('copies a graph and its items under a new local graph id', function () {
		$id = api_duplicate_graph(10, 0, '<graph_title> (copy)');

		expect($id)->toBeInt()->not->toBe(10)
			->and(($this->one)("SELECT graph_template_id FROM graph_local WHERE id = $id"))->toEqual(1)
			->and(($this->one)("SELECT title FROM graph_templates_graph WHERE local_graph_id = $id"))->toBe('Core uplink (copy)')
			->and($this->conn->query("SELECT text_format, local_graph_template_item_id FROM graph_templates_item WHERE local_graph_id = $id ORDER BY local_graph_template_item_id")->fetchAll(PDO::FETCH_ASSOC))
			->toEqual([['text_format' => 'Inbound', 'local_graph_template_item_id' => 1], ['text_format' => 'Outbound', 'local_graph_template_item_id' => 2]]);
	});

	test('leaves the source graph untouched', function () {
		api_duplicate_graph(10, 0, 'Another');

		expect(($this->one)('SELECT title FROM graph_templates_graph WHERE local_graph_id = 10'))->toBe('Core uplink')
			->and((int) ($this->one)('SELECT COUNT(*) FROM graph_templates_item WHERE local_graph_id = 10'))->toBe(2);
	});

	test('refreshes the title cache of the copy', function () {
		$id = api_duplicate_graph(10, 0, 'Renamed <graph_title>');

		expect(($this->one)("SELECT title_cache FROM graph_templates_graph WHERE local_graph_id = $id"))->toBe('Renamed Core uplink');
	});

	test('returns false for a graph that does not exist', function () {
		expect(api_duplicate_graph(404, 0, 'x'))->toBeFalse()
			->and((int) ($this->one)('SELECT COUNT(*) FROM graph_local'))->toBe(1);
	});
});

describe('api_graph_remove_bad_graphs', function () {
	beforeEach(function () {
		$this->conn->exec("INSERT INTO graph_local (id, graph_template_id, host_id, snmp_query_id, snmp_index) VALUES (0, 0, 0, 0, ''), (4, 1, 1, 0, '')");
		$this->conn->exec('INSERT INTO graph_templates_graph (id, local_graph_id, graph_template_id) VALUES (1, 0, 0), (2, 0, 3), (3, 4, 1)');
		$this->conn->exec("INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id) VALUES (1, '', 0, 0), (2, '" . str_repeat('1', 32) . "', 0, 3), (3, '', 4, 1)");
	});

	test('removes the id 0 graph from the list and deletes its orphan rows', function () {
		$ids = [4, 0, 7];

		api_graph_remove_bad_graphs($ids);

		expect(array_values($ids))->toBe([4, 7])
			->and($this->conn->query('SELECT id FROM graph_local')->fetchAll(PDO::FETCH_COLUMN))->toEqual([4])
			->and($this->conn->query('SELECT id FROM graph_templates_graph ORDER BY id')->fetchAll(PDO::FETCH_COLUMN))->toEqual([2, 3])
			->and($this->conn->query('SELECT id FROM graph_templates_item ORDER BY id')->fetchAll(PDO::FETCH_COLUMN))->toEqual([2, 3]);
	});

	test('deletes nothing when the list has no id 0', function () {
		$ids = [4];

		api_graph_remove_bad_graphs($ids);

		expect($ids)->toBe([4])
			->and((int) $this->conn->query('SELECT COUNT(*) FROM graph_local')->fetchColumn())->toBe(2)
			->and((int) $this->conn->query('SELECT COUNT(*) FROM graph_templates_item')->fetchColumn())->toBe(3);
	});

	test('does not mistake the string "0" for the bad id', function () {
		$ids = ['0', 4];

		api_graph_remove_bad_graphs($ids);

		expect((int) $this->conn->query('SELECT COUNT(*) FROM graph_local')->fetchColumn())->toBe(2);
	});
});

describe('api_get_graphs_from_datasource', function () {
	test('lists each graph that draws the data source once, keyed by id', function () {
		$this->conn->exec('INSERT INTO data_template_rrd (id, local_data_id) VALUES (1, 30), (2, 30), (3, 31)');
		$this->conn->exec("INSERT INTO graph_templates_graph (id, local_graph_id, title_cache) VALUES (1, 10, 'Traffic'), (2, 11, 'Errors'), (3, 12, 'Other'), (4, 0, 'Template')");
		$this->conn->exec('INSERT INTO graph_templates_item (id, local_graph_id, task_item_id) VALUES (1, 10, 1), (2, 10, 2), (3, 11, 2), (4, 12, 3), (5, 0, 1)');

		expect(api_get_graphs_from_datasource(30))->toEqual([10 => 'Traffic', 11 => 'Errors'])
			->and(api_get_graphs_from_datasource(31))->toEqual([12 => 'Other'])
			->and(api_get_graphs_from_datasource(99))->toBe([]);
	});
});
