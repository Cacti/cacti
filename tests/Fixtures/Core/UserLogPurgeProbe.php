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
 * Runs the unchanged clear_user_log() of user_log.php on rows in SQLite and
 * prints the rows that are left as [user id, result, time].
 */

namespace CactiUserLogPurgeProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$GLOBALS['probe_db'] = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$GLOBALS['probe_db']->exec("CREATE TABLE user_auth (id INTEGER, username TEXT);
	INSERT INTO user_auth VALUES (7, 'john');
	CREATE TABLE user_log (username TEXT, user_id INTEGER, result INTEGER, time INTEGER)");

foreach (json_decode($argv[1] ?? '[[7, 0, 1], [7, 1, 2], [7, 1, 3], [7, 3, 4]]', true, 8, JSON_THROW_ON_ERROR) as [$user_id, $result, $time]) {
	$GLOBALS['probe_db']->prepare("INSERT INTO user_log VALUES ('john', ?, ?, ?)")->execute([$user_id, $result, $time]);
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function db_fetch_assoc(string $sql) : array {
	return $GLOBALS['probe_db']->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
}

function db_fetch_cell_prepared(string $sql, array $params) : mixed {
	$statement = $GLOBALS['probe_db']->prepare($sql);
	$statement->execute($params);

	return $statement->fetchColumn();
}

function db_execute(string $sql) : void {
	db_execute_prepared($sql, []);
}

function db_execute_prepared(string $sql, array $params) : void {
	// SQLite deletes a limited number of rows only through a subquery
	if (preg_match('/^\s*DELETE\s+FROM\s+user_log\s+WHERE\s+(.*?)\s+ORDER\s+BY\s+time\s+LIMIT\s+(\d+)\s*$/si', $sql, $matches)) {
		$sql = 'DELETE FROM user_log WHERE rowid IN (SELECT rowid FROM user_log WHERE ' . $matches[1] . ' ORDER BY time LIMIT ' . $matches[2] . ')';
	}

	$GLOBALS['probe_db']->prepare($sql)->execute($params);
}

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/user_log.php', 'clear_user_log', __NAMESPACE__);

clear_user_log();

print json_encode(['rows' => $GLOBALS['probe_db']->query('SELECT user_id, result, time FROM user_log ORDER BY time')->fetchAll(\PDO::FETCH_NUM)], JSON_THROW_ON_ERROR);
