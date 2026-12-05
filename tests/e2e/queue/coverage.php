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
 * Drives the queue command-line scripts for tests/tools/run_queue_coverage.sh.
 *
 *   php coverage.php prepare  creates cacti_queue_test (empty) and cacti_queue_e2e
 *                             (cacti.sql plus the queue_e2e test plugin)
 *   php coverage.php cli      runs every queue CLI path as a child process and
 *                             checks its exit status and output
 *
 * The children inherit PHP_INI_SCAN_DIR and CACTI_PR_RAW_COVERAGE from the
 * runner, so each one writes its own request coverage report. Connection
 * settings come from CACTI_QUEUE_COVERAGE_HOST, _PORT, _USER and _PASSWORD.
 */

if (PHP_SAPI !== 'cli') {
	exit(1);
}

$root = dirname(__DIR__, 3);
$mode = $argv[1] ?? '';

/**
 * Stop with a failure message.
 *
 * @param string $message What went wrong
 *
 * @return never
 */
function queue_coverage_fail(string $message) : never {
	fwrite(STDERR, 'Queue coverage: ' . $message . PHP_EOL);

	exit(1);
}

/**
 * Connect to the coverage database server.
 *
 * @param string $database The database to select, or '' for none
 *
 * @return PDO The connection
 */
