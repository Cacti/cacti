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
 * Cloning a data query of a device template must not change the original graph
 * templates, and the clone has to use its own data templates.  Lists of IDs
 * name the parts to include or to clone.
 *
 * CACTI_PROCESS_TEST_DSN (falling back to CACTI_TEST_MYSQL_DSN) names a
 * disposable server; the account needs CREATE DATABASE, and each test creates
 * and drops its own database.  Skips if no server is reachable.
 */

require_once __DIR__ . '/../Helpers/UnitStubs.php';
require_once dirname(__DIR__, 2) . '/include/vendor/autoload.php';

if (!defined('CACTI_WEB')) {
	define('CACTI_WEB', false);
}

foreach (['database', 'functions', 'api_data_source', 'api_graph', 'data_query', 'api_device'] as $library) {
	require_once dirname(__DIR__, 2) . '/lib/' . $library . '.php';
}

const CLONE_TEMPLATE_GLOBALS = ['database_sessions', 'database_hostname', 'database_port', 'database_default',
	'struct_graph', 'struct_graph_item', 'struct_data_source', 'struct_data_source_item', 'debug'];

beforeEach(function () {
	$this->saved = [];

	foreach (CLONE_TEMPLATE_GLOBALS as $name) {
		$this->saved[$name] = $GLOBALS[$name] ?? null;
	}

	$dsn = getenv('CACTI_PROCESS_TEST_DSN') ?: (getenv('CACTI_TEST_MYSQL_DSN') ?: 'mysql:host=127.0.0.1;port=33061');

	try {
		$this->db = new PDO($dsn, getenv('CACTI_TEST_MYSQL_USER') ?: 'root', getenv('CACTI_TEST_MYSQL_PASS') ?: 'root', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]);
	} catch (PDOException $e) {
		$this->db = null;
		test()->markTestSkipped('No MySQL/MariaDB test instance reachable at ' . $dsn . ': ' . $e->getMessage());
	}

	$this->database = 'cacti_clone_template_' . getmypid();
	$this->db->exec("DROP DATABASE IF EXISTS `$this->database`");
	$this->db->exec("CREATE DATABASE `$this->database`");
	$this->db->exec("USE `$this->database`");

	$schema = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');

	foreach (['settings', 'host_template', 'host_template_graph', 'host_template_snmp_query', 'snmp_query', 'snmp_query_graph', 'snmp_query_graph_rrd',
		'snmp_query_graph_rrd_sv', 'snmp_query_graph_sv', 'data_input', 'data_input_data', 'data_template', 'data_template_data', 'data_template_rrd',
		'graph_templates', 'graph_templates_graph', 'graph_templates_item', 'graph_template_input', 'graph_template_input_defs'] as $table) {
		preg_match('/^CREATE TABLE `?' . $table . '`? \(.*?;$/ms', $schema, $create);
		$this->db->exec($create[0]);
	}

	$GLOBALS['database_hostname']                                        = 'clone-template';
	$GLOBALS['database_port']                                            = 3306;
	$GLOBALS['database_default']                                         = $this->database;
	$GLOBALS['database_sessions']["clone-template:3306:$this->database"] = $this->db;
	$GLOBALS['struct_graph']                                             = ['title' => ['method' => 'textbox']];
	$GLOBALS['struct_graph_item']                                        = ['task_item_id' => ['method' => 'drop_sql'], 'sequence' => ['method' => 'view']];
	$GLOBALS['struct_data_source']                                       = ['name' => ['flags' => ''], 'data_source_path' => ['flags' => ''], 'data_input_id' => ['flags' => 'ALWAYSTEMPLATE']];
	$GLOBALS['struct_data_source_item']                                  = ['data_source_name' => [], 'rrd_maximum' => []];
	$GLOBALS['debug']                                                    = false;

	// device template 1 has graph templates 3 and 4, and data query 1 with the graph templates 1 and 2,
	// where graph template 1 serves two graph types;
	// 1, 2, 4 and 5 all use data template 1, and 2 also uses data template 2
	$this->db->exec("INSERT INTO data_input (id, hash, name) VALUES (1, 'di1', 'Get SNMP Data')");
	$this->db->exec("INSERT INTO host_template (id, hash, name) VALUES (1, 'ht1', 'Router'), (2, 'ht2', 'Other')");
	$this->db->exec("INSERT INTO graph_templates (id, hash, name) VALUES (1, 'gt1', 'Bits'), (2, 'gt2', 'Bytes'), (3, 'gt3', 'Uptime'), (4, 'gt4', 'Total'), (5, 'gt5', 'Elsewhere')");
	$this->db->exec('INSERT INTO graph_templates_graph (local_graph_id, graph_template_id) VALUES (0, 1), (0, 2), (0, 3), (0, 4), (0, 5)');
	$this->db->exec('INSERT INTO host_template_graph (host_template_id, graph_template_id) VALUES (1, 3), (1, 4), (2, 5)');
	$this->db->exec("INSERT INTO data_template (id, hash, name) VALUES (1, 'dt1', 'Traffic'), (2, 'dt2', 'Speed'), (3, 'dt3', 'Uptime'), (4, 'dt4', 'Unused')");
	$this->db->exec('INSERT INTO data_template_data (id, data_template_id, data_input_id) VALUES (1, 1, 1), (2, 2, 1), (3, 3, 1), (4, 4, 1)');
	$this->db->exec("INSERT INTO data_template_rrd (id, local_data_id, data_template_id, data_source_name) VALUES
		(1, 0, 1, 'in'), (2, 0, 1, 'out'), (3, 0, 2, 'speed'), (4, 0, 3, 'uptime'), (5, 0, 4, 'unused'), (11, 7, 1, 'in')");
	$this->db->exec("INSERT INTO graph_templates_item (local_graph_id, graph_template_id, hash, task_item_id, sequence) VALUES
		(0, 1, 'a', 1, 1), (0, 1, 'b', 2, 2), (0, 2, 'c', 1, 1), (0, 2, 'd', 2, 2), (0, 2, 'e', 3, 3), (0, 2, 'f', 0, 4),
		(0, 3, 'g', 4, 1), (0, 4, 'h', 1, 1), (0, 5, 'i', 1, 1), (9, 1, '', 11, 1)");
	$this->db->exec("INSERT INTO snmp_query (id, hash, name, data_input_id) VALUES (1, 'dq1', 'Interfaces', 1), (2, 'dq2', 'Disks', 1)");
	$this->db->exec('INSERT INTO host_template_snmp_query (host_template_id, snmp_query_id) VALUES (1, 1), (2, 2)');
	$this->db->exec("INSERT INTO snmp_query_graph (id, hash, snmp_query_id, name, graph_template_id) VALUES (1, 's1', 1, 'In/Out Bits', 1), (2, 's2', 1, 'In/Out Bytes', 2), (3, 's3', 1, 'In/Out Bits (64-bit)', 1)");
	$this->db->exec("INSERT INTO snmp_query_graph_rrd (snmp_query_graph_id, data_template_id, data_template_rrd_id, snmp_field_name) VALUES
		(1, 1, 1, 'ifInOctets'), (1, 1, 2, 'ifOutOctets'), (2, 1, 1, 'ifInOctets'), (2, 1, 2, 'ifOutOctets'), (2, 2, 3, 'ifSpeed'), (3, 1, 1, 'ifHCInOctets'), (3, 1, 2, 'ifHCOutOctets')");
	$this->db->exec("INSERT INTO snmp_query_graph_rrd_sv (hash, snmp_query_graph_id, data_template_id, sequence, field_name, text) VALUES ('v1', 1, 1, 1, 'name', '|query_ifName|'), ('v2', 2, 1, 1, 'name', '|query_ifName|'), ('v5', 3, 1, 1, 'name', '|query_ifName|')");
	$this->db->exec("INSERT INTO snmp_query_graph_sv (hash, snmp_query_graph_id, sequence, field_name, text) VALUES ('v3', 1, 1, 'title', '|query_ifAlias|'), ('v4', 2, 1, 'title', '|query_ifAlias|'), ('v6', 3, 1, 'title', '|query_ifAlias|')");

	/** @return array<int, string> one line for each row */
	$this->rows = fn (string $sql): array => array_map(static fn (array $row): string => implode(' ', $row), $this->db->query($sql)->fetchAll(PDO::FETCH_NUM));

	/** the graph templates with the data templates and data sources of their items */
	$this->items = fn (): array => ($this->rows)('SELECT gt.name, dt.name, r.data_source_name
		FROM graph_templates_item AS gi
		INNER JOIN graph_templates AS gt ON gt.id = gi.graph_template_id
		INNER JOIN data_template_rrd AS r ON r.id = gi.task_item_id
		INNER JOIN data_template AS dt ON dt.id = r.data_template_id
		WHERE gi.local_graph_id = 0
		ORDER BY gt.id, gi.sequence');

	/** the parts of a device template */
	$this->parts = fn (int $id): array => [
		($this->rows)("SELECT gt.name FROM host_template_graph AS h INNER JOIN graph_templates AS gt ON gt.id = h.graph_template_id WHERE h.host_template_id = $id ORDER BY gt.id"),
		($this->rows)("SELECT q.name FROM host_template_snmp_query AS h INNER JOIN snmp_query AS q ON q.id = h.snmp_query_id WHERE h.host_template_id = $id ORDER BY q.id"),
	];

	/** check the choice as the script does, and clone when there is no error */
	$this->clone = function (array $choice): array|int|bool {
		$words  = $choice + ['include_gt' => '', 'clone_gt' => '', 'include_dq' => '', 'clone_dq' => '', 'include_dt' => '', 'clone_dt' => ''];
		$suffix = '';
		$xml    = false;
		$script = false;

		ob_start();

		try {
			$found = api_clone_device_template_check_for_errors(1, '', $words['include_gt'], $words['clone_gt'], $words['include_dq'], $words['clone_dq'], $words['include_dt'], $words['clone_dt'], $suffix, $xml, $script);

			return $found['errors'] ?: api_clone_device_template(1, '', $words['include_gt'], $words['clone_gt'], $words['include_dq'], $words['clone_dq'], $words['include_dt'], $words['clone_dt'], $suffix, $xml, $script);
		} finally {
			ob_end_clean();
		}
	};

	$this->original = ($this->items)();
});

afterEach(function () {
	if ($this->db instanceof PDO) {
		$this->db->exec("DROP DATABASE IF EXISTS `$this->database`");
	}

	foreach ($this->saved as $name => $value) {
		$GLOBALS[$name] = $value;
	}
});

test('cloning a data query twice leaves the original as it is and connects each clone to its own data template', function () {
	$mapping = 'SELECT sq.name, sqg.name, dt.name, IF(r.data_template_id = m.data_template_id, r.data_source_name, "wrong"), m.snmp_field_name
		FROM snmp_query_graph_rrd AS m
		INNER JOIN snmp_query_graph AS sqg ON sqg.id = m.snmp_query_graph_id
		INNER JOIN snmp_query AS sq ON sq.id = sqg.snmp_query_id
		INNER JOIN data_template AS dt ON dt.id = m.data_template_id
		INNER JOIN data_template_rrd AS r ON r.id = m.data_template_rrd_id
		WHERE sq.name = %s ORDER BY sqg.name, dt.id DESC, r.id';
	$before  = ($this->rows)(sprintf($mapping, '"Interfaces"'));

	foreach (['(1)', '(2)'] as $number) {
		$clone = ($this->clone)(['include_gt' => 'all', 'clone_dq' => 'all', 'include_dt' => 'all']);

		expect(($this->parts)($clone))->toBe([['Uptime', 'Total'], ["Interfaces $number"]])
			->and(array_slice(($this->items)(), 0, count($this->original)))->toBe($this->original)
			->and(array_slice(($this->items)(), -5))->toBe([
				"Bits $number Traffic $number in", "Bits $number Traffic $number out",
				"Bytes $number Traffic $number in", "Bytes $number Traffic $number out", "Bytes $number Speed speed",
			])
			->and(($this->rows)(sprintf($mapping, "'Interfaces $number'")))->toBe([
				"Interfaces $number In/Out Bits Traffic $number in ifInOctets", "Interfaces $number In/Out Bits Traffic $number out ifOutOctets",
				"Interfaces $number In/Out Bits (64-bit) Traffic $number in ifHCInOctets", "Interfaces $number In/Out Bits (64-bit) Traffic $number out ifHCOutOctets",
				"Interfaces $number In/Out Bytes Traffic $number in ifInOctets", "Interfaces $number In/Out Bytes Traffic $number out ifOutOctets",
				"Interfaces $number In/Out Bytes Speed speed ifSpeed",
			])
			->and(($this->rows)("SELECT sqg.name, dt.name, v.text FROM snmp_query_graph_rrd_sv AS v INNER JOIN data_template AS dt ON dt.id = v.data_template_id INNER JOIN snmp_query_graph AS sqg ON sqg.id = v.snmp_query_graph_id INNER JOIN snmp_query AS sq ON sq.id = sqg.snmp_query_id WHERE sq.name = 'Interfaces $number' ORDER BY sqg.name"))->toBe([
				"In/Out Bits Traffic $number |query_ifName|", "In/Out Bits (64-bit) Traffic $number |query_ifName|", "In/Out Bytes Traffic $number |query_ifName|",
			])
			->and(($this->rows)("SELECT sqg.name, v.text FROM snmp_query_graph_sv AS v INNER JOIN snmp_query_graph AS sqg ON sqg.id = v.snmp_query_graph_id INNER JOIN snmp_query AS sq ON sq.id = sqg.snmp_query_id WHERE sq.name = 'Interfaces $number' ORDER BY sqg.name"))->toBe([
				'In/Out Bits |query_ifAlias|', 'In/Out Bits (64-bit) |query_ifAlias|', 'In/Out Bytes |query_ifAlias|',
			])
			->and(($this->rows)("SELECT sqg.name, gt.name FROM snmp_query_graph AS sqg INNER JOIN graph_templates AS gt ON gt.id = sqg.graph_template_id INNER JOIN snmp_query AS sq ON sq.id = sqg.snmp_query_id WHERE sq.name = 'Interfaces $number' ORDER BY sqg.name"))->toBe([
				"In/Out Bits Bits $number", "In/Out Bits (64-bit) Bits $number", "In/Out Bytes Bytes $number",
			]);
	}

	expect(($this->rows)(sprintf($mapping, '"Interfaces"')))->toBe($before)
		->and(($this->rows)('SELECT task_item_id FROM graph_templates_item WHERE local_graph_id = 9'))->toBe(['11']);
});

test('a query without graph types links the cloned query to the new device template', function () {
	$this->db->exec('DELETE FROM snmp_query_graph WHERE snmp_query_id = 1');

	$clone = ($this->clone)(['clone_dq' => '1']);

	expect($clone)->toBeInt()
		->and(($this->parts)($clone)[1])->toBe(['Interfaces (1)'])
		->and(($this->parts)(1)[1])->toBe(['Interfaces']);
});

test('a failed query copy never links a zero query ID', function () {
	$this->db->exec("CREATE TRIGGER reject_query BEFORE INSERT ON snmp_query FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'query copy refused'");

	expect(($this->clone)(['clone_dq' => '1']))->toBeFalse()
		->and(($this->rows)('SELECT snmp_query_id FROM host_template_snmp_query ORDER BY host_template_id'))->toBe(['1', '2'])
		->and(($this->rows)('SELECT id FROM snmp_query_graph ORDER BY id'))->toBe(['1', '2', '3']);
});

test('a graph template of two data queries is cloned once for both', function () {
	$this->db->exec('INSERT INTO host_template_snmp_query (host_template_id, snmp_query_id) VALUES (1, 2)');
	$this->db->exec("INSERT INTO snmp_query_graph (id, hash, snmp_query_id, name, graph_template_id) VALUES (4, 's4', 2, 'Disk Bits', 1)");
	$this->db->exec("INSERT INTO snmp_query_graph_rrd (snmp_query_graph_id, data_template_id, data_template_rrd_id, snmp_field_name) VALUES (4, 1, 1, 'dskIn')");

	expect(($this->clone)(['include_gt' => 'all', 'clone_dq' => 'all', 'include_dt' => 'all']))->toBeInt()
		->and(($this->rows)("SELECT sq.name, sqg.name, gt.name FROM snmp_query_graph AS sqg INNER JOIN graph_templates AS gt ON gt.id = sqg.graph_template_id INNER JOIN snmp_query AS sq ON sq.id = sqg.snmp_query_id WHERE sq.name LIKE '%(1)' ORDER BY sq.id, sqg.name"))->toBe([
			'Interfaces (1) In/Out Bits Bits (1)', 'Interfaces (1) In/Out Bits (64-bit) Bits (1)', 'Interfaces (1) In/Out Bytes Bytes (1)', 'Disks (1) Disk Bits Bits (1)',
		])
		->and(array_slice(($this->items)(), 0, count($this->original)))->toBe($this->original);
});

test('cloned graph templates and data templates belong together', function () {
	$clone = ($this->clone)(['clone_gt' => 'all', 'include_dq' => 'all', 'clone_dt' => 'all']);

	expect(($this->parts)($clone))->toBe([['Uptime (1)', 'Total (1)'], ['Interfaces']])
		->and(array_diff(($this->items)(), $this->original))->toHaveCount(2)->toContain('Uptime (1) Uptime (1) uptime', 'Total (1) Traffic (1) in')
		->and(array_diff($this->original, ($this->items)()))->toBe([]);
});

test('a list of IDs selects the parts', function (array $choice, array $parts) {
	$all = ['gt' => 'all', 'dq' => 'all', 'dt' => 'all'];

	foreach (array_keys($choice) as $option) {
		unset($all[substr($option, -2)]);
	}

	foreach ($all as $kind => $value) {
		$choice["include_$kind"] = $value;
	}

	expect(($this->parts)(($this->clone)($choice)))->toBe($parts)
		->and(array_diff($this->original, ($this->items)()))->toBe([]);
})->with([
	'include one graph template'        => [['include_gt' => '4'], [['Total'], ['Interfaces']]],
	'include two graph templates'       => [['include_gt' => '4,3'], [['Uptime', 'Total'], ['Interfaces']]],
	'clone one graph template'          => [['clone_gt' => '3'], [['Uptime (1)'], ['Interfaces']]],
	'include one, clone the other'      => [['include_gt' => '4', 'clone_gt' => '3'], [['Total', 'Uptime (1)'], ['Interfaces']]],
	'include a data query'              => [['include_dq' => '1'], [['Uptime', 'Total'], ['Interfaces']]],
	'clone a data query'                => [['clone_dq' => '1'], [['Uptime', 'Total'], ['Interfaces (1)']]],
	'include the data templates'        => [['include_dt' => '1,3'], [['Uptime', 'Total'], ['Interfaces']]],
	'include one, clone the other data' => [['include_dt' => '3', 'clone_dt' => '1'], [['Uptime', 'Total'], ['Interfaces']]],
]);

test('a list with a wrong ID is refused before anything is written', function (string $kind, string $name, int $known, int $elsewhere) {
	foreach (['include' => 'included', 'clone' => 'cloned'] as $option => $word) {
		foreach (['0', '-1', 'x', '%s', '', ' 1', $known . '.0'] as $bad) {
			expect(($this->clone)(["{$option}_$kind" => "$known,$bad"]))->toContain("FATAL: $name to be $word $bad is not numeric");
		}

		foreach (['99', (string) $elsewhere] as $bad) {
			expect(($this->clone)(["{$option}_$kind" => "$known,$bad"]))->toContain("FATAL: $name to be $word $bad does not exist in Device Template");
		}
	}

	expect(($this->rows)('SELECT COUNT(*) FROM host_template'))->toBe(['2'])
		->and(($this->items)())->toBe($this->original);
})->with([
	['gt', 'Graph Template', 3, 5],
	['dq', 'Data Query', 1, 2],
	['dt', 'Data Template', 1, 4],
]);
