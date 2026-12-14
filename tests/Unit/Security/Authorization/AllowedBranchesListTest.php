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

namespace CactiAllowedBranchesFixture;

/*
 * The list of tree branches offered to a user with restricted permissions holds
 * the branches the tree view shows, and no others.
 */

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', 'get_allowed_branches', __NAMESPACE__);

function auth_valid_user(mixed &$user_id) : bool {
	return true;
}

function read_config_option(string $name) : int {
	return 1;
}

function get_allowed_trees() : array {
	return [['id' => 1, 'name' => 'Tree']];
}

function get_simple_device_perms(int $user_id) : bool {
	return $GLOBALS['branch_perms']['devices'];
}

function get_simple_graph_perms(int $user_id) : bool {
	return $GLOBALS['branch_perms']['graphs'];
}

function get_policies(int $user_id) : array {
	return [];
}

function get_allowed_devices() : array {
	return [];
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function __(string $text) : string {
	return $text;
}

function get_total_row_data() : int {
	return 4;
}

// Branch 21 and the tree root hold nothing the user may view.
function is_tree_branch_empty(mixed $tree_id, mixed $parent) : bool {
	return in_array((int) $parent, [0, 21], true);
}

function db_fetch_assoc(string $sql) : array {
	if (strpos($sql, 'SELECT DISTINCT h.id') !== false) {
		return [];
	}

	return [
		['id' => '20', 'name' => 'Branch: permitted', 'graph_tree_id' => '1', 'branch_id' => '20'],
		['id' => '21', 'name' => 'Branch: other', 'graph_tree_id' => '1', 'branch_id' => '21'],
		['id' => '22', 'name' => 'Branch: site in other', 'graph_tree_id' => '1', 'branch_id' => '21'],
		['id' => '23', 'name' => 'Branch: site at the root', 'graph_tree_id' => '1', 'branch_id' => '0'],
	];
}

test('a restricted user is offered only the branches the tree view shows', function (bool $devices, bool $graphs) : void {
	$GLOBALS['branch_perms'] = ['devices' => $devices, 'graphs' => $graphs];

	$total = 0;

	expect(array_column(get_allowed_branches('', 'name', '', $total, 50), 'id'))->toBe(['20', '23'])
		->and($total)->toBe(2);
})->with([
	'graph restrictions'  => [true, false],
	'device restrictions' => [false, true],
	'both'                => [false, false],
]);

test('a user without restrictions keeps the empty branches', function () : void {
	$GLOBALS['branch_perms'] = ['devices' => true, 'graphs' => true];

	$total = 0;

	expect(get_allowed_branches('', 'name', '', $total, 50))->toHaveCount(4)
		->and($total)->toBe(4);
});
