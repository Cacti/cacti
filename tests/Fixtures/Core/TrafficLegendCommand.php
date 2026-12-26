<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
 */

/*
 * Run cli/update_traffic_legends_max_peak.php with the words of this command
 * line against the SQLite database named by CACTI_TRAFFIC_LEGEND_DB.
 *
 *   CACTI_TRAFFIC_LEGEND_DB=/tmp/x.sqlite php TrafficLegendCommand.php --apply
 *
 * CACTI_TRAFFIC_LEGEND_POLLER sets POLLER_ID, CACTI_TRAFFIC_LEGEND_REMOTE says
 * whether the main database can be reached from a remote collector, and
 * CACTI_TRAFFIC_LEGEND_LOCK is the GET_LOCK() result.
 */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

define('POLLER_ID', (int) (getenv('CACTI_TRAFFIC_LEGEND_POLLER') ?: 1));
define('COPYRIGHT_YEARS', '2004-2026');

$remote_db_cnn_id = getenv('CACTI_TRAFFIC_LEGEND_REMOTE') !== false ? new stdClass() : null;

function traffic_database() : PDO {
	static $db;

	return $db ??= new PDO('sqlite:' . getenv('CACTI_TRAFFIC_LEGEND_DB'), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

function get_cacti_cli_version() : string {
	return '1.3.0';
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function db_switch_remote_to_main() : bool {
	return getenv('CACTI_TRAFFIC_LEGEND_REMOTE') === 'up';
}

function db_execute(string $sql) : bool {
	return traffic_database()->exec($sql === 'START TRANSACTION' ? 'BEGIN' : $sql) !== false;
}

function db_execute_prepared(string $sql, array $params) : bool {
	return traffic_database()->prepare($sql)->execute($params);
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	$statement = traffic_database()->prepare(str_replace(' FOR UPDATE', '', $sql));
	$statement->execute($params);

	return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function db_fetch_cell_prepared(string $sql, array $params) : mixed {
	if (str_contains($sql, 'GET_LOCK')) {
		return getenv('CACTI_TRAFFIC_LEGEND_LOCK') === false ? 1 : (int) getenv('CACTI_TRAFFIC_LEGEND_LOCK');
	}

	if (str_contains($sql, 'RELEASE_LOCK')) {
		fwrite(STDERR, "released\n");

		return 1;
	}

	return db_fetch_assoc_prepared($sql, $params)[0]['id'] ?? false;
}

function sql_save(array $row, string $table) : int|string {
	$columns = implode(', ', array_keys($row));
	$values  = implode(', ', array_fill(0, count($row), '?'));
	db_execute_prepared("REPLACE INTO $table ($columns) VALUES ($values)", array_values($row));

	return traffic_database()->lastInsertId();
}

$script = dirname(__DIR__, 3) . '/cli/update_traffic_legends_max_peak.php';

// The script exits before cacti_fixture_map_require() can remove its copy.
// Coverage is recorded by earlier shutdown functions, so remove it last.
register_shutdown_function(static function () : void {
	foreach (array_keys($GLOBALS['cacti_fixture_source_map'] ?? []) as $temporary) {
		if (is_file($temporary)) {
			unlink($temporary);
		}
	}
});

// The stubs above take the place of cli_check.php; the script runs in a function scope.
cacti_fixture_map_require($script, [26 => 'global $remote_db_cnn_id;']);
