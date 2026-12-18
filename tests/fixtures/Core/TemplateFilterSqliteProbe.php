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
 * Runs the unchanged filter dropdown blocks of host_templates.php and
 * graph_templates_items.php against an SQLite copy of the tables they read and
 * prints the ids each dropdown would list.
 *
 * argv[1]: scenario, argv[2]: JSON request values, argv[3]: JSON locals
 */

namespace CactiTemplateFilterSqliteProbe;

use PDO;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);

require $root . '/tests/Helpers/SourceSlice.php';

$GLOBALS['request'] = json_decode($argv[2] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
$locals             = json_decode($argv[3] ?? '{}', true, 512, JSON_THROW_ON_ERROR);

$pdo = new PDO('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));

$pdo->exec('CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, hash TEXT, name TEXT)');
$pdo->exec('CREATE TABLE host_template (id INTEGER PRIMARY KEY, hash TEXT, name TEXT, class TEXT)');
$pdo->exec('CREATE TABLE host_template_graph (host_template_id INTEGER, graph_template_id INTEGER)');
$pdo->exec('CREATE TABLE snmp_query_graph (id INTEGER PRIMARY KEY, hash TEXT, snmp_query_id INTEGER, name TEXT, graph_template_id INTEGER)');
$pdo->exec('CREATE TABLE host_template_snmp_query (host_template_id INTEGER, snmp_query_id INTEGER)');
$pdo->exec('CREATE TABLE data_template (id INTEGER PRIMARY KEY, hash TEXT, name TEXT)');
$pdo->exec('CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY, hash TEXT, local_data_id INTEGER, data_template_id INTEGER, data_source_name TEXT)');

/* two linux device templates, one with a graph template and one with a data query graph */
$pdo->exec("INSERT INTO host_template (id, hash, name, class) VALUES (1,'h1','Linux A','linux'),(2,'h2','Linux B','linux'),(3,'h3','Win','windows')");
$pdo->exec("INSERT INTO graph_templates (id, hash, name) VALUES (10,'g10','GT A'),(11,'g11','GT B'),(12,'g12','GT C dq')");
$pdo->exec("INSERT INTO host_template_graph (host_template_id, graph_template_id) VALUES (1,10),(3,11)");
$pdo->exec("INSERT INTO snmp_query_graph (id, hash, snmp_query_id, name, graph_template_id) VALUES (1,'q1',5,'dq g',12)");
$pdo->exec("INSERT INTO host_template_snmp_query (host_template_id, snmp_query_id) VALUES (2,5)");

/* template items of two data templates, and one item of a data source */
$pdo->exec("INSERT INTO data_template (id, hash, name) VALUES (20,'d20','DT X'),(21,'d21','DT Y')");
$pdo->exec("INSERT INTO data_template_rrd (id, hash, local_data_id, data_template_id, data_source_name) VALUES (100,'r100',0,20,'in'),(101,'r101',0,20,'out'),(102,'r102',0,21,'load'),(103,'',7,21,'load')");

$GLOBALS['pdo'] = $pdo;

function db_fetch_assoc($sql) {
	return $GLOBALS['pdo']->query($sql)->fetchAll();
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	$statement = $GLOBALS['pdo']->prepare($sql);

	/* MariaDB compares '0' = 0 as numbers, SQLite does so only for integer bindings */
	foreach (array_values($params) as $index => $value) {
		$numeric = is_int($value) || (is_string($value) && preg_match('/^-?[0-9]+$/D', $value) === 1);

		$statement->bindValue($index + 1, $numeric ? (int) $value : $value, $numeric ? PDO::PARAM_INT : PDO::PARAM_STR);
	}

	$statement->execute();

	return $statement->fetchAll();
}

function get_request_var($name) {
	return $GLOBALS['request'][$name] ?? '';
}

function get_filter_request_var($name) {
	return (int) ($GLOBALS['request'][$name] ?? 0);
}

function isset_request_var($name) {
	return isset($GLOBALS['request'][$name]);
}

function html_escape($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function __($text) {
	return $text;
}

$ids = static function (array $rows) : array {
	return array_map('intval', array_column($rows, 'id'));
};

switch ($argv[1] ?? '') {
	case 'host-class':
		$vars = cacti_fixture_source_block(
			$root . '/host_templates.php',
			__NAMESPACE__,
			"/\\n\\t*(if \\(get_request_var\\('class'\\) == -1\\) \\{.*?\\n\\t*\\})\\n\\n\\t*if \\(cacti_sizeof\\(\\\$graph_templates\\)\\)/s"
		);

		print json_encode($ids($vars['graph_templates']));

		break;
	case 'ajax-data-sources':
		ob_start();

		cacti_fixture_source_block(
			$root . '/graph_templates_items.php',
			__NAMESPACE__,
			"/case 'ajax_data_sources':\\n(.*?print \\\$output;)/s"
		);

		preg_match_all('/<option value="(\d+)"/', (string) ob_get_clean(), $matches);

		print json_encode(array_map('intval', $matches[1]));

		break;
	case 'item-edit':
		$vars = cacti_fixture_source_block(
			$root . '/graph_templates_items.php',
			__NAMESPACE__,
			"/\\n(\\t\\/\\* data_template_id is always set.*?ORDER BY dt\\.name, dtr\\.data_source_name\";)/s",
			array_merge(array('struct_graph_item' => array()), $locals)
		);

		print json_encode($ids(db_fetch_assoc($vars['struct_graph_item']['task_item_id']['sql'])));

		break;
	default:
		fwrite(STDERR, 'unknown scenario');
		exit(1);
}
