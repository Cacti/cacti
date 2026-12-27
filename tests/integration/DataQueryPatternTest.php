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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Data query resource patterns, value rewriting and archive table cleanup
 * against a disposable MariaDB database.
 *
 * Requires CACTI_DQ_DB_PORT and a database named cacti_dq_test; see
 * tests/Helpers/DataQueryHarness.php. Runs through
 * tests/phpunit-data-query-integration.xml.
 */

namespace Cacti\Test\DataQuery;

require_once dirname(__DIR__) . '/Helpers/DataQueryHarness.php';

beforeEach(function () {
	if (!getenv('CACTI_DQ_DB_PORT')) {
		$this->markTestSkipped('Set CACTI_DQ_DB_PORT for an isolated cacti_dq_test MariaDB database');
	}

	reset_fixture();
	rewrite_snmp_enum_value(null);

	// a malformed pattern only raises a warning, so make it fail the test
	set_error_handler(static function (int $level, string $message) : bool {
		if (!(error_reporting() & $level)) {
			return true;
		}

		throw new \ErrorException($message, 0, $level);
	}, E_WARNING);
});

afterEach(function () {
	restore_error_handler();
});

/**
 * Discovers one walked or fetched field for two interfaces whose names hold a slash.
 *
 * @param array $field The field settings from the data query resource.
 * @param array $query The settings of the data query itself.
 *
 * @return array The cached field value of each index.
 */
function discover_field(array $field, array $query = []) : array {
	$GLOBALS['xml'] = $query + ['oid_index' => '.1.2.1', 'index_order' => 'ifName', 'fields' => [
		'ifName' => $field + ['direction' => 'input', 'method' => 'walk', 'source' => 'value', 'oid' => '.1.2.2'],
	]];
	$GLOBALS['benchmark_walks'] = [
		'.1.2.1' => ['.1.2.1.1' => '1', '.1.2.1.2' => '2'],
		'.1.2.2' => ['.1.2.2.1' => 'Gi0/1', '.1.2.2.2' => 'Te1/2'],
	];
	$GLOBALS['dq_get_values'] = ['.1.2.2.1' => 'Gi0/1', '.1.2.2.2' => 'Te1/2'];

	query_snmp_host(1, 1);

	return sql("SELECT snmp_index, field_value FROM host_snmp_cache WHERE field_name='ifName' AND present=1 ORDER BY snmp_index")->fetchAll(\PDO::FETCH_KEY_PAIR);
}

test('a resource pattern may hold a slash, escaped or not', function (array $field, array $expected) {
	expect(discover_field($field))->toBe($expected);
})->with([
	'walked value'          => [['source' => 'VALUE/REGEXP:^[A-Z][a-z]([0-9]+/[0-9]+)$'], [1 => '0/1', 2 => '1/2']],
	'walked value, escaped' => [['source' => 'VALUE/REGEXP:^[A-Z][a-z]([0-9]+\/[0-9]+)$'], [1 => '0/1', 2 => '1/2']],
	'fetched value'         => [['method' => 'get', 'source' => 'VALUE/REGEXP:^[A-Z][a-z]([0-9]+/[0-9]+)$'], [1 => '0/1', 2 => '1/2']],
	'part of the OID'       => [['method' => 'get', 'rewrite_index' => '|index|', 'source' => 'OID/REGEXP:^.*\.([0-9]+)$'], [1 => '1', 2 => '2']],
	'part of the OID, hex'  => [['method' => 'get', 'rewrite_index' => '|index|', 'source' => 'OID2HEX/REGEXP:^.*\.([0-9]+)$'], [1 => '01', 2 => '02']],
	'rewritten OID'         => [['method' => 'get', 'oid' => '.1.2.9', 'oid_rewrite_pattern' => 'OID/REGEXP:^\.1\.2\.9', 'oid_rewrite_replacement' => '.1.2.2'], [1 => 'Gi0/1', 2 => 'Te1/2']],
	'escaped backslash'     => [['source' => 'VALUE/REGEXP:^(.*?)(?:\\\\|/)[0-9]+$'], [1 => 'Gi0', 2 => 'Te1']],
]);

test('an index filter pattern may hold a slash', function () {
	expect(discover_field([], ['value_index_parse' => 'VALUE/REGEXP:^(?:1|Gi0/1)$']))->toBe([1 => 'Gi0/1']);
});

