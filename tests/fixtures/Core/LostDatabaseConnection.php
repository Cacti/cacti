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
 * Lose database connections of lib/database.php and print what happens as JSON.
 *
 * The default connection and a second one go to two databases of their own on the
 * server HELPER_DB_HOST. A connection is lost when another one kills it,
 * or cannot be replaced when its details name a port without a server.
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

foreach (['array_rekey', 'cacti_count', 'cacti_sizeof', 'cacti_object_hash', 'clean_up_lines'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}

// without a config.php, the globals below are the configuration
$config = ['poller_id' => 1, 'base_path' => '/nonexistent', 'is_web' => false];

function cacti_log($message, $output = false, $facility = 'CMDPHP', $level = '') {
	if (str_contains($message, 'connection')) {
		$GLOBALS['messages'][] = preg_replace('/ to \S+$/', ' to SERVER', $message);
	}
}

function cacti_debug_backtrace(...$arguments) {
}

function read_config_option($option) {
	return '';
}

// a script that never gets its connection back would run forever
pcntl_alarm(90);

$database_hostname = getenv('HELPER_DB_HOST');
$database_port     = getenv('HELPER_DB_PORT') ?: '3306';
$database_username = getenv('HELPER_DB_USER') ?: 'root';
$database_password = getenv('HELPER_DB_PASSWORD') ?: '';
$database_type     = 'mysql';
$database_retries  = 0;
$database_persist  = false;
$database_default  = 'cacti_lost_' . bin2hex(random_bytes(6));
$messages          = [];
$result            = [];
$admin             = new PDO("mysql:host=$database_hostname;port=$database_port", $database_username, $database_password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$second_database   = $database_default . '_2';

foreach ([$database_default, $second_database] as $name) {
	$admin->exec("CREATE DATABASE $name");
	$admin->exec("CREATE TABLE $name.version (cacti VARCHAR(20))");
	$admin->exec("CREATE TABLE $name.note (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20)) ENGINE=InnoDB");
}

$connect = static fn (string $name) : mixed => db_connect_real($database_hostname, $database_username, $database_password, $name, 'mysql', $database_port, 0);
$id      = static fn (mixed $connection = false) : int => (int) db_fetch_cell('SELECT CONNECTION_ID()', '', true, $connection);
$where   = static fn (mixed $connection = false) : string => str_replace($second_database, 'second', str_replace($database_default . ' ', 'default ', db_fetch_cell('SELECT DATABASE()', '', true, $connection) . ' '));
$lose    = static function (mixed $connection = false) use ($admin, $id) : int {
	$lost = $id($connection);
	$admin->exec("KILL $lost");
	usleep(200000);

	return $lost;
};
$notes = static fn (string $name) : array => $admin->query("SELECT name FROM $name.note ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);

try {
	$connect($database_default);
	$second    = $connect($second_database);
	$borrowed  = $second;
	$configure = [$database_hostname, $database_port, $database_default];

	// a statement on the second connection, whose handle is passed by value
	$main    = $id();
	$lost    = $lose($second);
	$started = microtime(true);
	$written = db_execute("INSERT INTO note (name) VALUES ('second')", true, $second);
	$insert  = [db_affected_rows($second), (int) db_fetch_insert_id($second)];

	$result['second'] = [
		'written'         => [$written, $insert, $notes($database_default), $notes($second_database)],
		'replaced'        => [$id($second) !== $lost, $where($second), $id($second) === $id($connect($second_database))],
		'default is open' => [$id() === $main, $where(), $configure === [$database_hostname, $database_port, $database_default]],
		'waited once'     => microtime(true) - $started < 9,
	];

	// a statement on the default connection
	$other   = $id($second);
	$lost    = $lose();
	$written = db_execute("INSERT INTO note (name) VALUES ('default')");

	$result['default'] = [
		'written'        => [$written, $notes($database_default), $notes($second_database)],
		'replaced'       => [$id() !== $lost, $where()],
		'second is open' => [$id($second) === $other, $where($second)],
	];

	// db_check_reconnect() itself, again and again
	for ($i = 0; $i < 5; $i++) {
		$lose();
		$lose($borrowed);

		$default   = false;
		$handle    = $borrowed;
		$checked[] = [db_check_reconnect($default), $default, db_check_reconnect($handle), $handle === $borrowed, $where(), $where($handle), $where($borrowed)];
	}

	$result['checked'] = [array_unique($checked, SORT_REGULAR), count($database_details), $messages];

	// a transaction is not continued
	foreach (['commit', 'rollback', 'begin'] as $end) {
		$done = [];

		if ($end !== 'begin') {
			$done[] = db_begin_transaction($second);
			$done[] = db_execute("INSERT INTO note (name) VALUES ('lost')", true, $second);
		}

		$lose($second);

		if ($end !== 'begin') {
			$done[] = db_execute("INSERT INTO note (name) VALUES ('alone')", false, $second);
			$done[] = db_execute("INSERT INTO note (name) VALUES ('alone')", false, $second);
			$done[] = $end === 'commit' ? db_commit_transaction($second) : db_rollback_transaction($second);
			$done[] = db_rollback_transaction($second);
		}

		$done[] = db_begin_transaction($second);
		$done[] = db_execute("INSERT INTO note (name) VALUES ('$end')", true, $second);
		$done[] = db_commit_transaction($second);

		$result['transaction'][$end] = $done;
	}

	$result['transaction']['notes'] = $notes($second_database);

	// no server for the second connection
	$messages = [];
	$hash     = cacti_object_hash(db_current_connection($second));

	$database_details[$hash]['database_port'] = 1;
	$lose($second);
	$failed  = [db_execute('DELETE FROM note', true, $second)];
	$started = microtime(true);

	for ($i = 0; $i < 20; $i++) {
		$failed[] = db_execute('DELETE FROM note', true, $second);
	}

	$result['no server'] = [
		'failed'          => array_values(array_unique($failed)),
		'waited once'     => microtime(true) - $started < 1,
		'default is open' => [$where(), $notes($database_default)],
		'messages'        => $messages,
	];

	$database_details[$hash]['database_port'] = $database_port;
	$handle                                   = $second;
	$result['server is back']                 = [db_check_reconnect($handle), $where($handle), $where($second)];

	// the same for the default connection, with a holder of the lost handle
	$holder = db_current_connection($connect($database_default));

	$database_details[cacti_object_hash($holder)]['database_port'] = 1;
	$lose();
	$failed  = [db_execute('DELETE FROM note'), db_execute('DELETE FROM note')];
	$default = false;

	$result['default is back'] = [$failed, db_check_reconnect($default), $where(), $where($holder), count($database_details)];

	// a connection that lib/database.php did not open
	$foreign = new PDO("mysql:host=$database_hostname;port=$database_port;dbname=$second_database", $database_username, $database_password);
	$lose($foreign);
	$result['foreign'] = [db_check_reconnect($foreign), db_execute('DELETE FROM note', true, $foreign), count($notes($database_default))];

	print json_encode($result) . PHP_EOL;
} finally {
	$admin->exec("DROP DATABASE IF EXISTS $database_default");
	$admin->exec("DROP DATABASE IF EXISTS $second_database");
}
