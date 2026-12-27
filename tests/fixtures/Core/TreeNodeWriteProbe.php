<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the unchanged api_tree_delete_node(), api_tree_create_node() or
 * api_tree_copy_node() against an SQLite graph tree and prints what changed as
 * JSON. Tree 1: A(1) > B(2) > C(3), D(4) > device 5 leaf (30), and tree 2: E(10).
 *
 *   php TreeNodeWriteProbe.php delete 'tbranch:1_thost:5'
 *   php TreeNodeWriteProbe.php create-fails
 *   php TreeNodeWriteProbe.php copy-fails
 *   php TreeNodeWriteProbe.php create-under 'tbranch:10'
 *   php TreeNodeWriteProbe.php copy-under 'tbranch:10'
 */

namespace CactiTreeNodeWriteProbe;

use PDO;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);

require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/tests/Helpers/Sqlite.php';
require $root . '/include/global_constants.php';

foreach (['api_tree_delete_node', 'api_tree_delete_node_content', 'api_tree_parse_node_data', 'api_tree_create_node', 'api_tree_copy_node', 'api_tree_branch_exists', 'api_tree_valid_parent', 'api_tree_insert_node', 'api_tree_find_sibling', 'api_tree_renumber_siblings'] as $function) {
	cacti_fixture_source_function($root . '/lib/api_tree.php', $function, __NAMESPACE__);
}

$GLOBALS['db'] = cacti_test_sqlite_connection([PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

$GLOBALS['status'] = 0;
$GLOBALS['sorted'] = [];

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	$row = db_fetch_row_prepared($sql, $params);

	return cacti_sizeof($row) ? reset($row) : false;
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	$statement = $GLOBALS['db']->prepare($sql);
	$statement->execute($params);

	return $statement->fetch() ?: [];
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	$statement = $GLOBALS['db']->prepare($sql);
	$statement->execute($params);

	return $statement->fetchAll();
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	return $GLOBALS['db']->prepare($sql)->execute($params);
}

function db_current_connection(mixed $db_conn = false) : mixed {
	return $GLOBALS['db'];
}

function db_begin_transaction(mixed $db_conn = false) : bool {
	return $GLOBALS['db']->beginTransaction();
}

function db_commit_transaction(mixed $db_conn = false) : bool {
	return $GLOBALS['db']->commit();
}

function db_rollback_transaction(mixed $db_conn = false) : bool {
	return $GLOBALS['db']->rollBack();
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function input_validate_input_number(mixed $value, string $name = '') : void {
	if (!is_numeric($value) && $value != '') {
		throw new \RuntimeException("invalid $name");
	}
}

function is_tree_allowed(int $tree_id, int $user_id = 0) : bool {
	return true;
}

// the tree write lock is a MariaDB GET_LOCK(), which this SQLite database cannot take
function api_tree_acquire_write_lock(int $tree_id) : bool {
	return true;
}

function api_tree_release_write_lock(int $tree_id) : void {
}

function api_tree_sort_branch(mixed $leaf_id, int $tree_id = 0, bool $lock = true, bool $recurse = true) : void {
	$GLOBALS['sorted'][] = $leaf_id;
}

// the item save fails, as it does when the database refuses the row
function sql_save(array $save, string $table) : int|false {
	return false;
}

function cacti_log(mixed ...$arguments) : void {
}

function reset_tree_visible_branches() : void {
}

function set_config_option(string $name, mixed $value) : void {
}

function __(string $text, mixed ...$args) : string {
	return $text;
}

function header(string $header) : void {
}

function http_response_code(int $code = 0) : int|bool {
	$GLOBALS['status'] = $code;

	return true;
}

$GLOBALS['db']->exec("CREATE TABLE host (id INTEGER PRIMARY KEY, deleted TEXT);
	INSERT INTO host VALUES (6, '')");
$GLOBALS['db']->exec('CREATE TABLE graph_tree (id INTEGER PRIMARY KEY)');
$GLOBALS['db']->exec('INSERT INTO graph_tree (id) VALUES (1), (2)');
$GLOBALS['db']->exec('CREATE TABLE graph_tree_items (id INTEGER PRIMARY KEY, parent INTEGER NOT NULL DEFAULT 0,
	position INTEGER NOT NULL DEFAULT 0, graph_tree_id INTEGER NOT NULL, local_graph_id INTEGER NOT NULL DEFAULT 0,
	title TEXT NOT NULL DEFAULT \'\', host_id INTEGER NOT NULL DEFAULT 0, site_id INTEGER NOT NULL DEFAULT 0)');
$GLOBALS['db']->exec('CREATE TABLE reports_items (item_type INTEGER, tree_id INTEGER, branch_id INTEGER)');
$GLOBALS['db']->exec("INSERT INTO graph_tree_items (id, parent, graph_tree_id, host_id, title) VALUES
	(1, 0, 1, 0, 'A'), (2, 1, 1, 0, 'B'), (3, 2, 1, 0, 'C'), (4, 0, 1, 0, 'D'), (30, 4, 1, 5, ''), (10, 0, 2, 0, 'E')");

ob_start();

switch ($argv[1]) {
	case 'delete':
		api_tree_delete_node(1, $argv[2]);

		break;
	case 'create-fails':
		$GLOBALS['returned'] = api_tree_create_node(1, 'tbranch:4', 0, 'N');

		break;
	case 'copy-fails':
		api_tree_copy_node(1, 'thost:6', 'tbranch:4', 0);

		break;
	case 'create-under':
		$GLOBALS['returned'] = api_tree_create_node(1, $argv[2], 0, 'N');

		break;
	case 'copy-under':
		api_tree_copy_node(1, 'thost:6', $argv[2], 0);

		break;
}

$output = (string) ob_get_clean();

print json_encode([
	'items'    => array_map('intval', $GLOBALS['db']->query('SELECT id FROM graph_tree_items ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)),
	'status'   => $GLOBALS['status'],
	'sorted'   => $GLOBALS['sorted'],
	'output'   => $output,
	'returned' => $GLOBALS['returned'] ?? null,
]);