test('a field may name its own index pattern', function (string $pattern) {
	expect(discover_field(['oid_index_parse' => $pattern]))->toBe([1 => 'Gi0/1', 2 => 'Te1/2']);
})->with([
	'with the OID/REGEXP prefix' => ['OID/REGEXP:.*\.([0-9]+)$'],
	'as a complete expression'   => ['/.*\.([0-9]+)$/'],
]);

test('rewrite_value rules match and replace as documented', function (string $match, string $replace, string $expected) {
	expect(rewrite_snmp_enum_value('ifName', 'Gi0/1', [['match' => $match, 'replace' => $replace]]))->toBe($expected);
})->with([
	'REGEXP'                        => ['REGEXP:^Gi(.*)$', 'Port \1', 'Port 0/1'],
	'REGEXP without a match'        => ['REGEXP:^gi(.*)$', 'Port \1', 'Gi0/1'],
	'REGEXP with a slash'           => ['REGEXP:^Gi([0-9]+)/([0-9]+)$', '\1-\2', '0-1'],
	'REGEXPNC'                      => ['REGEXPNC:^gi(.*)$', 'Port \1', 'Port 0/1'],
	'REGEXPNC with a slash'         => ['REGEXPNC:^gi0/(.*)$', 'Port \1', 'Port 1'],
	'REGEXPNC with an escape slash' => ['REGEXPNC:^gi0\/(.*)$', 'Port \1', 'Port 1'],
	'plain text with a slash'       => ['Gi0/1', 'Uplink', 'Uplink'],
	'plain text without a match'    => ['Gi0', 'Uplink', 'Gi0/1'],
]);

test('a rewrite_value match is the text itself or an expression for all of it', function (string $match, string $value, string $expected) {
	expect(rewrite_snmp_enum_value('ifName', $value, [['match' => $match, 'replace' => 'new']]))->toBe($expected);
})->with([
	'text with brackets'            => ['unknown (0)', 'unknown (0)', 'new'],
	'text that is no expression'    => ['half (open', 'half (open', 'new'],
	'text with an escape character' => ['a\b', 'a\b', 'new'],
	'text that ends in an escape'   => ['C:\\', 'C:\\', 'new'],
	'an expression'                 => ['up.*', 'upper', 'new'],
	'an expression with a slash'    => ['Gi0/[0-9]', 'Gi0/1', 'new'],
	'one of two words'              => ['up|down', 'down', 'new'],
	'part of one of two words'      => ['up|down', 'upper', 'upper'],
]);

test('each script query uses its own rewrite_value rules', function () {
	$GLOBALS['script'] = ['index' => ['1'], 'count' => ['1'], 'query ifName' => ['1!up'], 'query ifDescr' => ['1!text']];

	foreach (['first', 'second'] as $replace) {
		$GLOBALS['xml']['fields']['ifName']['rewrite_value'] = [['match' => 'up', 'replace' => $replace]];

		expect(query_script_host(1, 1))->toBeTrue()
			->and(sql("SELECT field_value FROM host_snmp_cache WHERE field_name='ifName' AND present=1")->fetchColumn())->toBe($replace);
	}
});

/**
 * Runs the data query once, with a description that is fetched by the slot of each interface.
 *
 * @param array $slots The slot of each interface, as the device reports it now.
 *
 * @return array The current description of each interface.
 */
function discover_by_slot(array $slots) : array {
	$GLOBALS['xml'] = ['oid_index' => '.1.2.1', 'index_order' => 'ifName', 'fields' => [
		'ifName'  => ['direction' => 'input', 'method' => 'walk', 'source' => 'value', 'oid' => '.1.2.2'],
		'ifSlot'  => ['direction' => 'input', 'method' => 'walk', 'source' => 'value', 'oid' => '.1.2.3'],
		'ifDescr' => ['direction' => 'input', 'method' => 'get', 'source' => 'value', 'oid' => '.1.2.4', 'rewrite_index' => '|query_ifSlot|'],
	]];
	$GLOBALS['benchmark_walks'] = ['.1.2.1' => ['.1.2.1.1' => '1', '.1.2.1.2' => '2'], '.1.2.2' => ['.1.2.2.1' => 'one', '.1.2.2.2' => 'two'], '.1.2.3' => []];

	foreach ($slots as $index => $slot) {
		$GLOBALS['benchmark_walks']['.1.2.3']['.1.2.3.' . $index] = $slot;
	}

	$GLOBALS['dq_get_values'] = ['.1.2.4.5' => 'slot five', '.1.2.4.6' => 'slot six', '.1.2.4.7' => 'slot seven'];

	expect(query_snmp_host(1, 1))->toBeTrue();

	return sql("SELECT snmp_index, field_value FROM host_snmp_cache WHERE field_name='ifDescr' AND present=1 AND field_value<>'' ORDER BY snmp_index")->fetchAll(\PDO::FETCH_KEY_PAIR);
}

