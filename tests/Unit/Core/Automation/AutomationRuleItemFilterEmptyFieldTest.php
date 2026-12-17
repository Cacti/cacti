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

namespace CactiAutomationRuleItemFilterEmptyFieldFixture;

/*
 * build_rule_item_filter() emits the operator of an AND/OR item without a
 * field on its own. Graph Rules use such an item to join two bracketed groups.
 */

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 4);

require_once $root . '/include/global_constants.php';
cacti_fixture_source_function($root . '/lib/api_automation.php', 'build_rule_item_filter', __NAMESPACE__);

function automation_function_with_pid(string $function) : string {
	return $function;
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function cacti_log(mixed ...$args) : void {
}

function sanitize_sql_column(string $column) : string {
	return preg_match('/^[A-Za-z0-9_.]+$/', $column) ? $column : '';
}

function api_automation_sensitive_host_columns() : array {
	return ['snmp_community'];
}

function db_qstr(string $value) : string {
	return "'" . addslashes($value) . "'";
}

test('an AND item without a field joins the next bracketed group', function () {
	$GLOBALS['automation_oper'] = [AUTOMATION_OPER_NULL => '', AUTOMATION_OPER_AND => 'AND', AUTOMATION_OPER_OR => 'OR',
		AUTOMATION_OPER_LEFT_BRACKET => '(', AUTOMATION_OPER_RIGHT_BRACKET => ')'];
	$GLOBALS['automation_op_array'] = [
		'op'     => [AUTOMATION_OP_MATCHES => '='],
		'binary' => [AUTOMATION_OP_MATCHES => true],
		'pre'    => [AUTOMATION_OP_MATCHES => ''],
		'post'   => [AUTOMATION_OP_MATCHES => ''],
	];

	$filter = build_rule_item_filter([
		['operation' => AUTOMATION_OPER_NULL, 'field' => 'h.id', 'operator' => AUTOMATION_OP_MATCHES, 'pattern' => '1'],
		['operation' => AUTOMATION_OPER_AND, 'field' => '', 'operator' => AUTOMATION_OP_MATCHES, 'pattern' => ''],
		['operation' => AUTOMATION_OPER_LEFT_BRACKET, 'field' => 'h.id', 'operator' => AUTOMATION_OP_MATCHES, 'pattern' => '2'],
		['operation' => AUTOMATION_OPER_RIGHT_BRACKET, 'field' => '', 'operator' => AUTOMATION_OP_MATCHES, 'pattern' => ''],
	]);

	expect(preg_replace('/\s+/', ' ', trim($filter)))->toBe("`h`.`id` = '1' AND ( `h`.`id` = '2' )");
});
