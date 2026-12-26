<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Builds the Matching Devices SQL of the graph and tree rules, and the
 * Matching Items SQL of the tree rules, from the unchanged production code
 * with the database and request boundaries stubbed, for every search,
 * status and template filter value the filter form offers.
 */

namespace Cacti\Test\AutomationMatchingFilterSql;

use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);
require_once $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/include/global_constants.php';
require_once $root . '/tests/Helpers/SourceSlice.php';

final class StopQuery extends RuntimeException {
}

$GLOBALS['request'] = [];
$GLOBALS['query']   = '';

function grv(string $name) : mixed {
	return $GLOBALS['request'][$name] ?? null;
}
function gfrv(string $name) : mixed {
	return $GLOBALS['request'][$name] ?? null;
}
function ierv(string $name) : bool {
	return !isset($GLOBALS['request'][$name]) || $GLOBALS['request'][$name] === '';
}
function db_qstr(string $value) : string {
	return "'" . addslashes($value) . "'";
}
function db_column_exists(string $table, string $column) : bool {
	return true;
}
function read_config_option(string $name) : mixed {
	return 30;
}
function sanitize_sql_column(string $column, string $default = '') : string {
	return $column;
}
function make_host_snnp_cache_sql() : string|false {
	return false;
}
function build_matching_objects_filter(int $rule_id, int $rule_type) : string {
	return 'h.id > 0';
}
function automation_function_with_pid(string $function) : string {
	return $function;
}
function automation_tree_header_field_sql(string $field, int $leaf_type) : string|false {
	return 'h.description';
}
function cacti_log(string $message, bool $output = false, string $environment = '', int $level = 0) : void {
}
function draw_tree_items_filter(bool $render = false, string $url = '') : void {
}
function form_hidden_box(string $name, string $value, string $default) : void {
}
function db_fetch_cell_prepared(string $sql, array $params = [], string $column = '', bool $log = true) : mixed {
	if (str_starts_with($sql, 'SELECT leaf_type')) {
		return TREE_ITEM_TYPE_HOST;
	}

	return db_fetch_cell($sql);
}
function db_fetch_cell(string $sql, string $column = '', bool $log = true) : mixed {
	// the count query wraps the complete matching SQL, which is all we need
	$GLOBALS['query'] = $sql;

	throw new StopQuery();
}

\cacti_fixture_source_function($root . '/lib/api_automation.php', 'automation_get_matching_device_sql', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/api_automation.php', 'display_matching_trees', __NAMESPACE__);

$problems = [];
$checked  = 0;

foreach (['', 'edge'] as $filter) {
	foreach (['-1', '-2', '-3', '-4', '1'] as $status) {
		foreach (['-1', '0', '20'] as $template) {
			$GLOBALS['request'] = ['filter' => $filter, 'status' => $status, 'template_id' => $template, 'rows' => '-1', 'page' => '1', 'sort_column' => 'description', 'sort_direction' => 'ASC'];

			$rule    = ['id' => 1];
			$queries = ['devices' => automation_get_matching_device_sql($rule, AUTOMATION_RULE_TYPE_GRAPH_MATCH)['rows_query']];

			try {
				display_matching_trees(1, AUTOMATION_RULE_TYPE_TREE_ACTION, ['field' => 'h.description'], 'automation_tree_rules.php');
			} catch (StopQuery) {
				$queries['tree items'] = $GLOBALS['query'];
			}

			foreach ($queries as $name => $sql) {
				$label = "$name filter='$filter' status=$status template_id=$template";
				$checked++;

				if (str_contains($sql, '==')) {
					$problems[] = "$label: uses == which MySQL rejects";
				}

				if (substr_count($sql, '(') !== substr_count($sql, ')')) {
					$problems[] = "$label: unbalanced parentheses";
				}

				if ($filter !== '' && (!str_contains($sql, "s.name LIKE '%edge%'") || str_contains($sql, 's.site'))) {
					$problems[] = "$label: the search must match the site name column";
				}

				$wanted = ['-1' => '', '0' => 'h.host_template_id=0', '20' => 'h.host_template_id=20'][$template];

				if ($wanted === '' ? str_contains($sql, 'h.host_template_id=') : !str_contains($sql, $wanted)) {
					$problems[] = "$label: the template filter is not applied";
				}
			}
		}
	}
}

print json_encode(['checked' => $checked, 'problems' => $problems], JSON_THROW_ON_ERROR);