test('rewrite_index uses the values of the current run only', function (array $slots, array $expected) {
	expect(discover_by_slot(['1' => '5', '2' => '6']))->toBe([1 => 'slot five', 2 => 'slot six'])
		->and(discover_by_slot($slots))->toBe($expected);
})->with([
	'a value changed'        => [['1' => '7', '2' => '6'], [1 => 'slot seven', 2 => 'slot six']],
	'the values are swapped' => [['1' => '6', '2' => '5'], [1 => 'slot six', 2 => 'slot five']],
	'a row disappeared'      => [['1' => '5'], [1 => 'slot five']],
	'all rows disappeared'   => [[], []],
]);

test('rewrite_value uses the rule and the value of the current run only', function () {
	$field = static fn (string $replace) : array => ['rewrite_value' => [['match' => 'Gi0/1', 'replace' => $replace]]];

	expect(discover_field($field('first')))->toBe([1 => 'first', 2 => 'Te1/2'])
		->and(discover_field($field('second')))->toBe([1 => 'second', 2 => 'Te1/2'])
		->and(discover_field($field('third') + ['source' => 'VALUE/REGEXP:^(Te.*)$']))->toBe([1 => 'third', 2 => 'Te1/2']);
});

test('a rewritten index is read from the device cache only outside of a run', function (array|bool $processed, array $expected, array $messages) {
	sql("INSERT INTO host_snmp_cache (host_id,snmp_query_id,field_name,field_value,snmp_index,oid,present) VALUES (1,1,'ifSlot','42','1','',1)");
	$errors = [];

	expect(data_query_rewrite_indexes($errors, 1, 1, '|query_ifSlot|.|index|', ['1'], $processed))->toBe($expected)
		->and(array_slice($errors, 0, 1))->toBe($messages);
})->with([
	'without a run' => [false, [1 => '42.1'], []],
	'during a run'  => [['ifSlot'], [], [" field 'ifSlot' was not found either in cache nor in DB"]],
]);

test('removing orphaned data sources reads only the archive tables of this database', function () {
	$other = $GLOBALS['database_default'] . '_other';

	sql("DROP DATABASE IF EXISTS `$other`");
	sql("CREATE DATABASE `$other`");
	sql("CREATE TABLE `$other`.poller_output_boost_arch_2 (local_data_id INT)");
	sql('DROP TABLE IF EXISTS poller_output_boost_arch_1');
	sql('CREATE TABLE poller_output_boost_arch_1 (local_data_id INT)');
	sql('INSERT INTO poller_output_boost_arch_1 VALUES (1), (2)');

	$GLOBALS['dq_capture'] = true;

	try {
		data_query_remove_disabled_items([1]);

		$archives = array_values(array_filter($GLOBALS['dq_queries'], static fn (string $query) : bool => str_contains($query, 'DELETE') && str_contains($query, 'boost_arch')));

		expect($archives)->toHaveCount(1)
			->and(sql('SELECT local_data_id FROM poller_output_boost_arch_1')->fetchAll(\PDO::FETCH_COLUMN))->toBe([2]);
	} finally {
		sql("DROP DATABASE `$other`");
		sql('DROP TABLE poller_output_boost_arch_1');
	}
});

test('a data query index without a cached title shows the index', function () {
	sql("UPDATE host_snmp_query SET title_format='|query_ifName|'");

	expect(get_formatted_data_query_index(1, 1, '1'))->toBe('|query_ifName| 1')
		->and(get_formatted_data_query_index(1, 99, '7'))->toBe('7');
});
