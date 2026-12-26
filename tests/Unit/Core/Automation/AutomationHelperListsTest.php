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

require_once dirname(__DIR__, 3) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 4) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 4) . '/lib/database.php';
require_once dirname(__DIR__, 4) . '/lib/api_automation.php';

describe('automation_type_to_table', function () : void {
	it('maps each automation object type to its table', function (string $type, string $table) : void {
		expect(automation_type_to_table($type))->toBe($table);
	})->with([
		'network'       => ['network', 'automation_networks'],
		'device'        => ['device', 'automation_templates'],
		'device rules'  => ['device_rules', 'automation_templates_rules'],
		'graph'         => ['graph', 'automation_graph_rules'],
		'graph items'   => ['graph_items', 'automation_graph_rule_items'],
		'tree'          => ['tree', 'automation_tree_rules'],
		'tree items'    => ['tree_items', 'automation_tree_rule_items'],
		'snmp'          => ['snmp', 'automation_snmp'],
		'snmp items'    => ['snmp_items', 'automation_snmp_items'],
	]);

	it('returns an empty name for a type it does not know', function (string $type) : void {
		expect(automation_type_to_table($type))->toBe('');
	})->with([
		'unknown'          => 'host',
		'empty'            => '',
		'wrong case'       => 'Network',
		'sql in the type'  => 'network; DROP TABLE host',
	]);
});

describe('hash and id lookups', function () : void {
	beforeEach(function () : void {
		global $database_sessions, $database_hostname, $database_port, $database_default;

		$this->saved = [$database_sessions, $database_hostname, $database_port, $database_default];

		$database_hostname = 'automation-lists';
		$database_port     = 0;
		$database_default  = 'automation-lists';

		$this->db = new PDO('sqlite::memory:');
		$this->db->exec('CREATE TABLE automation_networks (id INTEGER PRIMARY KEY, hash TEXT)');
		$this->db->exec("INSERT INTO automation_networks VALUES (3, 'aaaa'), (4, 'bbbb')");

		$database_sessions = ["$database_hostname:$database_port:$database_default" => $this->db];
	});

	afterEach(function () : void {
		global $database_sessions, $database_hostname, $database_port, $database_default;

		[$database_sessions, $database_hostname, $database_port, $database_default] = $this->saved;
	});

	it('finds the hash of an object by id and the id of an object by hash', function () : void {
		expect(automation_id_to_hash('network', 4))->toBe('bbbb')
			->and((int) automation_hash_to_id('network', 'aaaa'))->toBe(3);
	});

	it('finds nothing for an id or hash that is not stored', function () : void {
		expect(automation_id_to_hash('network', 99))->toBeFalse()
			->and(automation_hash_to_id('network', 'zzzz'))->toBeFalse();
	});

	it('does not query for an unknown type', function () : void {
		expect(automation_id_to_hash('host', 3))->toBeFalse()
			->and(automation_hash_to_id('host', 'aaaa'))->toBeFalse();
	});

	it('treats a hash as data, never as SQL', function () : void {
		expect(automation_hash_to_id('network', "x' OR '1'='1"))->toBeFalse();
	});
});

describe('array_to_list', function () : void {
	it('joins one column of each row into a parenthesised SQL list', function (array $rows, string $expected) : void {
		expect(array_to_list($rows, 'id'))->toBe($expected);
	})->with([
		'one row'               => [[['id' => 7]], '(7)'],
		'three rows'            => [[['id' => 1], ['id' => 2], ['id' => 3]], '(1,2,3)'],
		'zero is a value'       => [[['id' => 5], ['id' => 0]], '(5,0)'],
		'ignores other columns' => [[['id' => 1, 'name' => 'x'], ['id' => 2, 'name' => 'y']], '(1,2)'],
	]);

	it('drops an empty trailing row', function () : void {
		expect(array_to_list([['id' => 1], ['id' => 2], []], 'id'))->toBe('(1,2)');
	});

	it('returns an empty string for an empty list', function () : void {
		expect(array_to_list([], 'id'))->toBe('');
	});
});

describe('array_minus', function () : void {
	it('removes the named keys and keeps the rest in order', function () : void {
		expect(array_minus(['a' => 1, 'b' => 2, 'c' => 3], ['b']))->toBe(['a' => 1, 'c' => 3]);
	});

	it('ignores names that are not keys and returns the array when nothing is excluded', function () : void {
		expect(array_minus(['a' => 1], ['zz']))->toBe(['a' => 1])
			->and(array_minus(['a' => 1], []))->toBe(['a' => 1]);
	});
});

describe('automation_string_replace', function () : void {
	it('replaces case-insensitively and expands back references', function () : void {
		expect(automation_string_replace('(\d+) Mbps', 'Speed $1', 'link 100 mbps'))->toBe(['link Speed 100']);
	});

	it('splits the result on a literal backslash-n and drops empty parts', function () : void {
		expect(automation_string_replace('x', 'a\nb\n\nc', 'x'))->toBe(['a', 'b', 'c']);
	});

	it('returns no lines for an empty result', function () : void {
		expect(automation_string_replace('x', '', 'x'))->toBe([]);
	});
});
