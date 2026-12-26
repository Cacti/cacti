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
 * Two places in lib/api_automation.php wrap a stored name in backticks and use
 * it as an identifier. Backticks quote an identifier; they do not escape one,
 * so a name holding a backtick closes the quoting instead of being contained
 * by it. build_rule_item_filter() guarded this on 1.2.x and the guard was lost
 * on the way to develop; build_graph_object_sql_having() never had one.
 *
 * The filter values beside them are handled by db_qstr() and are not at issue.
 */

require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once CACTI_PATH_LIBRARY . '/database.php';
require_once CACTI_PATH_LIBRARY . '/functions.php';
require_once CACTI_PATH_LIBRARY . '/api_automation.php';

/**
 * Run a body against an in-memory database that stands in for the Cacti one.
 */
function automation_identifier_database(array $schema, callable $body) : void {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$session = "$database_hostname:$database_port:$database_default";
	$prior   = $database_sessions[$session] ?? null;
	$conn    = new FakeMySQLPDO();

	foreach ($schema as $statement) {
		$conn->exec($statement);
	}

	$database_sessions[$session] = $conn;

	try {
		$body($conn);
	} finally {
		if ($prior === null) {
			unset($database_sessions[$session]);
		} else {
			$database_sessions[$session] = $prior;
		}
	}
}

/**
 * Render one rule item through build_rule_item_filter().
 */
function automation_identifier_rule_filter(string $field, string $pattern = 'x') : string {
	global $automation_op_array, $automation_oper;

	if (!isset($automation_op_array, $automation_oper)) {
		require CACTI_PATH_INCLUDE . '/global_arrays.php';
	}

	return trim(build_rule_item_filter([[
		'operation' => AUTOMATION_OPER_NULL,
		'field'     => $field,
		'operator'  => AUTOMATION_OP_CONTAINS,
		'pattern'   => $pattern,
	]]));
}

test('the column sanitiser removes the character that closes an identifier', function () {
	expect(sanitize_sql_column('if`Descr', ''))->toBe('ifDescr')
		->and(sanitize_sql_column('`', ''))->toBe('')
		->and(sanitize_sql_column('ifDescr', ''))->toBe('ifDescr');
});

test('the rule item filter confines each part of the stored field name', function () {
	// a backtick cannot close the quoting around the identifier
	expect(automation_identifier_rule_filter('h.if`Descr`; DROP TABLE host; -- '))->toStartWith('`h`.`ifDescrDROPTABLEhost` LIKE ')
		->and(automation_identifier_rule_filter('h.hostname'))->toStartWith('`h`.`hostname` LIKE ')
		->and(automation_identifier_rule_filter('if`Descr'))->toStartWith('`ifDescr` LIKE ');

	// every part is confined on its own, so a part that sanitises away empties the item
	// instead of rendering an empty identifier
	expect(automation_identifier_rule_filter('a.'))->toBe('1 = 0')
		->and(automation_identifier_rule_filter('.a'))->toBe('1 = 0')
		->and(automation_identifier_rule_filter('a..b'))->toBe('1 = 0')
		->and(automation_identifier_rule_filter('`'))->toBe('1 = 0')
		->and(automation_identifier_rule_filter('`.`'))->toBe('1 = 0');

	// a whole-name sanitiser would let the dot through and render an empty segment
	expect(automation_identifier_rule_filter('a.'))->not->toContain('``');
});

test('a trailing dot would have produced an empty identifier segment', function () {
	// what the whole-name form used to yield
	$whole = sanitize_sql_column('a.', 'id');

	expect($whole)->toBe('a.')
		->and(explode('.', $whole))->toBe(['a', '']);

	// the per-part form renders no identifier for the same input
	expect(automation_identifier_rule_filter('a.'))->toBe('1 = 0');
});

test('the having clause confines each part of the field name', function () {
	$schema = ['CREATE TABLE host_snmp_cache (host_id INTEGER, snmp_query_id INTEGER, field_name TEXT, field_value TEXT)'];

	automation_identifier_database($schema, function (PDO $conn): void {
		$conn->exec("INSERT INTO host_snmp_cache VALUES (1, 7, 'ifDescr', 'eth0'), (1, 7, 'if`Alias`; DROP TABLE host; -- ', 'x'), (1, 7, 'a.', 'y')");

		$having = build_graph_object_sql_having(['snmp_query_id' => 7], 'eth');

		// the backtick is dropped from the second name, and the field ending in a dot is skipped
		expect($having)->toContain('`ifDescr` LIKE')
			->and($having)->toContain('`ifAliasDROPTABLEhost` LIKE')
			->and($having)->not->toContain('``')
			->and($having)->not->toContain('`a`');
	});
});

test('a field that sanitises away produces a false HAVING predicate', function () {
	$schema = ['CREATE TABLE host_snmp_cache (host_id INTEGER, snmp_query_id INTEGER, field_name TEXT, field_value TEXT)'];

	automation_identifier_database($schema, function (PDO $conn): void {
		$conn->exec("INSERT INTO host_snmp_cache VALUES (1, 7, '`', 'x'), (1, 7, 'a.', 'y')");

		expect(build_graph_object_sql_having(['snmp_query_id' => 7], 'eth'))->toBe(' HAVING (1 = 0)')
			// no filter text means no clause at all
			->and(build_graph_object_sql_having(['snmp_query_id' => 7], ''))->toBe('');
	});
});

test('the two device filters cast before interpolating', function () {
	$schema = [
		'CREATE TABLE host_snmp_cache (host_id INTEGER, snmp_query_id INTEGER, field_name TEXT, field_value TEXT)',
		'CREATE TABLE automation_match_rule_items (id INTEGER PRIMARY KEY, rule_id INTEGER, rule_type INTEGER, sequence INTEGER, operation INTEGER, field TEXT, operator INTEGER, pattern TEXT)',
		'CREATE TABLE sites (id INTEGER PRIMARY KEY, name TEXT, disabled TEXT)',
	];

	$saved = $_REQUEST;

	automation_identifier_database($schema, function () use (&$sql): void {
		$_REQUEST = ['filter' => '', 'rows' => '30', 'page' => '1', 'host_id' => '5 OR 1=1', 'template_id' => '9; DROP TABLE host'];

		$sql = automation_get_matching_graphs_sql(['id' => 1], 1)['rows_query'];
	});

	$_REQUEST = $saved;

	expect($sql)->toContain(' gl.host_id = 5')
		->and($sql)->toContain(' gtg.graph_template_id = 9')
		->and($sql)->not->toContain('OR 1=1')
		->and($sql)->not->toContain('DROP TABLE');
});
