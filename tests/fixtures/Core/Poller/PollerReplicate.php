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
 * Run cli/poller_replicate.php against two databases of their own, one for the
 * main server and one for the data collectors 2 and 3. The output is JSON: for
 * each case the exit status, the columns of each collector, the collectors that
 * the next poller run would sync, and the log.
 *
 * Each case runs in a process of its own, as the script ends with exit. The
 * replicate_out hook runs near the end of the copy, so it stands for something
 * that happens while a sync is running.
 */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 4);

require_once $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/SourceSlice.php';

// the coverage run has the server in CACTI_DQ_DB_* instead
preg_match('/host=([^;]+)(?:;port=(\d+))?/', getenv('CACTI_PROCESS_TEST_DSN') ?: 'host=' . getenv('CACTI_DQ_DB_HOST') . ';port=' . getenv('CACTI_DQ_DB_PORT'), $server);

$database_hostname = $server[1];
$database_port     = (int) ($server[2] ?? 3306);
$user              = getenv('CACTI_TEST_MYSQL_USER') ?: 'root';
$password          = getenv('CACTI_TEST_MYSQL_PASS') ?: 'root';
$connect           = static fn (string $database = '') : PDO => new PDO("mysql:host=$database_hostname;port=$database_port;charset=utf8mb4;dbname=$database", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

if (!getenv('SYNC_TEST_DATABASE')) {
	// poller.dbdefault holds 20 characters
	$name   = 'sync_' . bin2hex(random_bytes(4));
	$admin  = $connect();
	$result = [];

	$run = static function (string $case, array $arguments) use ($name) : array {
		$process = proc_open([PHP_BINARY, __FILE__, ...$arguments], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, ['SYNC_TEST_DATABASE' => $name, 'SYNC_TEST_CASE' => $case] + getenv());
		$output  = trim((string) stream_get_contents($pipes[1]));
		$status  = proc_close($process);

		return [$status, $output === '' ? [] : explode(PHP_EOL, $output)];
	};

	try {
		foreach (['main', 'copy'] as $database) {
			$admin->exec("CREATE DATABASE {$name}_$database");
			$connection = $connect("{$name}_$database");
			$connection->exec("SET SESSION sql_mode = ''");
			$statement = $connection->query((string) file_get_contents($root . '/cacti.sql'));

			while ($statement->nextRowset()) {
			}

			$statement->closeCursor();
		}

		$main = $connect("{$name}_main");
		$main->exec("SET SESSION sql_mode = ''");

		// a collector with the address 127.0.0.1 is not synced, so the same server gets another spelling
		$host = $database_hostname === '127.0.0.1' || $database_hostname === 'localhost' ? '127.1' : $database_hostname;
		$row  = $main->prepare("INSERT INTO poller (id, name, hostname, dbhost, dbdefault, dbuser, dbpass, dbport, dbretries, sync_interval) VALUES (?, ?, 'collector', ?, ?, ?, ?, ?, 0, 7200)");

		foreach ([2, 3] as $id) {
			$row->execute([$id, "collector $id", $host, "{$name}_copy", $user, $password, $database_port]);
		}

		foreach ([
			'busy collector'     => ['on', $database_port, []],
			'busy all'           => ['on', $database_port, ['--poller=2']],
			'long local sync'    => ['on', $database_port, []],
			'dead local sync'    => ['on', $database_port, []],
			'other collector'    => ['on', $database_port, ['--poller=3']],
			'synced'             => ['on', $database_port, []],
			'not requested'      => ['', $database_port, ['--poller=2']],
			'unreachable'        => ['on', 1, []],
			'requested meantime' => ['on', $database_port, ['--poller=2']],
			'killed'             => ['on', $database_port, ['--poller=2']],
			'after the kill'     => [null, $database_port, ['--poller=2']],
			'failed batch'       => ['on', $database_port, ['--poller=2']],
			'failed tail'        => [null, $database_port, ['--poller=2']],
			'failed delete'      => [null, $database_port, ['--poller=2']],
			'retry'              => [null, $database_port, ['--poller=2']],
			'class data'         => ['on', $database_port, ['--poller=2', '--class=data']],
		] as $case => [$requested, $port, $arguments]) {
			$main->exec('UPDATE poller SET last_sync = NOW() - INTERVAL 1 HOUR WHERE id > 1');

			if ($requested !== null) {
				$main->prepare('UPDATE poller SET requires_sync = ? WHERE id > 1')->execute([$requested]);
			}

			$main->prepare('UPDATE poller SET dbport = ? WHERE id = 2')->execute([$port]);

			$busy = in_array($case, ['busy collector', 'busy all', 'other collector', 'long local sync', 'dead local sync'], true);

			if ($busy) {
				// Seed an existing registration for the same or another scope.
				$owner = $case === 'busy all' ? 'POLLER:0' : 'POLLER:2';
				$main->prepare("INSERT INTO processes (tasktype, taskname, hostname, pid) VALUES ('psync', ?, 'other.example', 1234)")->execute([$owner]);

				if ($case === 'long local sync' || $case === 'dead local sync') {
					$pid = $case === 'long local sync' ? getmypid() : 0;
					$main->prepare("UPDATE processes SET pid = ?, hostname = '', started = NOW() - INTERVAL 1 HOUR WHERE tasktype = 'psync'")->execute([$pid]);
				}
				$main->exec("UPDATE poller SET requires_sync = 'go' WHERE id = 2");
			} elseif ($case === 'failed batch') {
				$rows = array_map(static fn (int $id) : string => "($id, 2, 'in')", range(1, 1002));
				$main->exec('INSERT INTO poller_item (local_data_id, poller_id, rrd_name) VALUES ' . implode(', ', $rows));
				$connection->exec("INSERT INTO poller_item (local_data_id, poller_id, rrd_name) VALUES (1234, 2, 'old')");
				$connection->exec("CREATE TRIGGER reject_item BEFORE INSERT ON poller_item FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'write refused'");
			} elseif ($case === 'failed tail') {
				$connection->exec('DROP TRIGGER reject_item');
				$connection->exec("CREATE TRIGGER reject_item BEFORE INSERT ON poller_item FOR EACH ROW BEGIN
					SET @seen = COALESCE(@seen, 0) + 1;
					IF @seen = 1002 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'write refused'; END IF;
				END");
			} elseif ($case === 'failed delete') {
				$connection->exec('DROP TRIGGER reject_item');
				$connection->exec("CREATE TRIGGER reject_item BEFORE DELETE ON poller_item FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'write refused'");
			} elseif ($case === 'retry') {
				$connection->exec('DROP TRIGGER reject_item');
			}

			[$status, $output] = $run($case, $arguments);

			$result[$case] = [
				'status'   => $status,
				'columns'  => $main->query("SELECT CONCAT(id, ' ', IF(last_sync > NOW() - INTERVAL 10 MINUTE, 'now', 'before'), ' ', requires_sync) FROM poller WHERE id > 1 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN),
				'next run' => $run('next run', [])[1],
				'log'      => $output,
			];

			if ($busy) {
				$result[$case]['owners'] = $main->query("SELECT taskname FROM processes WHERE tasktype = 'psync'")->fetchAll(PDO::FETCH_COLUMN);
				$main->exec("DELETE FROM processes WHERE tasktype = 'psync'");
			} elseif (in_array($case, ['failed batch', 'failed tail', 'failed delete', 'retry'], true)) {
				$result[$case]['items'] = $connection->query("SELECT CONCAT(rrd_name, ':', COUNT(*)) FROM poller_item GROUP BY rrd_name ORDER BY rrd_name")->fetchAll(PDO::FETCH_COLUMN);
			}
		}

		print json_encode($result) . PHP_EOL;
	} finally {
		$admin->exec("DROP DATABASE IF EXISTS {$name}_main");
		$admin->exec("DROP DATABASE IF EXISTS {$name}_copy");
	}

	exit(0);
}

$name             = getenv('SYNC_TEST_DATABASE');
$case             = getenv('SYNC_TEST_CASE');
$database_default = $name . '_main';

require_once $root . '/include/vendor/autoload.php';
require_once $root . '/include/global_constants.php';

define('POLLER_ID', 1);
define('CACTI_WEB', false);
define('CACTI_PATH_LIBRARY', $root . '/lib');
define('CACTI_PATH_CLI', $root . '/cli');

require_once $root . '/lib/database.php';
require_once $root . '/lib/poller.php';

foreach (['array_rekey', 'cacti_count', 'cacti_sizeof', 'cacti_object_hash', 'clean_up_lines', 'cacti_version_compare', 'version_to_bits', 'format_cacti_version', 'char_to_dec'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}

// cacti.sql leaves the collector at new_install, which stands for this version
define('CACTI_VERSION', implode('.', array_slice(explode('.', trim((string) file_get_contents($root . '/include/cacti_version'))), 0, 3)));

// the log shows the background command, and a path without a file is not started
function read_config_option(string $option) : string {
	return $option === 'path_php_binary' ? '/nonexistent/php' : '';
}

function raise_message(string $message) : void {
}

function cacti_debug_backtrace(mixed ...$arguments) : void {
}

function cacti_log(string $message, bool $output = false, string $facility = 'CMDPHP', mixed $level = '') : void {
	if (str_starts_with($message, 'ERROR: A DB Exec Failed!') && str_starts_with($GLOBALS['case'], 'failed ')) {
		if (str_contains($message, 'write refused')) {
			print 'write refused' . PHP_EOL;
		}

		return;
	}

	if (preg_match('/^DEBUG: About to Spawn.* --poller=(\d+)\]$/', $message, $match)) {
		print $match[1] . PHP_EOL;
	} elseif (preg_match('/^(ERROR|WARNING: Poller|STATS)/', $message)) {
		print $message . PHP_EOL;
	}
}

function api_plugin_hook_function(string $hook, mixed $arguments = null) : mixed {
	if ($GLOBALS['case'] === 'requested meantime') {
		db_execute("UPDATE poller SET requires_sync = 'on' WHERE id = 2");
	} elseif ($GLOBALS['case'] === 'killed') {
		unlink($GLOBALS['temporary']);
		posix_kill(getmypid(), SIGKILL);
	}

	return $arguments;
}

function cacti_escapeshellcmd(string $command) : string {
	return $command;
}

function cacti_escapeshellarg(string $argument) : string {
	return $argument;
}

$database_sessions["$database_hostname:$database_port:$database_default"] = $connect($database_default);
$database_sessions["$database_hostname:$database_port:$database_default"]->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);

if ($case === 'next run') {
	cacti_fixture_source_function($root . '/poller.php', 'poller_replicate_check', '');
	poller_replicate_check();

	exit(0);
}

// the files that the script loads are loaded above
$script    = $root . '/cli/poller_replicate.php';
$temporary = tempnam(sys_get_temp_dir(), 'cacti-sync-');

$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath($script);

file_put_contents($temporary, preg_replace('/^(#!.*|require.*)$/m', '', (string) file_get_contents($script)));

register_shutdown_function(unlink(...), $temporary);

require $temporary;
