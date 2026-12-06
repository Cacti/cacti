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

require dirname(__DIR__, 3) . '/include/cli_check.php';
require_once CACTI_PATH_LIBRARY . '/api_queue.php';

if ($database_default !== 'cacti_queue_e2e') {
	throw new RuntimeException('Queue contracts require the disposable E2E database.');
}

/**
 * Run a queue CLI script and require its exit status and output.
 *
 * @param string   $script    script name under cli/
 * @param string[] $arguments command-line arguments
 * @param int      $status    expected exit status
 * @param string   $expected  text the output must contain
 *
 * @throws RuntimeException when the status or output differs
 *
 * @return string the script's output
 */
function queue_e2e_command(string $script, array $arguments, int $status, string $expected = '') : string {
	[$exit, $output, $errors] = queue_e2e_run([PHP_BINARY, CACTI_PATH_BASE . '/cli/' . $script, ...$arguments], 15);

	if ($exit !== $status || !str_contains($output, $expected)) {
		throw new RuntimeException($script . ' contract failed: ' . $output . $errors);
	}

	return $output;
}

/**
 * Run a command without a shell and collect its exit status and output.
 *
 * @param list<string> $command the program and its arguments
 * @param int          $timeout seconds before the command is killed
 *
 * @throws RuntimeException when the command cannot start or times out
 *
 * @return array{0: int, 1: string, 2: string} exit status, stdout and stderr
 */
function queue_e2e_run(array $command, int $timeout) : array {
	$process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

	if (!is_resource($process)) {
		throw new RuntimeException('Unable to start ' . $command[0]);
	}

	stream_set_blocking($pipes[1], false);
	stream_set_blocking($pipes[2], false);

	$output   = '';
	$errors   = '';
	$deadline = microtime(true) + $timeout;

	do {
		$output .= (string) stream_get_contents($pipes[1]);
		$errors .= (string) stream_get_contents($pipes[2]);
		$status = proc_get_status($process);

		if ($status['running'] && microtime(true) > $deadline) {
			proc_terminate($process, 9);

			throw new RuntimeException(implode(' ', $command) . ' timed out after ' . $timeout . ' seconds.');
		}

		if ($status['running']) {
			usleep(20000);
		}
	} while ($status['running']);

	$output .= (string) stream_get_contents($pipes[1]);
	$errors .= (string) stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	proc_close($process);

	return [(int) $status['exitcode'], $output, $errors];
}

queue_e2e_command('queue_admin.php', ['--help'], 0, 'usage:');
queue_e2e_command('queue_admin.php', ['--version'], 0, 'Version');
queue_e2e_command('queue_admin.php', ['--invalid'], 1, 'Invalid parameter');
queue_e2e_command('queue_admin.php', ['--requeue=invalid'], 1, 'lowercase hexadecimal message ID');
queue_e2e_command('queue_admin.php', ['--queue=invalid queue'], 1, 'ERROR:');
queue_e2e_command('queue_admin.php', ['--queue=queue-e2e', '--dead', '--limit=500'], 0, '[]');
queue_e2e_command('queue_admin.php', ['--queue=queue-e2e', '--purge'], 0, '"completed":0');
queue_e2e_command('queue_worker.php', ['--help'], 0, 'usage:');
queue_e2e_command('queue_worker.php', ['--version'], 0, 'Version');
queue_e2e_command('queue_worker.php', ['--invalid'], 1, 'Invalid parameter');
queue_e2e_command('queue_worker.php', ['--sleep=invalid', '--once'], 1, 'integer value');
queue_e2e_command('queue_worker.php', ['--queue=invalid queue', '--once'], 1, 'ERROR:');
queue_e2e_command('queue_worker.php', ['--help'], 0, '--reap-interval=seconds');
queue_e2e_command('queue_worker.php', ['--reap-interval=0', '--once'], 1, '--reap-interval must be between 1 and 3600');

$envelope  = api_queue_publish('queue-e2e.fail', [], ['queue' => 'queue-e2e', 'max_attempts' => 1]);
$messageId = api_queue_message_id_from_envelope($envelope);
queue_e2e_command('queue_worker.php', ['--queue=queue-e2e', '--lease=30', '--sleep=1', '--time-limit=1', '--once'], 1);
queue_e2e_command('queue_admin.php', ['--queue=queue-e2e', '--dead', '--limit=1'], 0, $messageId);
queue_e2e_command('queue_admin.php', ['--queue=queue-e2e', '--requeue=' . $messageId], 0, 'Requeued');

if (db_fetch_cell_prepared('SELECT status FROM queue_messages WHERE message_id = ?', [$messageId]) !== 'pending') {
	throw new RuntimeException('The dead-letter message was not requeued.');
}
queue_e2e_command('queue_worker.php', ['--queue=queue-e2e', '--once'], 1);
db_execute_prepared('UPDATE queue_messages SET completed_at = DATE_SUB(NOW(), INTERVAL 91 DAY) WHERE message_id = ?', [$messageId]);
queue_e2e_command('queue_admin.php', ['--queue=queue-e2e', '--purge'], 0, '"dead":1');
print "Queue CLI failure, dead-letter, requeue, and retention contracts passed.\n";
