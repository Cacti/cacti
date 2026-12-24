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
 * Runs the unchanged global_item_edit() for the rule id and rule type in the JSON
 * argument, with automation graph rule 5 and tree rule 6 present, and prints its
 * result, the sequence query it would run and any PHP warnings.
 *
 *   php GlobalItemEditProbe.php '{"rule_id":5,"rule_type":1}'
 */

namespace CactiGlobalItemEdit;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require dirname(__DIR__, 3) . '/include/global_constants.php';

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/api_automation.php', 'global_item_edit', __NAMESPACE__);

$GLOBALS['rules'] = array(
	'automation_graph_rules' => array(5 => array('id' => 5, 'name' => 'graph rule', 'snmp_query_id' => 1)),
	'automation_tree_rules'  => array(6 => array('id' => 6, 'name' => 'tree rule', 'leaf_type' => TREE_ITEM_TYPE_HOST)),
);

function rule_row($sql, $params) {
	foreach ($GLOBALS['rules'] as $table => $rows) {
		if (str_contains($sql, "FROM $table")) {
			$GLOBALS['rule_reads']++;

			return $rows[(int) $params[0]] ?? array();
		}
	}

	return array();
}

function db_fetch_cell_prepared($sql, $params = array()) {
	$row = rule_row($sql, $params);

	return $row['id'] ?? false;
}

function db_fetch_row_prepared($sql, $params = array()) {
	return rule_row($sql, $params);
}

function get_sequence($id, $field, $table, $where) {
	$GLOBALS['sequence'] = "$table WHERE $where";

	return 1;
}

function get_query_fields($table, $excluded) { return array("$table.id" => $table); }
function get_data_query_array($snmp_query_id) { return array(); }
function cacti_sizeof($value) { return is_array($value) ? count($value) : 0; }
function __($text, ...$args) { return vsprintf($text, $args); }
function __esc($text, ...$args) { return vsprintf($text, $args); }
function form_start(...$args) {}
function html_start_box(...$args) {}
function html_end_box(...$args) {}
function draw_edit_form(...$args) {}
function inject_form_variables($fields, ...$args) { return $fields; }

$GLOBALS['sequence']   = null;
$GLOBALS['rule_reads'] = 0;
$GLOBALS['warnings'] = array();

set_error_handler(function ($errno, $message) {
	$GLOBALS['warnings'][] = $message;

	return true;
});

$request = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

$result = global_item_edit($request['rule_id'], 0, $request['rule_type']);

print json_encode(array('result' => $result, 'sequence' => $GLOBALS['sequence'], 'rule_reads' => $GLOBALS['rule_reads'], 'warnings' => $GLOBALS['warnings']));
