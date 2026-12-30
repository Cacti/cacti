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
 * A tree that is not published is in no navigation, whoever the user is. A
 * report item is therefore saved only with a published tree and a branch of
 * one, and the item list and the item form name no other tree or branch.
 * The unchanged code of lib/html_reports.php and is_tree_item_allowed() run
 * against SQLite.
 */

namespace ReportItemUnpublishedTreeTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

foreach (['reports_item_object_allowed', 'reports_item_branch_allowed', 'reports_item_branch_exists', 'reports_item_object_name', 'display_reports_items', 'reports_form_save'] as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/html_reports.php', $function, __NAMESPACE__);
}

cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', 'is_tree_item_allowed', __NAMESPACE__);
cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/functions.php', 'form_input_validate', __NAMESPACE__);

/** Ends reports_form_save() at its redirect, before the exit that follows it. */
final class ItemSaveRedirect extends \RuntimeException {
}

function tree_item_query(string $sql, array $params) : \PDOStatement {
	$statement = $GLOBALS['tree_item_db']->prepare($sql);
	$statement->execute($params);

	return $statement;
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return tree_item_query($sql, $params)->fetchAll(\PDO::FETCH_ASSOC);
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return tree_item_query($sql, $params)->fetch(\PDO::FETCH_ASSOC) ?: [];
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	return tree_item_query($sql, $params)->fetchColumn();
}

/* Even trees are permitted to the restricted user, odd trees are not. */
function is_tree_allowed(int $tree_id) : bool {
	return $GLOBALS['tree_item_unrestricted'] || $tree_id % 2 == 0;
}

function is_device_allowed(int $device_id) : bool {
	return true;
}

function is_tree_branch_empty(int $tree_id, int $parent) : bool {
	return false;
}

/*
 * Stands in for the branch list of the item form, which offers the branches
 * of the published trees the user may view.
 */
function get_allowed_branches(string $sql_where) : array {
	expect(preg_match('/^gt\.id=(\d+) AND gti\.id=(\d+)$/', $sql_where, $ids))->toBe(1);

	if (!is_tree_allowed((int) $ids[1])) {
		return [];
	}

	return db_fetch_assoc_prepared("SELECT gti.id, gti.title AS name
		FROM graph_tree AS gt
		INNER JOIN graph_tree_items AS gti
		ON gti.graph_tree_id = gt.id
		WHERE gt.enabled = 'on'
		AND gt.id = ?
		AND gti.id = ?",
		[$ids[1], $ids[2]]);
}

function __(string $text, mixed ...$args) : string {
	return vsprintf($text, $args);
}

function __esc(string $text, mixed ...$args) : string {
	return html_escape(__($text, ...$args));
}

function read_config_option(string $name) : string {
	return $name == 'auth_method' ? '1' : '';
}

function csrf_require_post() : void {
}

function cacti_authorize_resource(int $user_id, int $id, string $type) : bool {
	return true;
}

function isset_request_var(string $name) : bool {
	return isset($GLOBALS['tree_item_request'][$name]);
}

function isempty_request_var(string $name) : bool {
	return empty($GLOBALS['tree_item_request'][$name]);
}

function get_nfilter_request_var(string $name, mixed $default = '') : mixed {
	return $GLOBALS['tree_item_request'][$name] ?? $default;
}

function get_request_var(string $name, mixed $default = '') : mixed {
	return get_nfilter_request_var($name, $default);
}

function get_filter_request_var(string $name) : mixed {
	return get_nfilter_request_var($name);
}

function raise_message(mixed $id) : void {
}

function sql_save(array $save, string $table) : int {
	$GLOBALS['tree_item_saved'] = $save;

	return 11;
}

function reports_item_resequence(mixed $report_id) : void {
}

function get_reports_page() : string {
	return 'reports_user.php';
}

function header(string $header) : void {
	throw new ItemSaveRedirect($header);
}

function html_header(array $columns, int $last = 1) : void {
}

function form_alternate_row(string $id = '', bool $light = false) : void {
}

/**
 * Posts the item form of report 1 and returns the saved row and the fields
 * marked as wrong.
 *
 * @param array $request The fields that differ from a tree item of the whole tree 2.
 *
 * @return array{0: ?array, 1: string[]}
 */
