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
 * Runs the unchanged request dispatch and aggregate_template_save() of
 * aggregate_templates.php against an SQLite copy of the aggregate tables,
 * and prints the tables, the raised messages and whether the request was
 * refused. The request helpers are the unchanged ones of lib/html_utility.php;
 * the graph rebuild that follows a save is recorded, not run.
 */

namespace CactiAggregateTemplateFixture;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
$root = dirname(__DIR__, 3);
require $root . '/include/global_constants.php';

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

$_SESSION = array('sess_user_id' => 1);
$_POST    = $scenario['request'];
$_REQUEST = $scenario['request'];

$GLOBALS['raised']  = array();
$GLOBALS['refused'] = null;
$GLOBALS['pushed']  = array();

foreach (array('isset_request_var', 'isempty_request_var', 'set_request_var', 'get_request_var', 'get_nfilter_request_var', 'get_filter_request_var', 'html_filter_accepts_array') as $function) {
	\cacti_fixture_source_function($root . '/lib/html_utility.php', $function, __NAMESPACE__);
}

\cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_sizeof', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/functions.php', 'array_rekey', __NAMESPACE__);
\cacti_fixture_source_function($root . '/aggregate_templates.php', 'aggregate_template_save', __NAMESPACE__);

$db = new \PDO('sqlite::memory:');
$db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$db->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
$db->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, true);

$columns = "gprint_prefix TEXT DEFAULT '', gprint_format TEXT DEFAULT '', graph_type INTEGER DEFAULT 0, total INTEGER DEFAULT 0, total_type INTEGER DEFAULT 0, total_prefix TEXT DEFAULT '', order_type INTEGER DEFAULT 0, user_id INTEGER DEFAULT 0";
$db->exec("CREATE TABLE aggregate_graph_templates (id INTEGER PRIMARY KEY, name TEXT DEFAULT '', graph_template_id INTEGER DEFAULT 0, $columns)");
$db->exec("CREATE TABLE aggregate_graphs (id INTEGER PRIMARY KEY, aggregate_template_id INTEGER DEFAULT 0, template_propogation TEXT DEFAULT '', local_graph_id INTEGER DEFAULT 0, $columns)");
$db->exec('CREATE TABLE aggregate_graph_templates_graph (aggregate_template_id INTEGER PRIMARY KEY)');
$db->exec('CREATE TABLE aggregate_graph_templates_item (aggregate_template_id INTEGER, graph_templates_item_id INTEGER, sequence INTEGER, color_template INTEGER, t_graph_type_id TEXT, graph_type_id INTEGER, t_cdef_id TEXT, cdef_id INTEGER, item_skip TEXT, item_total TEXT)');
$db->exec('CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, local_graph_id INTEGER DEFAULT 0, graph_template_id INTEGER DEFAULT 0, sequence INTEGER DEFAULT 0)');

$tables = array('aggregate_graph_templates', 'aggregate_graphs', 'aggregate_graph_templates_graph', 'aggregate_graph_templates_item', 'graph_templates_item');

foreach ($scenario['db'] ?? array() as $table => $rows) {
	/* the scenario names only the tables created above and plain column names */
	if (!in_array($table, $tables, true)) {
		throw new \InvalidArgumentException('Unknown table: ' . $table);
	}

	foreach ($rows as $row) {
		foreach (array_keys($row) as $column) {
			if (preg_match('/^[a-z_]+$/', $column) !== 1) {
				throw new \InvalidArgumentException('Invalid column: ' . $column);
			}
		}

		$db->prepare('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row)); // NOSONAR the table and columns are checked against the fixture schema above
	}
}

function db() {
	return $GLOBALS['db'];
}

function db_execute_prepared($sql, $params = array()) {
	db()->prepare($sql)->execute($params);

	return true;
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	$statement = db()->prepare($sql);
	$statement->execute($params);

	return $statement->fetchAll();
}

function db_fetch_row_prepared($sql, $params = array()) {
	return db_fetch_assoc_prepared($sql, $params)[0] ?? array();
}

/* insert, or update the row with the key given */
function aggregate_sql_save($row, $table, $key = 'id', $autoinc = true) {
	if (!empty($row[$key]) && cacti_sizeof(db_fetch_row_prepared("SELECT $key FROM $table WHERE $key = ?", array($row[$key])))) {
		$id = $row[$key];
		unset($row[$key]);

		db_execute_prepared("UPDATE $table SET " . implode(' = ?, ', array_keys($row)) . " = ? WHERE $key = ?", array_merge(array_values($row), array($id)));

		return $id;
	}

	if (empty($row[$key]) && $autoinc) {
		unset($row[$key]);
	}

	db_execute_prepared("INSERT INTO $table (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')', array_values($row));

	return $autoinc ? db()->lastInsertId() : $row[$key];
}

function form_input_validate($value, $field, $regex, $allow_nulls, $message) {
	return $value;
}

function aggregate_validate_graph_type($value, $field) {
	return $value;
}

function aggregate_validate_graph_params($posted, $has_override) {
	return array();
}

function aggregate_validate_graph_items($posted, &$items) {
}

function aggregate_graph_items_save($items, $table, $manage_transaction = true) {
	return true;
}

function push_out_aggregates($aggregate_template_id, $local_graph_id = 0, $manage_transaction = true) {
	$GLOBALS['pushed'][] = $aggregate_template_id;

	return true;
}

function read_config_option($name, $force = false) {
	return '';
}

function is_error_message() {
	return false;
}

function raise_message($id, $message = '', $level = 0) {
	$GLOBALS['raised'][] = $id;
}

function cacti_log($message, $output = false, $facility = '', $level = 0) {
}

function __($text, ...$arguments) {
	return $text;
}

function html_escape($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/* the page stops here when a request variable is not valid */
function die_html_input_error($variable = null, $value = null, $message = '') {
	throw new \RuntimeException('refused ' . $variable);
}

register_shutdown_function(function () {
	$tables = array();

	foreach (array('aggregate_graph_templates', 'aggregate_graphs') as $table) {
		$tables[$table] = db()->query("SELECT * FROM $table ORDER BY id")->fetchAll();
	}

	print json_encode(array(
		'result'  => $GLOBALS['result'] ?? null,
		'action'  => $_REQUEST['action'] ?? null,
		'refused' => $GLOBALS['refused'],
		'raised'  => $GLOBALS['raised'],
		'pushed'  => $GLOBALS['pushed'],
		'tables'  => $tables,
	), JSON_THROW_ON_ERROR);
});

try {
	if ($scenario['call'] === 'dispatch') {
		/* the request check that runs before the page dispatches a save */
		\cacti_fixture_source_block($root . '/aggregate_templates.php', __NAMESPACE__, "/^(if \\(get_request_var\\('action'\\) == 'save'\\) \\{\n.*?\n\\})/ms");
	} else {
		$id = 0;
		$GLOBALS['result'] = aggregate_template_save($id);
	}
} catch (\RuntimeException $e) {
	$GLOBALS['refused'] = $e->getMessage();
}
