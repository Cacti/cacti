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
 * The default connection and the others go to databases of their own on the
 * server CACTI_PROCESS_TEST_DSN. A connection is lost when another one kills it,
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

foreach (['array_rekey', 'cacti_count', 'cacti_sizeof', 'clean_up_lines'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}

define('POLLER_ID', 1);
// without a config.php, the globals below are the configuration
$include = sys_get_temp_dir() . '/cacti_lost_' . getmypid() . '/include';

mkdir($include, 0700, true);
define('CACTI_PATH_INCLUDE', $include);

function cacti_log(string $message, bool $output = false, string $facility = 'CMDPHP', mixed $level = '') : void {
	if (str_contains($message, 'connection')) {
		$GLOBALS['messages'][] = preg_replace('/ server \S+$/', ' server SERVER', $message);
	}
}

cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_object_hash', 'LostDatabaseConnection');

// a new connection is first seen here, so this can end it while db_connect_real() sets it up
function cacti_object_hash(mixed $object) : mixed {
	global $admin, $lose_after;

	if (isset($lose_after) && $object instanceof PDO && $object !== $lose_after) {
		$lose_after = null;
		$admin->exec('KILL ' . $object->query('SELECT CONNECTION_ID()')->fetchColumn());
		usleep(200000);
	}

	return LostDatabaseConnection\cacti_object_hash($object);
}

function cacti_debug_backtrace(mixed ...$arguments) : void {
}

// the pattern exists for this query only, so the batch that uses it has to roll back
function admin_notifications_recover_pattern(array $row, mixed $main_conn) : int {
	return (int) db_fetch_cell('SELECT 1', '', true, $main_conn);
}

cacti_fixture_source_function($root . '/lib/poller.php', 'admin_notifications_recover_batch', '');

// a script that never gets its connection back would run forever
pcntl_alarm(150);

// the coverage run has the server in CACTI_DQ_DB_* instead
preg_match('/host=([^;]+)(?:;port=(\d+))?/', getenv('CACTI_PROCESS_TEST_DSN') ?: 'host=' . getenv('CACTI_DQ_DB_HOST') . ';port=' . getenv('CACTI_DQ_DB_PORT'), $server);

$database_hostname = $server[1];
$database_port     = (int) ($server[2] ?? 3306);
$database_username = getenv('CACTI_TEST_MYSQL_USER') ?: 'root';
$database_password = getenv('CACTI_TEST_MYSQL_PASS') ?: 'root';
$database_type     = 'mysql';
$database_retries  = 0;
$database_persist  = false;
$database_default  = 'cacti_lost_' . bin2hex(random_bytes(6));
$messages          = [];
$result            = [];
$admin             = new PDO("mysql:host=$database_hostname;port=$database_port", $database_username, $database_password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$second_database   = $database_default . '_2';
$third_database    = $database_default . '_3';

foreach ([$database_default, $second_database, $third_database] as $name) {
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
	$written = db_execute("INSERT INTO note (name) VALUES ('default')", false);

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

			try {
				$done[] = $end === 'commit' ? db_commit_transaction($second) : db_rollback_transaction($second);
			} catch (PDOException $e) {
				$done[] = $e->errorInfo[1];
			}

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
	$lost     = db_current_connection($second);
	$hash     = cacti_object_hash($lost);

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

	$database_replaced[$lost] = array_replace($database_replaced[$lost], ['port' => $database_port]);
	$handle                   = $second;
	$result['server is back'] = [db_check_reconnect($handle), $where($handle), $where($second)];

	// the same for the default connection, with a holder of the lost handle
	$password = $database_password;

	foreach (['db_check_reconnect', 'db_connect_real'] as $again) {
		$holder            = db_current_connection($connect($database_default));
		$database_password = 'wrong';
		$lose();
		$failed            = [db_execute('DELETE FROM note'), db_execute('DELETE FROM note')];
		$default           = false;
		$failed[]          = $connect($database_default);
		$database_password = $password;

		$result['default is back'][$again] = [$failed, $again === 'db_connect_real' ? is_object($connect($database_default)) : db_check_reconnect($default), $where(), $where($holder), count($database_details)];
	}

	// a batch goes on with the replacement, and counts the rows of both statements
	$lose($second);
	$batch = [db_insert_batch('note', ['name'], [['batch'], ['batch']], 1, db_conn: $second), db_affected_rows($second), db_execute("DELETE FROM note WHERE name = 'batch'", true, $second)];

	// an error that is not a lost connection is left to the caller
	db_begin_transaction($second);

	try {
		$batch[] = db_begin_transaction($second);
	} catch (PDOException) {
		$batch[] = db_rollback_transaction($second);
	}

	$result['batch insert'] = $batch;

	// the new connection is lost too, before it is ready
	$lose($second);
	$lose_after = db_current_connection($second);
	$failed     = db_execute('DELETE FROM note', true, $second);
	$handle     = $second;

	$result['lost again'] = [$failed, db_check_reconnect($handle), $where($second)];

	// a remote data collector: the main server is the default connection, in the slot of the local one
	$config['poller_id'] = 2;
	$local_db_cnn_id     = db_current_connection(false);
	$remote_db_cnn_id    = db_current_connection($second);

	db_switch_remote_to_main();
	$lose($local_db_cnn_id);
	$lose();
	$default = false;

	$result['switched'] = [$where($local_db_cnn_id), $where(), db_check_reconnect($default), $where($remote_db_cnn_id)];

	// the main server was out of reach at the start
	$main             = $remote_db_cnn_id;
	$remote_db_cnn_id = false;

	db_switch_remote_to_main();
	$result['switched to nothing'] = $connect($database_default);
	$remote_db_cnn_id              = $main;

	db_switch_main_to_local();
	$result['switched back'] = [$where(), $where($remote_db_cnn_id), count($database_details)];

	// a connection that cannot be replaced is forgotten with its last holder
	$short = $connect($third_database);

	$database_details[cacti_object_hash($short)]['database_port'] = 1;
	$lose($short);
	db_execute('SELECT 1', false, $short);
	unset($short);

	$result['forgotten'] = count($database_details);

	// db_close() by the lost handle closes the replacement, and forgets it once no slot holds it
	$short = $connect($third_database);

	$lose($short);
	db_execute('SELECT 1', true, $short);
	$database_sessions["$database_hostname:$database_port:$third_database"] = null;
	db_close($short);

	$result['closed by the lost handle'] = [$short, count($database_details)];

	// a batch that fails on a replaced connection leaves no transaction open on it
	$admin->exec("CREATE TABLE $second_database.admin_notifications (id INT PRIMARY KEY) ENGINE=InnoDB");
	$admin->exec("CREATE TABLE $second_database.admin_notifications_receipts (poller_id INT, hash VARCHAR(40), generation INT) ENGINE=InnoDB");
	$lose($remote_db_cnn_id);
	$row = ['hash' => 'hash', 'recovery_generation' => 1];

	$result['batch'] = [
		admin_notifications_recover_batch($row, $remote_db_cnn_id, 2),
		admin_notifications_recover_batch($row, $remote_db_cnn_id, 2),
		db_current_connection($remote_db_cnn_id)->inTransaction(),
	];

	// a connection that lib/database.php did not open
	$foreign = new PDO("mysql:host=$database_hostname;port=$database_port;dbname=$second_database", $database_username, $database_password);
	$lose($foreign);
	$result['foreign'] = [db_check_reconnect($foreign), db_execute('DELETE FROM note', true, $foreign), count($notes($database_default))];

	// the daemon of a main poller follows a config.php that changed, a remote collector stays where it was
	file_put_contents($include . '/config.php', "<?php\n\$database_default = '$second_database';\n");

	$mine    = $database_default;
	$default = false;
	$lose();
	$changed = [db_check_reconnect($default), $where()];

	// include/global.php uses the main server for a set $rdatabase_hostname too
	$config['poller_id'] = 1;
	$rdatabase_hostname  = $database_hostname;
	$lose();
	array_push($changed, db_check_reconnect($default), $where());

	unset($rdatabase_hostname);
	$database_default    = $mine;
	$lose();
	array_push($changed, db_check_reconnect($default), $where());
	$result['config.php changed'] = $changed;
	$database_default             = $mine;

	// db_close() leaves its caller with null
	db_close();
	$none = null;

	$result['closed'] = [db_check_reconnect($none), $where()];

	print json_encode($result) . PHP_EOL;
} finally {
	$admin->exec("DROP DATABASE IF EXISTS $database_default");
	$admin->exec("DROP DATABASE IF EXISTS $second_database");
	$admin->exec("DROP DATABASE IF EXISTS $third_database");

	@unlink($include . '/config.php');
	rmdir($include);
	rmdir(dirname($include));
}
