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
 * Run cli/reorder_data_query.php with the words of this command line. The last
 * line of the output is JSON: the rows of data_input_data afterwards.
 *
 *   php ReorderDataQuery.php --qid=all
 *
 * Device 7 has four data sources of data query 4. The first one has all its
 * rows, the second one no row for the output type, the third one no row at all,
 * and the index of the fourth one is not in the cache. One row with ID 0 is left
 * from an earlier run.
 *
 * It uses SQLite, or a database of its own on the server CACTI_PROCESS_TEST_DSN.
 */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$dsn = getenv('CACTI_PROCESS_TEST_DSN') ?: 'sqlite::memory:';
$db  = str_starts_with($dsn, 'mysql:')
	? new PDO($dsn, getenv('CACTI_TEST_MYSQL_USER') ?: 'root', getenv('CACTI_TEST_MYSQL_PASS') ?: 'root')
	: new PDO($dsn);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

if (str_starts_with($dsn, 'mysql:')) {
	$name = 'cacti_reorder_' . bin2hex(random_bytes(6));
	$db->exec("CREATE DATABASE $name");
	$db->exec("USE $name");
	$db->exec("SET SESSION sql_mode = ''");
}

$db->exec('CREATE TABLE snmp_query (id INT, data_input_id INT)');
$db->exec('CREATE TABLE data_input (id INT)');
$db->exec('CREATE TABLE data_input_fields (id INT, data_input_id INT, type_code VARCHAR(40))');
$db->exec('CREATE TABLE data_local (id INT, data_template_id INT, host_id INT, snmp_query_id INT, snmp_index VARCHAR(20))');
$db->exec('CREATE TABLE data_template_data (id INT, local_data_id INT, data_template_id INT, data_input_id INT)');
$db->exec('CREATE TABLE host_snmp_cache (host_id INT, snmp_query_id INT, field_name VARCHAR(50), field_value VARCHAR(50), snmp_index VARCHAR(20))');
$db->exec('CREATE TABLE data_input_data (data_input_field_id INT NOT NULL DEFAULT 0, data_template_data_id INT NOT NULL DEFAULT 0, data_template_id INT NOT NULL DEFAULT 0, local_data_id INT NOT NULL DEFAULT 0, host_id INT NOT NULL DEFAULT 0, t_value VARCHAR(2), value TEXT, PRIMARY KEY (data_input_field_id, data_template_data_id))');

$db->exec('INSERT INTO snmp_query VALUES (4, 2)');
$db->exec('INSERT INTO data_input VALUES (2)');
$db->exec("INSERT INTO data_input_fields VALUES (11, 2, 'index_type'), (12, 2, 'index_value'), (13, 2, 'output_type'), (14, 2, 'hostname')");
$db->exec("INSERT INTO data_local VALUES (1, 5, 7, 4, '1'), (2, 5, 7, 4, '2'), (3, 5, 7, 4, '3'), (4, 5, 7, 4, '4')");
$db->exec('INSERT INTO data_template_data VALUES (100, 0, 5, 2), (101, 1, 5, 2), (102, 2, 5, 2), (103, 3, 5, 2), (104, 4, 5, 2)');
$db->exec("INSERT INTO host_snmp_cache VALUES (7, 4, 'ifName', 'eth1', '1'), (7, 4, 'ifName', 'eth2', '2'), (7, 4, 'ifName', 'eth3', '3')");
$db->exec("INSERT INTO data_input_data (data_input_field_id, data_template_data_id, value, data_template_id, local_data_id, host_id) VALUES (11, 101, 'ifDescr', 5, 1, 7), (12, 101, 'old', 5, 1, 7), (13, 101, '9', 5, 1, 7), (11, 102, 'ifDescr', 5, 2, 7), (12, 102, 'old', 5, 2, 7), (11, 104, 'ifDescr', 5, 4, 7), (12, 104, 'gone', 5, 4, 7), (11, 0, 'kept', 0, 0, 0)");

define('POLLER_ID', 1);
define('COPYRIGHT_YEARS', '');

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function cacti_strtolower(string $text) : string {
	return strtolower($text);
}

function get_cacti_cli_version() : string {
	return '';
}

function array_rekey(array $rows, string $key, string $value) : array {
	return array_column($rows, $value, $key);
}

function db_execute_prepared(string $sql, array $params = []) : PDOStatement {
	$query = $GLOBALS['db']->prepare($sql);
	$query->execute($params);

	return $query;
}

function db_fetch_assoc(string $sql) : array {
	return db_fetch_assoc_prepared($sql);
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return db_execute_prepared($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	return db_execute_prepared($sql, $params)->fetchColumn();
}

function update_data_query_sort_cache(int $host_id, int $data_query_id) : void {
}

function get_best_data_query_index_type(int $host_id, int $data_query_id) : string {
	return 'ifName';
}

cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/data_query.php', 'update_snmp_index_order', '');

// the functions above take the place of the files that the script loads
$script    = dirname(__DIR__, 3) . '/cli/reorder_data_query.php';
$temporary = tempnam(sys_get_temp_dir(), 'cacti-reorder-');

$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath($script);

file_put_contents($temporary, preg_replace('/^(#!.*|require.*)$/m', '', file_get_contents($script)));

register_shutdown_function(static function () : void {
	global $db, $name, $temporary;

	unlink($temporary);

	$rows = $db->query('SELECT data_template_data_id, data_input_field_id, value, data_template_id, local_data_id, host_id FROM data_input_data ORDER BY 1, 2')->fetchAll(PDO::FETCH_NUM);

	if (isset($name)) {
		$db->exec("DROP DATABASE $name");
	}

	print PHP_EOL . json_encode(array_map(static fn ($row) => implode(' ', array_map(static fn ($value) => $value ?? 'NULL', $row)), $rows)) . PHP_EOL;
});

require $temporary;
