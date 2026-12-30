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

namespace CactiReportItemNamesFixture;

/*
 * The item list of a report names a graph, device, graph template, tree or
 * branch only when the user who opens the report may view it, and the item form
 * keeps the saved tree and branch. The branch list that replaces the one in the
 * form when the user picks another tree is sent with the form too. A tree that
 * is not published is in no navigation, so a report item neither names it nor
 * is saved with it, whoever the user is. A graph or device item is saved only
 * with a graph or device the user may view, and the item form names a saved
 * graph, device or graph template by the same rule as the item list.
 */

require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

foreach (['REPORTS_ITEM_GRAPH' => 1, 'REPORTS_ITEM_TEXT' => 2, 'REPORTS_ITEM_TREE' => 3, 'REPORTS_ITEM_HOST' => 5, 'REPORTS_ALIGN_LEFT' => 1, 'REPORTS_FONT_SIZE' => 10, 'SESS_USER_ID' => 'sess_user_id', 'SESS_ERROR_FIELDS' => 'sess_error_fields'] as $name => $value) {
	define(__NAMESPACE__ . '\\' . $name, $value);
}

foreach (['reports_item_object_allowed', 'reports_item_branch_in_tree', 'reports_item_branch_exists', 'reports_item_object_name', 'reports_branch_name_allowed', 'display_reports_items', 'reports_get_branch_select', 'reports_form_save'] as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/html_reports.php', $function, __NAMESPACE__);
}

cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/functions.php', 'array_rekey', __NAMESPACE__);

function get_allowed_branches(string $sql_where) : array {
	$branches = ['gt.id=2' => [['id' => 10, 'name' => 'Branch: branch-10']], '' => [['id' => 10, 'name' => 'Branch: branch-10'], ['id' => 16, 'name' => 'Branch: branch-16']]];

	return $branches[$sql_where] ?? [];
}

function item_names_query(string $sql, array $params) : \PDOStatement {
	$statement = $GLOBALS['item_names_db']->prepare($sql);
	$statement->execute($params);

	return $statement;
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return item_names_query($sql, $params)->fetchAll(\PDO::FETCH_ASSOC);
}

function db_fetch_row_prepared(string $sql, array $params = []) : array|false {
	if ($GLOBALS['branch_lookup_failed']) {
		return false;
	}

	return item_names_query($sql, $params)->fetch(\PDO::FETCH_ASSOC) ?: [];
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	return item_names_query($sql, $params)->fetchColumn();
}

function item_names_allowed(int $id) : bool {
	return $GLOBALS['item_names_unrestricted'] || $id % 2 == 0;
}

// Even ids are permitted to the restricted user, odd ids are not.
function is_graph_allowed(int $id) : bool {
	return item_names_allowed($id);
}

function is_device_allowed(int $id) : bool {
	return item_names_allowed($id);
}

function is_graph_template_allowed(int $id) : bool {
	return item_names_allowed($id);
}

function is_tree_allowed(int $id) : bool {
	return item_names_allowed($id);
}

function is_tree_branch_empty(int $tree_id, int $parent) : bool {
	return $parent % 2 != 0;
}

function get_simple_device_perms(int $user_id) : bool {
	return $GLOBALS['item_names_unrestricted'];
}