function queue_coverage_db(string $database = '') : PDO {
	$dsn = sprintf('mysql:host=%s;port=%s', getenv('CACTI_QUEUE_COVERAGE_HOST') ?: '127.0.0.1', getenv('CACTI_QUEUE_COVERAGE_PORT') ?: '3306');

	if ($database !== '') {
		$dsn .= ';dbname=' . $database;
	}

	return new PDO($dsn, (string) (getenv('CACTI_QUEUE_COVERAGE_USER') ?: 'root'), (string) getenv('CACTI_QUEUE_COVERAGE_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

/**
 * Run a command without a shell.
 *
 * @param list<string> $command The program and its arguments
 * @param int          $timeout Seconds before the command is killed
 * @param int|null     $signal  A signal to send once the worker has registered
 *
 * @return array{0: int, 1: string} The exit status and the combined output
 */
function queue_coverage_run(array $command, int $timeout = 60, ?int $signal = null) : array {
	$process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));

	if (!is_resource($process)) {
		queue_coverage_fail('cannot start ' . implode(' ', $command));
	}

	stream_set_blocking($pipes[1], false);
	stream_set_blocking($pipes[2], false);

	$output   = '';
	$deadline = microtime(true) + $timeout;
	$signaled = false;

	while (true) {
		$output .= stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
		$status  = proc_get_status($process);

		if (!$status['running']) {
			break;
		}

		if ($signal !== null && !$signaled && queue_coverage_registered()) {
			proc_terminate($process, $signal);
			$signaled = true;
		}

		if (microtime(true) > $deadline) {
			proc_terminate($process, 9);
			queue_coverage_fail('timed out: ' . implode(' ', $command) . ' ' . $output);
		}

		usleep(50000);
	}

	$output .= stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	proc_close($process);

	return [(int) $status['exitcode'], $output];
}

/**
 * @return bool True once a queue worker has registered its process
 */
function queue_coverage_registered() : bool {
	return (int) queue_coverage_db('cacti_queue_e2e')->query("SELECT COUNT(*) FROM processes WHERE tasktype = 'queue'")->fetchColumn() > 0;
}

/**
 * Run a queue CLI script and require its exit status and output.
 *
 * @param string       $script    The script under cli/
 * @param list<string> $arguments Its arguments
 * @param int          $status    The expected exit status
 * @param string       $expected  Text the output must contain
 * @param int|null     $signal    A signal to send once the worker has registered
 *
 * @return void
 */
function queue_coverage_cli(string $script, array $arguments, int $status, string $expected = '', ?int $signal = null) : void {
	[$exit, $output] = queue_coverage_run([PHP_BINARY, 'cli/' . $script, ...$arguments], 60, $signal);

	if ($exit !== $status || !str_contains($output, $expected)) {
		queue_coverage_fail(sprintf('%s %s exited %d, expected %d with "%s": %s', $script, implode(' ', $arguments), $exit, $status, $expected, $output));
	}
}

/**
 * Run one of the queue E2E helper scripts and require success.
 *
 * @param string       $script    The script under tests/e2e/queue/
 * @param list<string> $arguments Its arguments
 *
 * @return string The script's output
 */
function queue_coverage_helper(string $script, array $arguments = []) : string {
	[$exit, $output] = queue_coverage_run([PHP_BINARY, 'tests/e2e/queue/' . $script, ...$arguments]);

	if ($exit !== 0) {
		queue_coverage_fail("$script failed: $output");
	}

	return $output;
}

/**
 * @return string The cacti.sql statements for a database named cacti_queue_e2e
 */
function queue_coverage_schema() : string {
	$schema = (string) file_get_contents(dirname(__DIR__, 3) . '/cacti.sql');
	$schema = (string) preg_replace('/^DELIMITER \/\/$/m', '', $schema);

	return (string) preg_replace('/^ALTER DATABASE default /m', 'ALTER DATABASE `cacti_queue_e2e` ', $schema);
}

if ($mode === 'prepare') {
	$server = queue_coverage_db();
	$server->exec('DROP DATABASE IF EXISTS cacti_queue_test');
	$server->exec('CREATE DATABASE cacti_queue_test');
	$server->exec('DROP DATABASE IF EXISTS cacti_queue_e2e');
	$server->exec('CREATE DATABASE cacti_queue_e2e');

	$e2e = queue_coverage_db('cacti_queue_e2e');
	$e2e->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
	$e2e->exec(queue_coverage_schema());

	if ((int) $e2e->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'cacti_queue_e2e' AND TABLE_NAME IN ('queue_messages', 'processes', 'process_locks', 'plugin_hooks', 'settings')")->fetchColumn() !== 5) {
		queue_coverage_fail('cacti.sql did not create the queue tables.');
	}

	print "Queue coverage databases are ready.\n";

	exit(0);
}

if ($mode !== 'cli') {
	queue_coverage_fail('usage: coverage.php prepare|cli');
}

$db = queue_coverage_db('cacti_queue_e2e');

// The E2E flow: handler plugin, two producers, one worker, admin health.
queue_coverage_helper('setup.php');
$db->exec("INSERT INTO plugin_hooks (name, hook, file, `function`, status) VALUES ('queue_e2e', 'queue_transports', 'queue.php', 'queue_e2e_transports', 1)");
queue_coverage_helper('producer.php', ['alpha']);
queue_coverage_helper('producer.php', ['beta']);
queue_coverage_cli('queue_worker.php', ['--queue=queue-e2e', '--once'], 0);
queue_coverage_cli('queue_worker.php', ['--queue=queue-e2e', '--once'], 0);
queue_coverage_helper('assert.php');

// Administration: every action and every argument error.
queue_coverage_cli('queue_admin.php', ['--queue=queue-e2e', '--health'], 0, '"completed":2');
queue_coverage_cli('queue_admin.php', ['--queue=queue-e2e'], 0, '"completed":2');
queue_coverage_cli('queue_admin.php', ['--queue=queue-e2e', '--dead', '--limit=5'], 0, '[]');
queue_coverage_cli('queue_admin.php', ['--queue=queue-e2e', '--purge'], 0, '"completed":0');
queue_coverage_cli('queue_admin.php', ['--queue=queue-e2e', '--requeue=550e8400e29b41d4a716446655440000'], 1, 'ERROR: Dead-letter message was not found');
queue_coverage_cli('queue_admin.php', ['--limit=0'], 1, '--limit must be an integer between 1 and 500.');
queue_coverage_cli('queue_admin.php', ['--requeue=invalid'], 1, 'lowercase hexadecimal message ID');
queue_coverage_cli('queue_admin.php', ['--invalid'], 1, 'Invalid parameter --invalid');
queue_coverage_cli('queue_admin.php', ['--queue=Invalid Queue'], 1, "ERROR: Invalid queue queue 'Invalid Queue'.");

foreach (['--version', '-V', '-v'] as $flag) {
	queue_coverage_cli('queue_admin.php', [$flag], 0, 'Cacti Queue Administrator, Version');
}

foreach (['--help', '-H', '-h'] as $flag) {
	queue_coverage_cli('queue_admin.php', [$flag], 0, 'usage: queue_admin.php');
}

$db->exec("INSERT INTO settings (name, value) VALUES ('queue_transport_routes', '{\"plain\":\"queue-e2e-plain\"}')");
queue_coverage_cli('queue_admin.php', ['--queue=plain'], 1, 'uses a transport without Cacti queue administration support');
$db->exec("DELETE FROM settings WHERE name = 'queue_transport_routes'");

// A dead letter that is requeued.
$failing = trim(queue_coverage_helper('producer.php', ['gamma']));
$db->exec("UPDATE queue_messages SET topic = 'queue-e2e.fail', payload = '{\"topic\":\"queue-e2e.fail\",\"payload\":[]}', max_attempts = 1 WHERE message_id = " . $db->quote($failing));
queue_coverage_cli('queue_worker.php', ['--queue=queue-e2e', '--once'], 1);
queue_coverage_cli('queue_admin.php', ['--queue=queue-e2e', '--requeue=' . $failing], 0, "Requeued $failing.");

// Worker arguments and their errors.
queue_coverage_cli('queue_worker.php', ['--queue=queue-e2e', '--sleep=1', '--time-limit=1', '--lease=30', '--reap-interval=5'], 1);

foreach (['--sleep' => '1 and 60', '--time-limit' => '0 and 86400', '--lease' => '30 and 86400', '--reap-interval' => '1 and 3600'] as $option => $range) {
	queue_coverage_cli('queue_worker.php', [$option . '=invalid', '--once'], 1, "ERROR: $option requires an integer value.");
	queue_coverage_cli('queue_worker.php', [$option . '=-1', '--once'], 1, "ERROR: $option must be between $range.");
}

queue_coverage_cli('queue_worker.php', ['--invalid'], 1, 'ERROR: Invalid parameter --invalid');
queue_coverage_cli('queue_worker.php', ['--queue=Invalid Queue', '--once'], 1, "ERROR: Invalid queue queue 'Invalid Queue'.");

foreach (['--version', '-V', '-v'] as $flag) {
	queue_coverage_cli('queue_worker.php', [$flag], 0, 'Cacti Queue Worker, Version');
}

foreach (['--help', '-H', '-h'] as $flag) {
	queue_coverage_cli('queue_worker.php', [$flag], 0, 'usage: queue_worker.php');
}

// The bin/cacti console maps its queue commands to the two scripts.
foreach (['queue:admin' => 'Cacti Queue Administrator, Version', 'queue:worker' => 'Cacti Queue Worker, Version'] as $command => $banner) {
	[$exit, $output] = queue_coverage_run([PHP_BINARY, 'bin/cacti', $command, '--version']);

	if ($exit !== 0 || !str_contains($output, $banner)) {
		queue_coverage_fail("bin/cacti $command --version exited $exit: $output");
	}
}

// A worker stopped by SIGTERM or SIGINT while it waits for work.
$db->exec('DELETE FROM queue_messages');

foreach ([15, 2] as $signal) {
	queue_coverage_cli('queue_worker.php', ['--queue=queue-e2e', '--sleep=1'], 0, '', $signal);
}

// A worker that cannot register, and one whose transport fails while it runs.
// The registry lock store recreates a missing table, so give it one it cannot use.
$db->exec('RENAME TABLE process_locks TO process_locks_hidden');
$db->exec('CREATE TABLE process_locks (unusable int)');
queue_coverage_cli('queue_worker.php', ['--queue=queue-e2e', '--once'], 1, 'ERROR: Unable to register the queue worker process.');
$db->exec('DROP TABLE process_locks');
$db->exec('RENAME TABLE process_locks_hidden TO process_locks');

$db->exec('RENAME TABLE queue_messages TO queue_messages_hidden');
queue_coverage_cli('queue_worker.php', ['--queue=queue-e2e', '--once'], 1);
$db->exec('RENAME TABLE queue_messages_hidden TO queue_messages');

if ((int) $db->query("SELECT COUNT(*) FROM processes WHERE tasktype = 'queue'")->fetchColumn() !== 0) {
	queue_coverage_fail('a queue worker left its process registered.');
}

// Poller maintenance reaps and purges the queue tables.
$db->exec("INSERT INTO queue_messages (message_id, queue_name, topic, message_type, payload, metadata, status, reserved_until, reservation_token, attempts)
	VALUES ('550e8400e29b41d4a716446655440099', 'queue-e2e', 'queue-e2e.record', 'CactiQueueMessage', '{}', '{}', 'reserved', DATE_SUB(NOW(), INTERVAL 1 HOUR), REPEAT('a', 48), 1)");
[$exit, $output] = queue_coverage_run([PHP_BINARY, 'poller_maintenance.php', '--force'], 300);

if ($exit !== 0 || $db->query("SELECT status FROM queue_messages WHERE message_id = '550e8400e29b41d4a716446655440099'")->fetchColumn() !== 'pending') {
	queue_coverage_fail("poller_maintenance.php did not reap the queue: $exit $output");
}

print "Queue CLI coverage paths passed.\n";
