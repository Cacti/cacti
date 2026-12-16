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
 * Run cli/remove_graphs.php with the words of this command line and without a
 * database. The last line of the output is JSON: the query for the graphs and
 * the graphs that the script gave to api_delete_graphs().
 *
 *   php RemoveGraphsFilters.php --host-id=3 --force
 */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

define('POLLER_ID', 1);
define('COPYRIGHT_YEARS', '');

$GLOBALS['asked'] = ['sql' => null, 'values' => null, 'removed' => null];

function getGraphTemplates() : array {
	return [];
}

function getHostTemplates() : array {
	return [];
}

function get_cacti_cli_version() : string {
	return '';
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function validate_is_regex(string $regex) : bool|string {
	return @preg_match("'$regex'", '') !== false ? true : 'not valid';
}

function db_fetch_assoc(string $sql) : array {
	return db_fetch_assoc_prepared($sql);
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	$GLOBALS['asked']['sql']    = trim((string) preg_replace(['/^.*WHERE /s', '/\s+/'], ['', ' '], $sql));
	$GLOBALS['asked']['values'] = $params;

	// the test of the regular expressions gives a database with graphs
	if (getenv('CACTI_REMOVE_GRAPHS_DSN') !== false) {
		$server = new PDO(getenv('CACTI_REMOVE_GRAPHS_DSN'), getenv('CACTI_TEST_MYSQL_USER') ?: 'root', getenv('CACTI_TEST_MYSQL_PASS') ?: 'root', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
		$query  = $server->prepare($sql);
		$query->execute($params);

		return $query->fetchAll(PDO::FETCH_ASSOC);
	}

	return [['id' => 5, 'title_cache' => 'Load']];
}

function array_rekey(array $rows, string $key, string $value) : array {
	return array_column($rows, $value, $key);
}

function api_delete_graphs(array &$ids, int $type) : void {
	$GLOBALS['asked']['removed'] = array_values($ids);
}

register_shutdown_function(static function () : void {
	print PHP_EOL . json_encode($GLOBALS['asked'], JSON_THROW_ON_ERROR) . PHP_EOL;
});

$script = dirname(__DIR__, 3) . '/cli/remove_graphs.php';

// the functions above take the place of the files that the script loads
cacti_fixture_map_require($script, array_map(static fn () : string => '', preg_grep('/^require/', array_combine(range(1, count(file($script))), file($script)))));