function tree_item_save(array $request) : array {
	$GLOBALS['tree_item_request'] = $request + ['save_component_report_item' => '1', 'report_id' => '1', 'id' => '0', 'item_type' => '3', 'tree_id' => '2', 'branch_id' => '0', 'graph_name_regexp' => ''];
	$GLOBALS['tree_item_saved']   = null;

	try {
		reports_form_save();
	} catch (ItemSaveRedirect) {
		return [$GLOBALS['tree_item_saved'], array_keys($_SESSION['sess_error_fields'] ?? [])];
	}

	throw new \RuntimeException('The item form did not redirect.');
}

/**
 * Shows the item list of report 1 with one tree item and returns its details.
 *
 * @param int $tree_id   The tree of the item.
 * @param int $branch_id The branch of the item.
 *
 * @return string The "Item Details" cell.
 */
function tree_item_details(int $tree_id, int $branch_id) : string {
	$GLOBALS['tree_item_db']->prepare('UPDATE reports_items SET tree_id = ?, branch_id = ? WHERE id = 1')->execute([$tree_id, $branch_id]);

	ob_start();

	try {
		display_reports_items(1);
	} finally {
		$html = (string) ob_get_clean();
	}

	preg_match_all('/<td class="nowrap">(.*?)<\/td>/', $html, $cells);

	return html_entity_decode($cells[1][0]);
}

