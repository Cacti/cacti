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
 * Pushing graph template items out to the graphs built from the template,
 * finding the data source a template item stands for in a given graph, and
 * deciding whether a template lets graphs override its values.
 */

require_once dirname(__DIR__, 3) . '/Fixtures/Core/TemplateExchangeFixture.php';
require_once dirname(__DIR__, 4) . '/lib/template.php';

beforeEach(function (): void {
	$this->conn  = new TemplateExchangePDO();
	$this->prior = template_exchange_wire($this->conn);

	global $struct_graph_item;

	$item = [
		// sql_save() lists id after other columns here, so sqlite stores a literal 0; the trigger below numbers that row
		'id'                           => 'INTEGER PRIMARY KEY',
		'hash'                         => 'TEXT',
		'local_graph_id'               => 'INTEGER DEFAULT 0',
		'graph_template_id'            => 'INTEGER DEFAULT 0',
		'local_graph_template_item_id' => 'INTEGER DEFAULT 0',
		'sequence'                     => 'INTEGER DEFAULT 0',
		'task_item_id'                 => 'INTEGER DEFAULT 0',
		// one column of each numeric type the importer and template push treat as a number
		'vdef_id'                      => 'int(10)',
		'gradheight'                   => 'float',
		'line_width'                   => 'decimal(4,2)',
		'dash_offset'                  => 'double',
	];

	foreach (array_keys($struct_graph_item) as $field) {
		$item[$field] ??= 'TEXT';
	}

	// the column types are cached per connection object, and a new connection can reuse an old object id
	db_column_type_cache_reset();

	$this->conn->exec('CREATE TABLE graph_templates_item (' . implode(', ', array_map(fn ($c, $t) => "$c $t", array_keys($item), $item)) . ')');
	$this->conn->exec('CREATE TRIGGER graph_templates_item_new_id AFTER INSERT ON graph_templates_item WHEN NEW.id = 0 BEGIN UPDATE graph_templates_item SET id = (SELECT IFNULL(MAX(id), 0) + 1 FROM graph_templates_item) WHERE rowid = NEW.rowid; END');
	$this->conn->exec('CREATE TABLE graph_local (id INTEGER PRIMARY KEY, graph_template_id INTEGER)');
	$this->conn->exec('CREATE TABLE graph_template_input (id INTEGER PRIMARY KEY, graph_template_id INTEGER, column_name TEXT)');
	$this->conn->exec('CREATE TABLE graph_template_input_defs (graph_template_input_id INTEGER, graph_template_item_id INTEGER)');
	$this->conn->exec('CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY, data_template_id INTEGER, local_data_id INTEGER DEFAULT 0, local_data_template_rrd_id INTEGER DEFAULT 0, data_source_name TEXT)');
	$this->conn->exec('CREATE TABLE graph_templates_graph (id INTEGER PRIMARY KEY, graph_template_id INTEGER, local_graph_id INTEGER DEFAULT 0, t_title TEXT, t_vertical_label TEXT)');
	$this->conn->exec('CREATE TABLE data_template (id INTEGER PRIMARY KEY, hash TEXT)');
	$this->conn->exec('CREATE TABLE data_template_data (id INTEGER PRIMARY KEY, data_template_id INTEGER, local_data_id INTEGER DEFAULT 0, name TEXT, t_name TEXT, t_active TEXT)');
	$this->conn->exec('CREATE TABLE data_input_fields (id INTEGER PRIMARY KEY, data_input_id INTEGER, input_output TEXT)');
	$this->conn->exec('CREATE TABLE data_input_data (data_input_field_id INTEGER, data_template_data_id INTEGER, t_value TEXT, value TEXT)');

	$this->one = fn (string $sql): mixed => $this->conn->query($sql)->fetchColumn();
});

afterEach(function (): void {
	template_exchange_restore($this->prior);
});

