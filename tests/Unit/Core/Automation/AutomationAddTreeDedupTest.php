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

namespace CactiAutomationAddTreeDedupFixture;

/*
 * automation_add_tree() does not call api_tree_host_exists() itself, but
 * api_tree_item_save() refuses a second copy of a device below the same
 * parent, so the device is not added twice.
 */

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 4);

require_once $root . '/include/global_constants.php';
cacti_fixture_source_function($root . '/lib/api_automation.php', 'automation_add_tree', __NAMESPACE__);
cacti_fixture_source_function($root . '/lib/api_tree.php', 'api_tree_item_save', __NAMESPACE__);

function automation_debug(string $message) : void {
}

function input_validate_input_number(mixed $value) : void {
}

function form_input_validate(mixed $value, string $field, string $regex, bool $allow_nulls, int $custom_message = 3) : mixed {
	return $value;
}

function is_error_message() : bool {
	return false;
}

function raise_message(mixed $id) : void {
}

function api_tree_sort_branch(mixed ...$args) : void {
}

function set_config_option(string $name, mixed $value) : void {
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return ['id' => 4, 'graph_tree_id' => 2];
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	/* the tree and the branch the device goes below exist */
	if (str_contains($sql, 'COUNT(*)')) {
		return 1;
	}

	foreach ($GLOBALS['add_tree_items'] as $item) {
		if ($item['host_id'] == $params[0] && $item['parent'] == $params[1] && $item['graph_tree_id'] == $params[2]) {
			return $item['id'];
		}
	}

	return false;
}

function sql_save(array $save, string $table) : int {
	$save['id'] = count($GLOBALS['add_tree_items']) + 10;
	$GLOBALS['add_tree_items'][] = $save;

	return $save['id'];
}

test('adding the same device below the same tree item twice saves it once', function () {
	$GLOBALS['add_tree_items'] = [];

	automation_add_tree(7, 4);
	automation_add_tree(7, 4);
	automation_add_tree(7, 1000002);

	expect(array_map(fn ($item) => [$item['graph_tree_id'], $item['parent'], $item['host_id']], $GLOBALS['add_tree_items']))
		->toBe([[2, 4, 7], [2, 0, 7]]);
});