function get_simple_graph_perms(int $user_id) : bool {
	return $GLOBALS['item_names_unrestricted'];
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function __(string $text, mixed ...$args) : string {
	return vsprintf($text, $args);
}

function __esc(string $text) : string {
	return $text;
}

function htmle(mixed $text) : string {
	return (string) $text;
}

function html_escape_url(string $url) : string {
	return $url;
}

function get_reports_page() : string {
	return 'reports.php';
}

function html_header(array $columns) : void {
}

function form_alternate_row(string $id) : void {
}

/** Ends reports_form_save() at its redirect, before the exit that follows it. */
final class ItemSaveRedirect extends \RuntimeException {
}

function header(string $header) : void {
	throw new ItemSaveRedirect($header);
}

// the save may check the request method first; these tests call it directly
function csrf_require_post() : void {
}

function isrv(string $name) : bool {
	return isset($GLOBALS['item_names_request'][$name]);
}

function ierv(string $name) : bool {
	return empty($GLOBALS['item_names_request'][$name]);
}

function gnrv(string $name) : mixed {
	return $GLOBALS['item_names_request'][$name] ?? '';
}

function grv(string $name) : mixed {
	return gnrv($name);
}

function gfrv(string $name) : mixed {
	return gnrv($name);
}

function form_input_validate(mixed $value) : mixed {
	return $value;
}

// tests/Unit/Security/Reports/ReportOwnershipTest.php covers who may change a report
function reports_owner_authorized(mixed $owner) : bool {
	return true;
}

function reports_item_authorized(int $item_id, int $report_id) : bool {
	return true;
}

function raise_message(mixed $id) : void {
	$GLOBALS['item_names_messages'][] = $id;
}

function is_error_message() : bool {
	return in_array(3, $GLOBALS['item_names_messages'], true);
}

function sql_save(array $save, string $table) : int {
	$GLOBALS['item_names_saved'] = $save;

	return 11;
}

function reports_item_resequence(mixed $report_id) : void {
}

/**
 * Posts the item form of report 1 and returns the saved row, the fields marked
 * as wrong and the address the user is sent to.
 *
 * @param array $request The fields that differ from a tree item of the whole tree 2.
 *
 * @return array{0: ?array, 1: string[], 2: string}
 */
function item_names_save(array $request) : array {
	$GLOBALS['item_names_request']  = $request + ['save_component_report_item' => '1', 'report_id' => '1', 'id' => '0', 'item_type' => '3', 'tree_id' => '2', 'branch_id' => '0', 'graph_name_regexp' => ''];
	$GLOBALS['item_names_messages'] = [];
	$GLOBALS['item_names_saved']    = null;

	try {
		reports_form_save();
	} catch (ItemSaveRedirect $redirect) {
		return [$GLOBALS['item_names_saved'], array_keys($_SESSION['sess_error_fields'] ?? []), $redirect->getMessage()];
	}

	throw new \RuntimeException('The item form did not redirect.');
}

function item_names_details(array $item) : string {
	$item += ['id' => 1, 'report_id' => 1, 'sequence' => 1, 'item_type' => 3, 'tree_id' => 0, 'branch_id' => 0, 'tree_cascade' => '', 'graph_name_regexp' => '', 'host_id' => 0, 'graph_template_id' => -1, 'local_graph_id' => 0, 'timespan' => 0, 'align' => 0, 'font_size' => 0, 'item_text' => ''];

	$GLOBALS['item_names_db']->exec('DELETE FROM reports_items');
	$GLOBALS['item_names_db']->prepare('INSERT INTO reports_items (' . implode(',', array_keys($item)) . ') VALUES (' . implode(',', array_fill(0, count($item), '?')) . ')')->execute(array_values($item));

	ob_start();

	try {
		display_reports_items(1);
	} finally {
		$html = (string) ob_get_clean();
	}

	preg_match_all('/<td class="nowrap">(.*?)<\/td>/', $html, $cells);

	return $cells[1][0];
}

beforeEach(function () : void {
	$_SESSION = ['sess_user_id' => 5];

	$GLOBALS['item_types'] = [1 => 'Graph', 3 => 'Tree', 5 => 'Device'];

	$GLOBALS['item_names_unrestricted'] = false;
	$GLOBALS['branch_lookup_failed']    = false;

	$db = new \PDO('sqlite::memory:');
	$db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
	$db->exec("CREATE TABLE reports (id INTEGER, cformat TEXT, user_id INTEGER);
		CREATE TABLE reports_items (id INTEGER, report_id INTEGER, sequence INTEGER, item_type INTEGER, tree_id INTEGER, branch_id INTEGER, tree_cascade TEXT, graph_name_regexp TEXT, host_id INTEGER, graph_template_id INTEGER, local_graph_id INTEGER, timespan INTEGER, align INTEGER, font_size INTEGER, item_text TEXT);
		CREATE TABLE graph_templates_graph (local_graph_id INTEGER, title_cache TEXT);
		CREATE TABLE host (id INTEGER, description TEXT);
		CREATE TABLE graph_templates (id INTEGER, name TEXT);
		CREATE TABLE graph_tree (id INTEGER, name TEXT, enabled TEXT);
		CREATE TABLE graph_tree_items (id INTEGER, parent INTEGER, graph_tree_id INTEGER, host_id INTEGER, site_id INTEGER, title TEXT);
		INSERT INTO reports VALUES (1, '', 5);
		INSERT INTO graph_templates_graph VALUES (2, 'graph-2'), (3, 'graph-3');
		INSERT INTO host VALUES (1, 'host-1'), (2, 'host-2');
		INSERT INTO graph_templates VALUES (1, 'template-1'), (2, 'template-2');
		INSERT INTO graph_tree VALUES (1, 'tree-1', 'on'), (2, 'tree-2', 'on'), (4, 'tree-4', ''), (6, 'tree-6', NULL);
		INSERT INTO graph_tree_items VALUES (10, 0, 2, 0, 0, 'branch-10'), (11, 0, 2, 0, 0, 'branch-11'), (12, 0, 2, 2, 0, ''), (13, 0, 2, 1, 0, ''),
			(14, 11, 2, 0, 7, 'site-14'), (15, 0, 2, 0, 7, 'site-15'), (16, 0, 1, 0, 0, 'branch-16'), (18, 0, 2, 98, 0, ''),
			(40, 0, 4, 0, 0, 'branch-40'), (42, 0, 4, 2, 0, ''), (60, 0, 6, 0, 0, 'branch-60'), (80, 0, 8, 0, 0, 'branch-80');");

	$GLOBALS['item_names_db'] = $db;
});

test('a failed branch lookup never displays its saved name', function () : void {
	$GLOBALS['branch_lookup_failed'] = true;

	expect(item_names_details(['tree_id' => 2, 'branch_id' => 10]))->toBe('Tree: tree-2, Branch: Deleted');
});

test('the item list names only what the user may view', function (array $item, string $restricted, string $unrestricted) : void {
	expect(item_names_details($item))->toBe($restricted);

	$GLOBALS['item_names_unrestricted'] = true;

	expect(item_names_details($item))->toBe($unrestricted);
})->with([
	'any graph'                 => [['item_type' => 1, 'local_graph_id' => -1], 'Graph: Any', 'Graph: Any'],
	'no graph'                  => [['item_type' => 1], 'Graph: None', 'Graph: None'],
	'a permitted graph'         => [['item_type' => 1, 'local_graph_id' => 2], 'Graph: graph-2', 'Graph: graph-2'],
	'another graph'             => [['item_type' => 1, 'local_graph_id' => 3], 'Graph: Restricted', 'Graph: graph-3'],
	'a permitted device'        => [['item_type' => 5, 'host_id' => 2, 'graph_template_id' => 2], 'Device: host-2, Graph Template: template-2', 'Device: host-2, Graph Template: template-2'],
	'another device'            => [['item_type' => 5, 'host_id' => 1, 'graph_template_id' => 1], 'Device: Restricted, Graph Template: Restricted', 'Device: host-1, Graph Template: template-1'],
	'a permitted tree'          => [['tree_id' => 2], 'Tree: tree-2', 'Tree: tree-2'],
	'another tree'              => [['tree_id' => 1, 'branch_id' => 16], 'Tree: Restricted, Branch: Restricted', 'Tree: tree-1, Branch: branch-16 (Current Branch)'],
	'a permitted branch'        => [['tree_id' => 2, 'branch_id' => 10], 'Tree: tree-2, Branch: branch-10 (Current Branch)', 'Tree: tree-2, Branch: branch-10 (Current Branch)'],
	'another branch'            => [['tree_id' => 2, 'branch_id' => 11], 'Tree: tree-2, Branch: Restricted', 'Tree: tree-2, Branch: branch-11 (Current Branch)'],
	'a permitted device branch' => [['tree_id' => 2, 'branch_id' => 12], 'Tree: tree-2, Device: host-2', 'Tree: tree-2, Device: host-2'],
	'another device branch'     => [['tree_id' => 2, 'branch_id' => 13], 'Tree: tree-2, Branch: Restricted', 'Tree: tree-2, Device: host-1'],
	'a site in another branch'  => [['tree_id' => 2, 'branch_id' => 14], 'Tree: tree-2, Branch: Restricted', 'Tree: tree-2, Branch: site-14 (Current Branch)'],
	'a site at the tree root'   => [['tree_id' => 2, 'branch_id' => 15], 'Tree: tree-2, Branch: site-15 (Current Branch)', 'Tree: tree-2, Branch: site-15 (Current Branch)'],
	'a branch of another tree'  => [['tree_id' => 2, 'branch_id' => 16], 'Tree: tree-2, Branch: Restricted', 'Tree: tree-2, Branch: Restricted'],
	'a deleted branch'          => [['tree_id' => 2, 'branch_id' => 99], 'Tree: tree-2, Branch: Deleted', 'Tree: tree-2, Branch: Deleted'],
	'a deleted device branch'   => [['tree_id' => 2, 'branch_id' => 18], 'Tree: tree-2, Device: Deleted', 'Tree: tree-2, Device: Deleted'],
	'a deleted tree'            => [['tree_id' => 99, 'branch_id' => 98], 'Tree: Deleted, Branch: Deleted', 'Tree: Deleted, Branch: Deleted'],
	'a deleted graph'           => [['item_type' => 1, 'local_graph_id' => 99], 'Graph: Deleted', 'Graph: Deleted'],
	'a deleted device'          => [['item_type' => 5, 'host_id' => 99, 'graph_template_id' => 99], 'Device: Deleted, Graph Template: Deleted', 'Device: Deleted, Graph Template: Deleted'],
	'all graph templates'       => [['item_type' => 5, 'host_id' => 2], 'Device: host-2, Graph Template: All Templates', 'Device: host-2, Graph Template: All Templates'],
]);

// Trees 4 and 6 are permitted but not published, and tree 8 has branch 80 but no row of its own.
test('the item list names no tree that is not published and no branch of one', function (array $item, string $details) : void {
	expect(item_names_details($item))->toBe($details);

	$GLOBALS['item_names_unrestricted'] = true;

	expect(item_names_details($item))->toBe($details);
})->with([
	'the whole tree'                 => [['tree_id' => 4], 'Tree: Restricted'],
	'a branch'                       => [['tree_id' => 4, 'branch_id' => 40], 'Tree: Restricted, Branch: Restricted'],
	'a device branch'                => [['tree_id' => 4, 'branch_id' => 42], 'Tree: Restricted, Branch: Restricted'],
	'a tree with no state'           => [['tree_id' => 6, 'branch_id' => 60], 'Tree: Restricted, Branch: Restricted'],
	'a branch of a tree with no row' => [['tree_id' => 8, 'branch_id' => 80], 'Tree: Deleted, Branch: Restricted'],
]);

test('the item form keeps the saved tree and branch', function (array $item, array $trees, array $branches) : void {
	$vars = cacti_fixture_source_block(dirname(__DIR__, 4) . '/lib/html_reports.php', __NAMESPACE__, '/^(\t\/\/ keep a saved tree or branch.*?^\t\}\n)/ms',
		['report_item' => $item + ['id' => 1, 'item_type' => 3], 'trees' => [2 => 'tree-2'], 'branches' => [10 => 'Branch: branch-10']]);

	expect($vars['trees'])->toBe([2 => 'tree-2'] + $trees)
		->and($vars['branches'])->toBe([10 => 'Branch: branch-10'] + $branches);
})->with([
	'both in the lists'    => [['tree_id' => 2, 'branch_id' => 10], [], []],
	'the whole tree'       => [['tree_id' => 2, 'branch_id' => 0], [], []],
	'a restricted branch'  => [['tree_id' => 2, 'branch_id' => 11], [], [11 => 'Restricted']],
	'a deleted branch'     => [['tree_id' => 2, 'branch_id' => 99], [], [99 => 'Deleted']],
	'a restricted tree'    => [['tree_id' => 1, 'branch_id' => 16], [1 => 'Restricted'], [16 => 'Restricted']],
	'a deleted tree'       => [['tree_id' => 99, 'branch_id' => 98], [99 => 'Deleted'], [98 => 'Deleted']],
	'a new item'           => [['id' => 0, 'tree_id' => 1, 'branch_id' => 16], [], []],
	'an item of a graph'   => [['item_type' => 1, 'tree_id' => 1, 'branch_id' => 16], [], []],
]);

test('the item form keeps a saved tree that is not published without its name', function (bool $unrestricted, array $item, array $trees, array $branches) : void {
	$GLOBALS['item_names_unrestricted'] = $unrestricted;

	$vars = cacti_fixture_source_block(dirname(__DIR__, 4) . '/lib/html_reports.php', __NAMESPACE__, '/^(\t\/\/ keep a saved tree or branch.*?^\t\}\n)/ms',
		['report_item' => $item + ['id' => 1, 'item_type' => 3], 'trees' => [2 => 'tree-2'], 'branches' => []]);

	expect($vars['trees'])->toBe([2 => 'tree-2'] + $trees)
		->and($vars['branches'])->toBe($branches);
})->with([false, true])->with([
	'the whole tree'       => [['tree_id' => 4, 'branch_id' => 0], [4 => 'Restricted'], []],
	'a branch'             => [['tree_id' => 4, 'branch_id' => 40], [4 => 'Restricted'], [40 => 'Restricted']],
	'a tree with no state' => [['tree_id' => 6, 'branch_id' => 60], [6 => 'Restricted'], [60 => 'Restricted']],
	'a tree with no row'   => [['tree_id' => 8, 'branch_id' => 80], [8 => 'Deleted'], [80 => 'Restricted']],
]);

test('a tree item is saved only with a published tree and a branch of that tree', function (bool $unrestricted, array $request, array $errors) : void {
	$GLOBALS['item_names_unrestricted'] = $unrestricted;

	[$saved, $fields, $location] = item_names_save($request);

	expect($fields)->toBe($errors)
		->and($saved === null)->toBe($errors !== [])
		->and($location)->toBe('Location: reports.php?action=item_edit&id=1&item_id=' . ($errors === [] ? 11 : $request['id'] ?? 0));

	if ($saved !== null) {
		expect([$saved['tree_id'], $saved['branch_id']])->toBe([$request['tree_id'], $request['branch_id'] ?? '0']);
	}
})->with([false, true])->with([
	'a published tree'                    => [['tree_id' => '2'], []],
	'a branch of a published tree'        => [['tree_id' => '2', 'branch_id' => '10'], []],
	'a device branch of a published tree' => [['tree_id' => '2', 'branch_id' => '12'], []],
	'an unpublished tree'                 => [['tree_id' => '4'], ['tree_id']],
	'a branch of an unpublished tree'     => [['tree_id' => '4', 'branch_id' => '40'], ['tree_id']],
	'a tree with no state'                => [['tree_id' => '6', 'branch_id' => '60'], ['tree_id']],
	'a tree with no row'                  => [['tree_id' => '8', 'branch_id' => '80'], ['tree_id']],
	'a branch of another tree'            => [['tree_id' => '2', 'branch_id' => '40'], ['branch_id']],
	'a branch that is gone'               => [['tree_id' => '2', 'branch_id' => '99'], ['branch_id']],
	'a branch without a tree'             => [['tree_id' => '0', 'branch_id' => '40'], ['branch_id']],
	'a saved item of an unpublished tree' => [['id' => '1', 'sequence' => '1', 'tree_id' => '4', 'branch_id' => '40'], ['tree_id']],
]);

test('a tree item is saved only with a tree the user may view', function () : void {
	expect(item_names_save(['tree_id' => '1', 'branch_id' => '16'])[1])->toBe(['tree_id']);

	$GLOBALS['item_names_unrestricted'] = true;

	expect(item_names_save(['tree_id' => '1', 'branch_id' => '16'])[1])->toBe([]);
});

test('a graph or device item is saved only with a graph or device the user may view', function (array $request, array $restricted) : void {
	[$saved, $fields] = item_names_save($request);

	expect($fields)->toBe($restricted)
		->and($saved === null)->toBe($restricted !== []);

	$GLOBALS['item_names_unrestricted'] = true;

	[$saved, $fields] = item_names_save($request);

	expect($fields)->toBe([])
		->and(array_intersect_key($saved, $request))->toEqual($request);
})->with([
	'a permitted graph'                             => [['item_type' => '1', 'local_graph_id' => '2'], []],
	'another graph'                                 => [['item_type' => '1', 'local_graph_id' => '3'], ['local_graph_id']],
	'a permitted graph with other filters'          => [['item_type' => '1', 'local_graph_id' => '2', 'host_id' => '1', 'graph_template_id' => '1'], []],
	'a permitted device'                            => [['item_type' => '5', 'host_id' => '2', 'graph_template_id' => '2'], []],
	'another device'                                => [['item_type' => '5', 'host_id' => '1', 'graph_template_id' => '2'], ['host_id']],
	'a permitted device and another graph template' => [['item_type' => '5', 'host_id' => '2', 'graph_template_id' => '1'], []],
	'any device'                                    => [['item_type' => '5', 'host_id' => '-1', 'graph_template_id' => '-1'], []],
	'no device'                                     => [['item_type' => '5', 'host_id' => '0'], []],
	'a text item with other fields'                 => [['item_type' => '2', 'item_text' => 'text', 'local_graph_id' => '3', 'host_id' => '1'], []],
]);

test('the item form names a saved graph, device and graph template only when the user may view them', function (array $item, array $restricted, array $unrestricted) : void {
	$names = static function () use ($item) : array {
		$vars = cacti_fixture_source_block(dirname(__DIR__, 4) . '/lib/html_reports.php', __NAMESPACE__, '/^(\t\/\/ Initialize for AutoComplete Values from existing Report Item\n.*?\$title_cache = __\(\'None\'\);\n\t\}\n)/ms',
			['report_item' => $item, 'host_description' => '', 'graph_template_description' => '']);

		return [$vars['host_description'], $vars['graph_template_description'], $vars['title_cache']];
	};

	expect($names())->toBe($restricted);

	$GLOBALS['item_names_unrestricted'] = true;

	expect($names())->toBe($unrestricted);
})->with([
	'permitted objects' => [['host_id' => 2, 'graph_template_id' => 2, 'local_graph_id' => 2], ['host-2', 'template-2', 'graph-2'], ['host-2', 'template-2', 'graph-2']],
	'other objects'     => [['host_id' => 1, 'graph_template_id' => 1, 'local_graph_id' => 3], ['Restricted', 'Restricted', 'Restricted'], ['host-1', 'template-1', 'graph-3']],
	'deleted objects'   => [['host_id' => 99, 'graph_template_id' => 99, 'local_graph_id' => 99], ['Deleted', 'Deleted', 'Deleted'], ['Deleted', 'Deleted', 'Deleted']],
	'any object'        => [['host_id' => '-1', 'graph_template_id' => '-1', 'local_graph_id' => 0], ['Any', 'Any', 'None'], ['Any', 'Any', 'None']],
	'no object'         => [['host_id' => '0', 'graph_template_id' => '0', 'local_graph_id' => 0], ['None', 'None', 'None'], ['None', 'None', 'None']],
]);

test('an item of another type is saved whatever its tree fields hold', function () : void {
	[$saved, $fields] = item_names_save(['item_type' => '1', 'local_graph_id' => '2', 'tree_id' => '4', 'branch_id' => '40']);

	expect($fields)->toBe([])
		->and($saved['local_graph_id'])->toBe('2');
});

test('the branch list of another tree is sent with the item form', function (int $tree_id, array $options) : void {
	$dom = new \DOMDocument();
	$dom->loadHTML(reports_get_branch_select($tree_id));

	$select = $dom->getElementsByTagName('select')->item(0);
	$found  = [];

	foreach ($select->getElementsByTagName('option') as $option) {
		$found[$option->getAttribute('value')] = $option->textContent;
	}

	// a browser sends a field only when it has a name
	expect($select->getAttribute('name'))->toBe('branch_id')
		->and($select->getAttribute('id'))->toBe('branch_id')
		->and($found)->toBe($options);
})->with([
	'one tree'              => [2, [0 => 'All', 10 => 'Branch: branch-10']],
	'a tree without branch' => [3, [0 => 'All']],
	'no tree'               => [0, [0 => 'All', 10 => 'Branch: branch-10', 16 => 'Branch: branch-16']],
]);