describe('update_graph_template_items', function () {
	beforeEach(function () {
		// template 1 has item 1; graph 10 and 11 use it, graph 20 belongs to template 2
		$this->conn->exec("INSERT INTO graph_templates_item (id, hash, graph_template_id, sequence, color_id, text_format, graph_type_id, task_item_id) VALUES (1, 'h1', 1, 1, '15', 'New label', '7', 100)");
		$this->conn->exec('INSERT INTO graph_local VALUES (10, 1), (11, 1), (20, 2)');
		$this->conn->exec("INSERT INTO graph_templates_item (id, local_graph_id, graph_template_id, local_graph_template_item_id, sequence, color_id, text_format, graph_type_id, task_item_id) VALUES
			(30, 10, 1, 1, 1, '4', 'Old label', '4', 201),
			(31, 11, 1, 1, 1, '4', 'Old label', '4', 202),
			(32, 20, 2, 1, 1, '4', 'Other template', '4', 203)");
	});

	test('pushes the changed columns to every graph item made from the template item', function () {
		update_graph_template_items(1, 1, false);

		expect($this->conn->query('SELECT id, color_id, text_format FROM graph_templates_item WHERE id IN (30, 31) ORDER BY id')->fetchAll(PDO::FETCH_ASSOC))
			->toBe([
				['id' => 30, 'color_id' => '15', 'text_format' => 'New label'],
				['id' => 31, 'color_id' => '15', 'text_format' => 'New label'],
			]);
	});

	test('keeps each graph on its own data source and sequence', function () {
		$this->conn->exec('UPDATE graph_templates_item SET sequence = 9 WHERE id = 30');

		update_graph_template_items(1, 1, false);

		expect($this->conn->query('SELECT task_item_id, sequence FROM graph_templates_item WHERE id = 30')->fetch(PDO::FETCH_ASSOC))
			->toBe(['task_item_id' => 201, 'sequence' => 9]);
	});

	test('keeps the value of a column the template binds to a graph input', function () {
		$this->conn->exec("INSERT INTO graph_template_input (id, graph_template_id, column_name) VALUES (1, 1, 'color_id')");
		$this->conn->exec('INSERT INTO graph_template_input_defs VALUES (1, 1)');

		update_graph_template_items(1, 1, false);

		expect($this->conn->query('SELECT color_id, text_format FROM graph_templates_item WHERE id = 30')->fetch(PDO::FETCH_ASSOC))
			->toBe(['color_id' => '4', 'text_format' => 'New label']);
	});

	test('does not add an item to a graph that already has it', function () {
		update_graph_template_items(1, 1, true);

		expect((int) ($this->one)('SELECT COUNT(*) FROM graph_templates_item WHERE local_graph_id = 10'))->toBe(1)
			->and((int) ($this->one)('SELECT COUNT(*) FROM graph_templates_item WHERE local_graph_id = 11'))->toBe(1);
	});

	test('adds a new item to each graph of the template, resolving its data source per graph', function () {
		// template item 2 is new: graphs have no row for it. Data source "traffic_in"
		// exists as a template source (id 100) and once per local data source.
		$this->conn->exec("INSERT INTO graph_templates_item (id, hash, graph_template_id, sequence, color_id, text_format, graph_type_id, task_item_id) VALUES (2, 'h2', 1, 2, '9', 'Added', '4', 100)");
		$this->conn->exec("INSERT INTO data_template_rrd (id, data_template_id, local_data_id, local_data_template_rrd_id, data_source_name) VALUES
			(100, 5, 0, 0, 'traffic_in'),
			(201, 5, 50, 100, 'traffic_in'),
			(202, 5, 51, 100, 'traffic_in')");

		update_graph_template_items(1, 2, true);

		$added = $this->conn->query('SELECT local_graph_id, task_item_id, sequence, text_format FROM graph_templates_item WHERE local_graph_template_item_id = 2 ORDER BY local_graph_id')->fetchAll(PDO::FETCH_ASSOC);

		expect($added)->toBe([
			['local_graph_id' => 10, 'task_item_id' => 201, 'sequence' => 2, 'text_format' => 'Added'],
			['local_graph_id' => 11, 'task_item_id' => 202, 'sequence' => 2, 'text_format' => 'Added'],
		])->and((int) ($this->one)('SELECT COUNT(*) FROM graph_templates_item WHERE local_graph_id = 20'))->toBe(1);
	});

	test('stores zero, not an empty value, in a numeric column the template leaves empty', function (string $column) {
		$this->conn->exec("UPDATE graph_templates_item SET $column = 5 WHERE id = 30");

		update_graph_template_items(1, 1, true);

		$value = ($this->one)("SELECT $column FROM graph_templates_item WHERE id = 30");

		expect(in_array($value, [0, 0.0], true))->toBeTrue("$column holds " . var_export($value, true));
	})->with([
		'integer' => ['vdef_id'],
		'float'   => ['gradheight'],
		'decimal' => ['line_width'],
		'double'  => ['dash_offset'],
	]);

	test('keeps the value of a numeric column the template sets', function (string $column, string $value) {
		$this->conn->exec("UPDATE graph_templates_item SET $column = $value WHERE id = 1");

		update_graph_template_items(1, 1, true);

		expect((float) ($this->one)("SELECT $column FROM graph_templates_item WHERE id = 30"))->toBe((float) $value);
	})->with([
		'integer' => ['vdef_id', '3'],
		'float'   => ['gradheight', '1.5'],
		'decimal' => ['line_width', '2.5'],
		'double'  => ['dash_offset', '4.5'],
	]);

	test('gives an item added to a graph zero in a numeric column the template leaves empty', function (string $column) {
		$this->conn->exec("INSERT INTO graph_templates_item (id, hash, graph_template_id, sequence, color_id, text_format, graph_type_id, task_item_id) VALUES (2, 'h2', 1, 2, '9', 'Added', '4', 100)");

		update_graph_template_items(1, 2, true);

		$value = ($this->one)("SELECT $column FROM graph_templates_item WHERE local_graph_id = 10 AND local_graph_template_item_id = 2");

		expect(in_array($value, [0, 0.0], true))->toBeTrue("$column holds " . var_export($value, true));
	})->with([
		'integer' => ['vdef_id'],
		'float'   => ['gradheight'],
		'decimal' => ['line_width'],
		'double'  => ['dash_offset'],
	]);

	test('gives an item added to a graph the numeric values the template sets', function (string $column, string $value) {
		$this->conn->exec("INSERT INTO graph_templates_item (id, hash, graph_template_id, sequence, color_id, text_format, graph_type_id, task_item_id, $column) VALUES (2, 'h2', 1, 2, '9', 'Added', '4', 100, $value)");

		update_graph_template_items(1, 2, true);

		expect((float) ($this->one)("SELECT $column FROM graph_templates_item WHERE local_graph_id = 10 AND local_graph_template_item_id = 2"))->toBe((float) $value);
	})->with([
		'integer' => ['vdef_id', '3'],
		'float'   => ['gradheight', '1.5'],
		'decimal' => ['line_width', '2.5'],
		'double'  => ['dash_offset', '4.5'],
	]);

	test('does nothing for an item that is not in the template', function () {
		update_graph_template_items(1, 99, true);

		expect((int) ($this->one)('SELECT COUNT(*) FROM graph_templates_item'))->toBe(4);
	});
});

describe('graph_template_item_sources', function () {
	test('maps each template item to the data source row its graph uses', function () {
		$this->conn->exec("INSERT INTO data_template_rrd (id, data_template_id, local_data_id, local_data_template_rrd_id, data_source_name) VALUES
			(100, 5, 0, 0, 'in'), (101, 5, 0, 0, 'out'),
			(201, 5, 50, 100, 'in'), (202, 5, 50, 101, 'out')");
		$this->conn->exec('INSERT INTO graph_templates_item (id, local_graph_id, task_item_id) VALUES (1, 10, 201)');

		expect(graph_template_item_sources(10))->toBe([100 => 201, 101 => 202]);
	});

	test('answers zero for a template item two data sources of the graph could fill', function () {
		$this->conn->exec("INSERT INTO data_template_rrd (id, data_template_id, local_data_id, local_data_template_rrd_id, data_source_name) VALUES
			(100, 5, 0, 0, 'in'),
			(201, 5, 50, 100, 'in'), (202, 5, 51, 100, 'in')");
		$this->conn->exec('INSERT INTO graph_templates_item (id, local_graph_id, task_item_id) VALUES (1, 10, 201), (2, 10, 202)');

		expect(graph_template_item_sources(10))->toBe([100 => 0]);
	});

	test('falls back to the data source name only when a template is given', function () {
		$this->conn->exec("INSERT INTO data_template_rrd (id, data_template_id, local_data_id, local_data_template_rrd_id, data_source_name) VALUES
			(100, 5, 0, 0, 'in'), (101, 5, 0, 0, 'out'),
			(201, 5, 50, 100, 'in'), (299, 5, 50, 0, 'out')");
		$this->conn->exec('INSERT INTO graph_templates_item (id, local_graph_id, task_item_id) VALUES (1, 10, 201)');
		$this->conn->exec('INSERT INTO graph_templates_item (id, local_graph_id, graph_template_id, task_item_id) VALUES (2, 0, 1, 100), (3, 0, 1, 101)');

		expect(graph_template_item_sources(10))->toBe([100 => 201])
			->and(graph_template_item_sources(10, 1))->toBe([100 => 201, 101 => 299]);
	});

	test('is empty for a graph that draws no data source', function () {
		expect(graph_template_item_sources(404, 1))->toBe([]);
	});
});

describe('graph_template_has_override', function () {
	beforeEach(function () {
		$this->conn->exec('INSERT INTO graph_templates_graph (id, graph_template_id, local_graph_id, t_title, t_vertical_label) VALUES (1, 1, 0, \'\', \'\')');
	});

	test('is false for a template that locks every value', function () {
		expect(graph_template_has_override(1))->toBeFalse();
	});

	test('is true when the template lets a graph set a value of its own', function () {
		$this->conn->exec("UPDATE graph_templates_graph SET t_title = 'on'");

		expect(graph_template_has_override(1))->toBeTrue();
	});

	test('ignores a graph template that is another template or an actual graph', function () {
		$this->conn->exec("INSERT INTO graph_templates_graph (id, graph_template_id, local_graph_id, t_title) VALUES (2, 2, 0, 'on'), (3, 1, 40, 'on')");

		expect(graph_template_has_override(1))->toBeFalse();
	});

	test('is true when a graph input other than the data source lets graphs choose a value', function (string $column, bool $override) {
		$this->conn->exec("INSERT INTO graph_template_input (id, graph_template_id, column_name) VALUES (1, 1, '$column')");

		expect(graph_template_has_override(1))->toBe($override);
	})->with([
		'colour'           => ['color_id', true],
		'data source only' => ['task_item_id', false],
	]);

	describe('through the data template of a graph item', function () {
		beforeEach(function () {
			$this->conn->exec("INSERT INTO data_template (id, hash) VALUES (5, 'dt')");
			$this->conn->exec('INSERT INTO data_template_rrd (id, data_template_id, local_data_id) VALUES (100, 5, 0)');
			$this->conn->exec("INSERT INTO graph_templates_item (id, hash, graph_template_id, local_graph_id, task_item_id) VALUES (1, 'gi', 1, 0, 100)");
			$this->conn->exec("INSERT INTO data_template_data (id, data_template_id, local_data_id, t_name, t_active) VALUES (60, 5, 0, '', '')");
		});

		test('is false while the data template locks its values too', function () {
			expect(graph_template_has_override(1))->toBeFalse();
		});

		test('is true when the data template lets a data source set a value of its own', function () {
			$this->conn->exec("UPDATE data_template_data SET t_name = 'on'");

			expect(graph_template_has_override(1))->toBeTrue();
		});

		test('is true when the data template lets a data input value be set per data source', function () {
			$this->conn->exec("INSERT INTO data_input_fields (id, data_input_id, input_output) VALUES (1, 1, 'in'), (2, 1, 'out')");
			$this->conn->exec("INSERT INTO data_input_data (data_input_field_id, data_template_data_id, t_value, value) VALUES (2, 60, 'on', '')");

			expect(graph_template_has_override(1))->toBeFalse();

			$this->conn->exec("INSERT INTO data_input_data (data_input_field_id, data_template_data_id, t_value, value) VALUES (1, 60, 'on', '')");

			expect(graph_template_has_override(1))->toBeTrue();
		});
	});
});

describe('resequence_graphs_simple', function () {
	test('copies the template item order onto the graph items made from it', function () {
		$this->conn->exec('INSERT INTO graph_templates_item (id, graph_template_id, local_graph_id, sequence) VALUES (1, 1, 0, 3), (2, 1, 0, 1)');
		$this->conn->exec('INSERT INTO graph_templates_item (id, graph_template_id, local_graph_id, local_graph_template_item_id, sequence) VALUES (10, 1, 5, 1, 1), (11, 1, 5, 2, 2), (12, 2, 6, 99, 7)');

		resequence_graphs_simple(1);

		expect($this->conn->query('SELECT id, sequence FROM graph_templates_item WHERE local_graph_id > 0 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC))
			->toBe([['id' => 10, 'sequence' => 3], ['id' => 11, 'sequence' => 1], ['id' => 12, 'sequence' => 7]]);
	});
});

describe('parse_graph_template_id', function () {
	test('splits a template and output type choice and passes a plain id through', function (string $value, array $expected) {
		expect(parse_graph_template_id($value))->toBe($expected);
	})->with([
		'plain id'         => ['12', ['graph_template_id' => '12']],
		'with output type' => ['12_3', ['graph_template_id' => '12', 'output_type_id' => '3']],
	]);
});
