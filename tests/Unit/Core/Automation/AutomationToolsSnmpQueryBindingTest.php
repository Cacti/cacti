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

namespace CactiAutomationToolsSnmpQueryBindingFixture;

/*
 * getSNMPFields() and getSNMPValues() bind the data query id like the host
 * id instead of placing it in the SQL text.
 */

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 4);

foreach (['getSNMPFields', 'getSNMPValues'] as $function) {
	cacti_fixture_source_function($root . '/lib/api_automation_tools.php', $function, __NAMESPACE__);
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	$GLOBALS['snmp_query_binding'][] = [preg_replace('/\s+/', ' ', $sql), $params];

	return [];
}

beforeEach(function () {
	$GLOBALS['snmp_query_binding'] = [];
});

test('the data query id is bound, not placed in the SQL text', function () {
	getSNMPFields(5, '3 OR 1=1');
	getSNMPValues(5, 'ifName', '3 OR 1=1');

	[[$fields_sql, $fields_params], [$values_sql, $values_params]] = $GLOBALS['snmp_query_binding'];

	expect($fields_sql)->not->toContain('1=1')->toContain('snmp_query_id = ?')
		->and($fields_params)->toBe([5, '3 OR 1=1'])
		->and($values_sql)->not->toContain('1=1')->toContain('snmp_query_id = ?')
		->and($values_params)->toBe([5, 'ifName', '3 OR 1=1']);
});

test('without a data query id no data query condition is added', function () {
	getSNMPFields(5);
	getSNMPValues(5, 'ifName');

	expect($GLOBALS['snmp_query_binding'][0][0])->not->toContain('snmp_query_id')
		->and($GLOBALS['snmp_query_binding'][0][1])->toBe([5])
		->and($GLOBALS['snmp_query_binding'][1][0])->not->toContain('snmp_query_id')
		->and($GLOBALS['snmp_query_binding'][1][1])->toBe([5, 'ifName']);
});
