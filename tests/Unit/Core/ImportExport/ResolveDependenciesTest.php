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
 * An export must carry everything the exported object needs, or the file
 * cannot be imported on another system. resolve_dependencies() walks from a
 * template to the data templates, CDEFs, VDEFs, GPRINT presets, data input
 * methods, profiles and data queries it uses.
 */

require_once dirname(__DIR__, 3) . '/Fixtures/Core/TemplateExchangeFixture.php';
require_once dirname(__DIR__, 4) . '/lib/export.php';
require_once dirname(__DIR__, 4) . '/lib/import.php';

beforeEach(function (): void {
	$this->conn  = new TemplateExchangePDO();
	$this->prior = template_exchange_wire($this->conn);

	$this->conn->exec('CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, graph_template_id INTEGER, local_graph_id INTEGER DEFAULT 0, task_item_id INTEGER DEFAULT 0, cdef_id INTEGER DEFAULT 0, vdef_id INTEGER DEFAULT 0, gprint_id INTEGER DEFAULT 0)');
	$this->conn->exec('CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY, data_template_id INTEGER)');
	$this->conn->exec('CREATE TABLE data_template_data (id INTEGER PRIMARY KEY, data_template_id INTEGER, local_data_id INTEGER DEFAULT 0, data_input_id INTEGER DEFAULT 0, data_source_profile_id INTEGER DEFAULT 0)');
	$this->conn->exec('CREATE TABLE cdef_items (id INTEGER PRIMARY KEY, cdef_id INTEGER, type INTEGER, value TEXT)');
	$this->conn->exec('CREATE TABLE snmp_query (id INTEGER PRIMARY KEY, data_input_id INTEGER DEFAULT 0)');
	$this->conn->exec('CREATE TABLE snmp_query_graph (id INTEGER PRIMARY KEY, snmp_query_id INTEGER, graph_template_id INTEGER DEFAULT 0)');
	$this->conn->exec('CREATE TABLE host_template_graph (host_template_id INTEGER, graph_template_id INTEGER)');
	$this->conn->exec('CREATE TABLE host_template_snmp_query (host_template_id INTEGER, snmp_query_id INTEGER)');

	// the plugin hook looks plugins up by name; no plugin is installed
	$this->conn->exec('CREATE TABLE plugin_hooks (id INTEGER PRIMARY KEY, name TEXT, hook TEXT, file TEXT, function TEXT, status INTEGER)');
	$this->conn->exec('CREATE TABLE plugin_config (id INTEGER PRIMARY KEY, directory TEXT, name TEXT, status INTEGER, author TEXT, webpage TEXT, version TEXT, capabilities TEXT)');
});

afterEach(function (): void {
	template_exchange_restore($this->prior);
});

