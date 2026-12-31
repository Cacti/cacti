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
 * Close database connections of lib/database.php that the server on
 * CACTI_PROCESS_TEST_DSN has already dropped, and print what is left as JSON.
 */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 3);

require_once $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/SourceSlice.php';
require_once $root . '/include/global_constants.php';
require_once $root . '/lib/database.php';

foreach (['cacti_count', 'cacti_object_hash', 'cacti_sizeof', 'clean_up_lines'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}

define('POLLER_ID', 1);
// without a config.php, the globals below are the configuration
$include = sys_get_temp_dir() . '/cacti_close_' . getmypid() . '/include';

mkdir($include, 0700, true);
define('CACTI_PATH_INCLUDE', $include);

function cacti_log(string $message, bool $output = false, string $facility = 'CMDPHP', mixed $level = '') : void {
}

function cacti_debug_backtrace(mixed ...$arguments) : void {
}

preg_match('/host=([^;]+)(?:;port=(\d+))?/', getenv('CACTI_PROCESS_TEST_DSN') ?: 'host=' . getenv('CACTI_DQ_DB_HOST') . ';port=' . getenv('CACTI_DQ_DB_PORT'), $server);

$database_hostname = $server[1];
$database_port     = (int) ($server[2] ?? 3306);
$database_username = getenv('CACTI_TEST_MYSQL_USER') ?: 'root';
$database_password = getenv('CACTI_TEST_MYSQL_PASS') ?: 'root';
$database_type     = 'mysql';
$database_retries  = 0;
$database_persist  = false;
$database_default  = 'cacti_close_' . bin2hex(random_bytes(6));
$admin             = new PDO("mysql:host=$database_hostname;port=$database_port", $database_username, $database_password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$second_database   = $database_default . '_2';

foreach ([$database_default, $second_database] as $name) {
	$admin->exec("CREATE DATABASE $name");
	$admin->exec("CREATE TABLE $name.version (cacti VARCHAR(20))");
}

$connect = static fn (string $name) : mixed => db_connect_real($database_hostname, $database_username, $database_password, $name, 'mysql', $database_port, 0);
$id      = static fn (mixed $connection = false) : int => (int) db_fetch_cell('SELECT CONNECTION_ID()', '', true, $connection);
$open    = static function (string $name) use ($admin) : int {
	// the server takes a moment to end a killed session
	usleep(200000);

	return (int) $admin->query('SELECT COUNT(*) FROM information_schema.processlist WHERE db = ' . $admin->quote($name))->fetchColumn();
};
$close = static function (string $name, mixed $connection) use (&$database_sessions, $database_hostname, $database_port, $open) : array {
	$slot    = "$database_hostname:$database_port:$name";
	$before  = $database_sessions[$slot] ?? null;
	$started = microtime(true);
	$result  = db_close($connection);
	$waited  = microtime(true) - $started;
	$after   = $database_sessions[$slot] ?? null;

	return [
		'result'             => $result,
		'handle'             => $connection,
		'slot'               => $after === null ? 'empty' : ($after === $before ? 'unchanged' : 'another connection'),
		'no wait'            => $waited < 4,
		'server connections' => $open($name),
	];
};

try {
	$result = [];

	$connect($database_default);
	$result['live'] = $close($database_default, false);

	// the default connection, closed as cmd.php and bottom_footer() do
	$connect($database_default);
	$admin->exec('KILL ' . $id());
	usleep(200000);
	$result['default'] = $close($database_default, false);

	// a connection passed by its handle
	$connect($database_default);
	$second = $connect($second_database);
	$admin->exec('KILL ' . $id($second));
	usleep(200000);
	$result['passed'] = $close($second_database, $second);
	// the slot keeps a passed handle, which is replaced on its next use
	$result['passed again'] = db_fetch_cell("SELECT 'open again'", '', true, $second);

	// a later connection still replaces itself when it is lost
	$admin->exec('KILL ' . $id());
	usleep(200000);
	$result['after'] = db_fetch_cell("SELECT 'open again'");

	print json_encode($result) . PHP_EOL;
} finally {
	db_close();
	$admin->exec("DROP DATABASE IF EXISTS $database_default");
	$admin->exec("DROP DATABASE IF EXISTS $second_database");

	rmdir($include);
	rmdir(dirname($include));
}
