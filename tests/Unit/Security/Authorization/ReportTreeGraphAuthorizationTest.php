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

namespace CactiReportTreeGraphFixture;

/*
 * A Tree item of a report names and draws only the graphs the report owner may
 * view, whichever way the tree holds them: directly, in a branch, or on a device.
 */

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$include_dir = sys_get_temp_dir() . '/cacti-report-tree-' . getmypid();
mkdir($include_dir);

// the arrays and libraries the function includes are faked below
foreach (['global_arrays', 'data_query', 'html_tree', 'html_utility'] as $file) {
	file_put_contents("$include_dir/$file.php", '');
}

$GLOBALS['report_tree_include_dir'] = $include_dir;

register_shutdown_function(static function () use ($include_dir) : void {
	array_map(unlink(...), glob("$include_dir/*.php"));
	rmdir($include_dir);
});

const OWNER  = 50;
const VIEWER = 1;

foreach (['HOST_GROUPING_GRAPH_TEMPLATE' => 1, 'HOST_GROUPING_DATA_QUERY_INDEX' => 2] as $name => $value) {
	define(__NAMESPACE__ . '\\' . $name, $value);
}

function report_tree_query(string $sql, array $params) : \PDOStatement {
	$statement = $GLOBALS['report_tree_db']->prepare($sql);
	$statement->execute($params);

	return $statement;
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	return report_tree_query($sql, $params)->fetchColumn();
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return report_tree_query($sql, $params)->fetch(\PDO::FETCH_ASSOC) ?: [];
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return report_tree_query($sql, $params)->fetchAll(\PDO::FETCH_ASSOC);
}

// The owner may view graph 801 only. The signed in user may view every graph.
function is_graph_allowed(mixed $local_graph_id, int $user_id = 0) : bool {
	return $user_id === OWNER ? (int) $local_graph_id === 801 : true;
}

function is_device_allowed(mixed $device_id, int $user_id = 0) : bool {
	return true;
}

function is_graph_template_allowed(mixed $template_id, int $user_id = 0) : bool {
	return true;
}

function read_user_setting(string $name) : string {
	return '';
}

function get_timespan(array &$span, mixed $time, mixed $timespan, mixed $first_weekday) : void {
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function __(string $text) : string {
	return $text;
}

function html_escape(mixed $value) : string {
	return htmlspecialchars((string) $value, ENT_QUOTES);
}

function array_rekey(array $rows, string $key, string $value) : array {
	return array_column($rows, $value, $key);
}

function reports_graph_area(array $graphs) : string {
	$names = '';

	foreach ($graphs as $graph) {
		$names .= '<img id="' . $graph['local_graph_id'] . '">';
	}

	return $names;
}

// usort() looks the sort function up by its global name
require_once dirname(__DIR__, 4) . '/lib/reports.php';

cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/reports.php', 'reports_expand_tree', __NAMESPACE__);

function report_tree_html(int $parent, string $cascade, bool $format_ok = false) : string {
	global $config;

	$config['include_path'] = $config['library_path'] = $GLOBALS['report_tree_include_dir'];

	$report = ['user_id' => OWNER];
	$item   = ['tree_id' => 1, 'branch_id' => $parent, 'tree_cascade' => $cascade, 'graph_name_regexp' => '', 'timespan' => 1, 'align' => 1, 'font_size' => 10];

	return reports_expand_tree($report, $item, $parent, 1, $format_ok, 'modern', $cascade === 'on');
}

beforeEach(function () : void {
	$_SESSION             = ['sess_user_id' => VIEWER];
	$GLOBALS['alignment'] = [1 => 'left'];

	$db = new \PDO('sqlite::memory:');
	$db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
	$db->exec("CREATE TABLE graph_tree (id INTEGER, name TEXT);
		CREATE TABLE graph_tree_items (id INTEGER, parent INTEGER, position INTEGER, graph_tree_id INTEGER, local_graph_id INTEGER, title TEXT, host_id INTEGER, host_grouping_type INTEGER);
		CREATE TABLE host (id INTEGER, description TEXT);
		CREATE TABLE graph_templates (id INTEGER, name TEXT);
		CREATE TABLE graph_local (id INTEGER, graph_template_id INTEGER, host_id INTEGER, snmp_query_id INTEGER, snmp_index TEXT);
		CREATE TABLE graph_templates_graph (local_graph_id INTEGER, title_cache TEXT);
		INSERT INTO graph_tree VALUES (1, 'Tree');
		INSERT INTO host VALUES (9, 'Router');
		INSERT INTO graph_local VALUES (801, 0, 9, 0, ''), (802, 0, 9, 0, '');
		INSERT INTO graph_templates_graph VALUES (801, 'Permitted graph'), (802, 'Other graph');
		INSERT INTO graph_tree_items VALUES
			(1, 0, 1, 1, 801, '', 0, 1), (2, 0, 2, 1, 802, '', 0, 1), (3, 0, 3, 1, 0, 'Branch', 0, 1),
			(4, 3, 1, 1, 802, '', 0, 1), (5, 3, 2, 1, 801, '', 0, 1), (6, 0, 4, 1, 0, '', 9, 1);");

	$GLOBALS['report_tree_db'] = $db;
});

test('a tree item names and draws only the graphs of the report owner', function (int $parent, string $cascade, bool $format_ok) : void {
	$html = report_tree_html($parent, $cascade, $format_ok);

	expect($html)->toContain('<img id="801">')
		->not->toContain('Other graph')
		->not->toContain('<img id="802">');
})->with([
	'the tree root'                        => [0, '', false],
	'the tree root with a format file'     => [0, '', true],
	'a branch'                             => [3, '', false],
	'a device'                             => [6, '', false],
	'the tree root and its branches'       => [0, 'on', false],
	'a branch and its branches'            => [3, 'on', false],
	'a device with its graphs by template' => [6, 'on', false],
]);

test('a permitted graph keeps its title', function () : void {
	expect(report_tree_html(3, ''))->toContain('Branch >  Permitted graph');
});