beforeEach(function () : void {
	$this->session = $_SESSION ?? null;
	$this->globals = [];

	foreach (['item_types', 'alignment', 'graph_timespans'] as $name) {
		$this->globals[$name] = $GLOBALS[$name] ?? null;
	}

	$_SESSION = ['sess_user_id' => 5];

	$GLOBALS['item_types']             = [REPORTS_ITEM_TREE => 'Tree'];
	$GLOBALS['alignment']              = [];
	$GLOBALS['graph_timespans']        = [];
	$GLOBALS['tree_item_unrestricted'] = false;

	/* trees 4 and 6 are permitted but not published, tree 1 is published but not permitted, and tree 8 has branch 80 but no row of its own; item 1 of report 1 is a tree item */
	$db = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
	$db->exec("CREATE TABLE reports (id INTEGER, user_id INTEGER, cformat TEXT);
		CREATE TABLE reports_items (id INTEGER, report_id INTEGER, sequence INTEGER, item_type INTEGER, tree_id INTEGER, branch_id INTEGER, tree_cascade TEXT, graph_name_regexp TEXT, timespan INTEGER, align INTEGER, font_size INTEGER);
		CREATE TABLE host (id INTEGER, description TEXT);
		CREATE TABLE graph_tree (id INTEGER, name TEXT, enabled TEXT);
		CREATE TABLE graph_tree_items (id INTEGER, parent INTEGER, graph_tree_id INTEGER, host_id INTEGER, site_id INTEGER, title TEXT);
		INSERT INTO reports VALUES (1, 5, '');
		INSERT INTO reports_items VALUES (1, 1, 1, 3, 4, 40, '', '', 0, 0, 0);
		INSERT INTO host VALUES (2, 'host-2');
		INSERT INTO graph_tree VALUES (1, 'tree-1', 'on'), (2, 'tree-2', 'on'), (4, 'tree-4', ''), (6, 'tree-6', NULL);
		INSERT INTO graph_tree_items VALUES (10, 0, 2, 0, 0, 'branch-10'), (12, 0, 2, 2, 0, ''), (16, 0, 1, 0, 0, 'branch-16'),
			(40, 0, 4, 0, 0, 'branch-40'), (42, 0, 4, 2, 0, ''), (60, 0, 6, 0, 0, 'branch-60'), (80, 0, 8, 0, 0, 'branch-80');");

	$GLOBALS['tree_item_db'] = $db;
});

afterEach(function () : void {
	$_SESSION = $this->session;

	foreach ($this->globals as $name => $value) {
		$GLOBALS[$name] = $value;
	}

	unset($GLOBALS['tree_item_db'], $GLOBALS['tree_item_request'], $GLOBALS['tree_item_saved'], $GLOBALS['tree_item_unrestricted']);
});

test('a tree item is saved only with a published tree and a branch of one', function (bool $unrestricted, array $request, array $errors) : void {
	$GLOBALS['tree_item_unrestricted'] = $unrestricted;

	[$saved, $fields] = tree_item_save($request);

	expect($fields)->toBe($errors)
		->and($saved === null)->toBe($errors !== []);

	if ($saved !== null) {
		expect([$saved['tree_id'], $saved['branch_id']])->toBe([$request['tree_id'], $request['branch_id'] ?? '0']);
	}
})->with([false, true])->with([
	'a published tree'                    => [['tree_id' => '2'], []],
	'a branch of a published tree'        => [['tree_id' => '2', 'branch_id' => '10'], []],
	'a device branch of a published tree' => [['tree_id' => '2', 'branch_id' => '12'], []],
	'an unpublished tree'                 => [['tree_id' => '4'], ['tree_id']],
	'a branch of an unpublished tree'     => [['tree_id' => '4', 'branch_id' => '40'], ['tree_id', 'branch_id']],
	'a device branch of an unpublished tree' => [['tree_id' => '4', 'branch_id' => '42'], ['tree_id', 'branch_id']],
	'a tree with no state'                => [['tree_id' => '6', 'branch_id' => '60'], ['tree_id', 'branch_id']],
	'a tree with no row'                  => [['tree_id' => '8', 'branch_id' => '80'], ['tree_id', 'branch_id']],
	'a branch of another tree'            => [['tree_id' => '2', 'branch_id' => '40'], ['branch_id']],
	'a saved item of an unpublished tree' => [['id' => '1', 'sequence' => '1', 'tree_id' => '4', 'branch_id' => '40'], ['tree_id', 'branch_id']],
]);

test('a tree item is still saved only with a tree the user may view', function () : void {
	expect(tree_item_save(['tree_id' => '1', 'branch_id' => '16'])[1])->toBe(['tree_id', 'branch_id']);

	$GLOBALS['tree_item_unrestricted'] = true;

	expect(tree_item_save(['tree_id' => '1', 'branch_id' => '16'])[1])->toBe([]);
});

test('the item list names no tree that is not published and no branch of one', function (bool $unrestricted, int $tree_id, int $branch_id, string $details) : void {
	$GLOBALS['tree_item_unrestricted'] = $unrestricted;

	expect(tree_item_details($tree_id, $branch_id))->toBe($details);
})->with([false, true])->with([
	'a published tree'             => [2, 10, 'Tree: tree-2, Branch: branch-10 (Current Branch)'],
	'a published device branch'    => [2, 12, 'Tree: tree-2, Device: host-2'],
	'the whole tree'               => [4, 0, 'Tree: Restricted'],
	'a branch'                     => [4, 40, 'Tree: Restricted, Branch: Restricted'],
	'a device branch'              => [4, 42, 'Tree: Restricted, Branch: Restricted'],
	'a tree with no state'         => [6, 60, 'Tree: Restricted, Branch: Restricted'],
	'a branch of a tree with no row' => [8, 80, 'Tree: Deleted, Branch: Restricted'],
]);

test('the item form keeps a saved tree that is not published without its name', function (bool $unrestricted, array $item, array $trees, array $branches) : void {
	$GLOBALS['tree_item_unrestricted'] = $unrestricted;

	$vars = cacti_fixture_source_block(dirname(__DIR__, 4) . '/lib/html_reports.php', __NAMESPACE__, '/^(\t\/\* keep a saved tree or branch.*?^\t\}\n)/ms',
		['report_item' => $item + ['id' => 1, 'item_type' => REPORTS_ITEM_TREE], 'trees' => [2 => 'tree-2'], 'branches' => []]);

	expect($vars['trees'])->toBe([2 => 'tree-2'] + $trees)
		->and($vars['branches'])->toBe($branches);
})->with([false, true])->with([
	'the whole tree'       => [['tree_id' => 4, 'branch_id' => 0], [4 => 'Restricted'], []],
	'a branch'             => [['tree_id' => 4, 'branch_id' => 40], [4 => 'Restricted'], [40 => 'Restricted']],
	'a tree with no state' => [['tree_id' => 6, 'branch_id' => 60], [6 => 'Restricted'], [60 => 'Restricted']],
	'a tree with no row'   => [['tree_id' => 8, 'branch_id' => 80], [8 => 'Deleted'], [80 => 'Restricted']],
]);