describe('resolve_dependencies of a graph template', function () {
	test('records the template itself and nothing else when it uses no shared object', function () {
		$this->conn->exec('INSERT INTO graph_templates_item (id, graph_template_id) VALUES (1, 4)');

		expect(resolve_dependencies('graph_template', 4, []))->toBe(['graph_template' => [4 => 4]]);
	});

	test('follows its data source to the data template, data input method and profile', function () {
		$this->conn->exec('INSERT INTO data_template_rrd (id, data_template_id) VALUES (10, 7)');
		$this->conn->exec('INSERT INTO data_template_data (id, data_template_id, data_input_id, data_source_profile_id) VALUES (1, 7, 3, 2)');
		$this->conn->exec('INSERT INTO graph_templates_item (id, graph_template_id, task_item_id) VALUES (1, 4, 10)');

		$deps = resolve_dependencies('graph_template', 4, []);

		expect($deps['graph_template'])->toBe([4 => 4])
			->and($deps['data_template'])->toBe([7 => 7])
			->and($deps['data_input_method'])->toBe([3 => 3])
			->and($deps['data_source_profile'])->toBe([2 => 2]);
	});

	test('follows the VDEF and GPRINT preset of its items, once each', function () {
		$this->conn->exec('INSERT INTO graph_templates_item (id, graph_template_id, vdef_id, gprint_id) VALUES (1, 4, 6, 8), (2, 4, 6, 8), (3, 4, 0, 0)');

		$deps = resolve_dependencies('graph_template', 4, []);

		expect($deps['vdef'])->toBe([6 => 6])
			->and($deps['gprint_preset'])->toBe([8 => 8]);
	});

	test('ignores items of an actual graph and of other templates', function () {
		$this->conn->exec('INSERT INTO graph_templates_item (id, graph_template_id, local_graph_id, vdef_id) VALUES (1, 4, 99, 6), (2, 5, 0, 7)');

		expect(resolve_dependencies('graph_template', 4, []))->toBe(['graph_template' => [4 => 4]]);
	});

	test('includes a CDEF a graph item uses', function () {
		$this->conn->exec('INSERT INTO graph_templates_item (id, graph_template_id, cdef_id) VALUES (1, 4, 1), (2, 4, 1)');
		$this->conn->exec("INSERT INTO cdef_items (id, cdef_id, type, value) VALUES (1, 1, 4, 'CURRENT_DATA_SOURCE')");

		expect(resolve_dependencies('graph_template', 4, [])['cdef'])->toBe([1 => 1]);
	});

	test('does not walk an object the caller already resolved', function () {
		$this->conn->exec('INSERT INTO data_template_rrd (id, data_template_id) VALUES (10, 7)');
		$this->conn->exec('INSERT INTO data_template_data (id, data_template_id, data_input_id) VALUES (1, 7, 3)');
		$this->conn->exec('INSERT INTO graph_templates_item (id, graph_template_id, task_item_id) VALUES (1, 4, 10)');

		$deps = resolve_dependencies('graph_template', 4, ['data_template' => [7 => 7]]);

		expect($deps)->not->toHaveKey('data_input_method')
			->and($deps['data_template'])->toBe([7 => 7]);
	});
});

describe('resolve_dependencies of a data query and a device template', function () {
	test('a data query carries its data input method and the graph templates it maps', function () {
		$this->conn->exec('INSERT INTO snmp_query (id, data_input_id) VALUES (2, 9)');
		$this->conn->exec('INSERT INTO snmp_query_graph (id, snmp_query_id, graph_template_id) VALUES (1, 2, 4), (2, 2, 4), (3, 2, 0)');
		$this->conn->exec('INSERT INTO graph_templates_item (id, graph_template_id, vdef_id) VALUES (1, 4, 6)');

		$deps = resolve_dependencies('data_query', 2, []);

		expect($deps['data_input_method'])->toBe([9 => 9])
			->and($deps['graph_template'])->toBe([4 => 4])
			->and($deps['vdef'])->toBe([6 => 6])
			->and($deps['data_query'])->toBe([2 => 2]);
	});

	test('a device template carries its graph templates and data queries with theirs', function () {
		$this->conn->exec('INSERT INTO host_template_graph VALUES (1, 4), (1, 0)');
		$this->conn->exec('INSERT INTO host_template_snmp_query VALUES (1, 2), (2, 77)');
		$this->conn->exec('INSERT INTO snmp_query (id, data_input_id) VALUES (2, 9)');
		$this->conn->exec('INSERT INTO snmp_query_graph (id, snmp_query_id, graph_template_id) VALUES (1, 2, 5)');

		$deps = resolve_dependencies('host_template', 1, []);

		expect($deps['host_template'])->toBe([1 => 1])
			->and(array_keys($deps['graph_template']))->toEqualCanonicalizing([4, 5])
			->and($deps['data_query'])->toBe([2 => 2])
			->and($deps['data_input_method'])->toBe([9 => 9]);
	});
});

describe('xml_character_encode', function () {
	test('escapes what would break the XML document', function (mixed $text, string $encoded) {
		expect(xml_character_encode($text))->toBe($encoded);
	})->with([
		'markup'      => ['<a href="x">&</a>', '&lt;a href=&quot;x&quot;&gt;&amp;&lt;/a&gt;'],
		'plain'       => ['Traffic', 'Traffic'],
		'apostrophe'  => ["it's", 'it&apos;s'],
		'number'      => [42, '42'],
		'empty'       => ['', ''],
		'null column' => [null, ''],
	]);

	test('round trips through the importer decoder', function (string $text) {
		expect(xml_character_decode(xml_character_encode($text)))->toBe($text);
	})->with([
		'markup' => ['<path_cacti>/x?a=1&b=2'],
		'quotes' => ['"double" quotes'],
	]);
});
