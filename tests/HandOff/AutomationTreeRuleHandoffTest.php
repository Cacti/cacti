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

namespace CactiHandOff;

require_once dirname(__DIR__) . '/fixtures/handoff_database.php';

foreach ([
	'create_all_header_nodes', 'create_multi_header_node', 'automation_string_replace',
	'api_automation_column_exists', 'api_automation_sensitive_host_columns',
	'automation_function_with_pid', 'automation_get_pid',
] as $name) {
	cacti_fixture_source_function(dirname(__DIR__, 2) . '/lib/api_automation.php', $name, __NAMESPACE__);
}

/** Query SQLite schema metadata instead of MySQL SHOW COLUMNS. */
function db_column_exists($table, $column, $log = true, $db_conn = false) : bool {
	return (bool) query('SELECT 1 FROM pragma_table_info(?) WHERE name = ?', [$table, $column])->fetchColumn();
}

function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = '') : void {
}

/** Record the proposed header instead of writing to an installed tree. */
function create_header_node($title, $rule, $item, $parent_tree_item_id) : int {
	query('INSERT INTO headers (parent, title) VALUES (?, ?)', [$parent_tree_item_id, $title]);

	return (int) database()->lastInsertId();
}

it('creates headers only for recognized device and template columns', function (string $field, ?string $expected) {
	$db = devices();
	$db->exec('CREATE TABLE headers (id INTEGER PRIMARY KEY, parent INTEGER, title TEXT)');
	$db->exec('CREATE TABLE automation_tree_rule_items (rule_id INTEGER, sequence INTEGER, field TEXT, search_pattern TEXT, replace_pattern TEXT)');
	query("INSERT INTO automation_tree_rule_items VALUES (1, 1, ?, '', '')", [$field]);

	$parent = create_all_header_nodes(2, ['id' => 1, 'leaf_type' => TREE_ITEM_TYPE_HOST, 'tree_item_id' => 7]);

	expect($parent)->toBe($expected === null ? 7 : 1)
		->and(query('SELECT title FROM headers WHERE parent = 7')->fetchAll(\PDO::FETCH_COLUMN))
		->toBe($expected === null ? [] : [$expected]);
})->with([
	'device alias'    => ['h.description', 'East'],
	'template alias'  => ['ht.name', 'Linux'],
	'absent field'    => ['h.retired_field', null],
	'expression'      => ['UPPER(h.description)', null],
]);
