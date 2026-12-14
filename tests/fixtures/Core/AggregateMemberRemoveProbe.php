<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Takes graphs out of an aggregate graph the way a command line script or the device
 * page does it. include/global.php loads lib/aggregate.php for them, and nothing else
 * of the aggregate code. The aggregate in this database has no settings to rebuild from,
 * so a removal starts, stops at the rebuild and has to restore the members.
 *
 * argv: aggregate graph, JSON list of member graphs.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';

$root   = dirname(__DIR__, 3);
$config = array('base_path' => $root, 'library_path' => $root . '/lib');

$database_hostname = 'localhost';
$database_port     = 3306;
$database_default  = 'cacti';

$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE graph_local (id INTEGER PRIMARY KEY)');
$pdo->exec('CREATE TABLE aggregate_graphs (id INTEGER PRIMARY KEY, local_graph_id INTEGER, aggregate_template_id INTEGER)');
$pdo->exec('CREATE TABLE aggregate_graphs_items (aggregate_graph_id INTEGER, local_graph_id INTEGER)');
$pdo->exec('INSERT INTO graph_local VALUES (10), (11), (12)');
$pdo->exec('INSERT INTO aggregate_graphs VALUES (1, 10, 5)');
$pdo->exec('INSERT INTO aggregate_graphs_items VALUES (1, 11), (1, 12)');

$database_sessions = array("$database_hostname:$database_port:$database_default" => $pdo);

function db_query_rows($sql, $params) {
	$statement = $GLOBALS['pdo']->prepare(str_replace(' FOR UPDATE', '', $sql));
	$statement->execute($params);

	return $statement;
}

function db_fetch_cell_prepared($sql, $params = array()) {
	return db_query_rows($sql, $params)->fetchColumn();
}

function db_execute_prepared($sql, $params = array()) {
	return db_query_rows($sql, $params) !== false;
}

/* the settings of the aggregate template */
function db_fetch_assoc_prepared($sql, $params = array()) {
	$GLOBALS['rebuilds'][$params[0]] = true;

	return array();
}

function db_fetch_row_prepared($sql, $params = array()) {
	return array();
}

function array_rekey($array, $key, $values) {
	return array();
}

function cacti_sizeof($array) {
	return is_array($array) ? count($array) : 0;
}

function db_begin_transaction() {
	return $GLOBALS['pdo']->beginTransaction();
}

function db_commit_transaction() {
	return $GLOBALS['pdo']->commit();
}

function db_rollback_transaction() {
	return $GLOBALS['pdo']->rollBack();
}

function cacti_log($message) {
	$GLOBALS['logged'][] = $message;
}

function raise_message($id) {
	$GLOBALS['messages'][] = $id;
}

$logged = $messages = $rebuilds = array();

require $root . '/lib/aggregate.php';

$returned = api_aggregate_disassociate((int) $argv[1], json_decode($argv[2], true));

print json_encode(array(
	'returned' => $returned,
	'rebuilds' => array_keys($rebuilds),
	'messages' => $messages,
	'members'  => $pdo->query('SELECT local_graph_id FROM aggregate_graphs_items ORDER BY local_graph_id')->fetchAll(PDO::FETCH_COLUMN),
	'open'     => $pdo->inTransaction(),
	'logged'   => $logged
), JSON_THROW_ON_ERROR);
