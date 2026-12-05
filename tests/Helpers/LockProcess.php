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

declare(strict_types = 1);

namespace Cacti\Tests\Lock;

/**
 * A separate PHP process the lock tests start, read from, and kill.
 */
final class LockProcess {
	/** @var list<\WeakReference<self>> every process started, so tests can stop them without waiting for destructors */
	private static array $started = [];

	/** @var resource */
	private $process;

	/** @var array<int, resource> */
	private array $pipes;

	private string $output = '';

	private string $errors = '';

	public readonly float $startedAt;

	/**
	 * @param list<string>          $command
	 * @param array<string, string> $env
	 */
	public function __construct(array $command, array $env = [], ?string $cwd = null) {
		$process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env + getenv());

		if (!is_resource($process)) {
			throw new \RuntimeException('Cannot start ' . implode(' ', $command));
		}

		stream_set_blocking($pipes[1], false);
		stream_set_blocking($pipes[2], false);

		$this->process   = $process;
		$this->pipes     = $pipes;
		$this->startedAt = microtime(true);
		self::$started[] = \WeakReference::create($this);
	}

	/**
	 * Kills every process a test started that is still running.
	 */
	public static function stopAll() : void {
		foreach (self::$started as $reference) {
			$process = $reference->get();

			if ($process !== null && $process->running()) {
				$process->kill();
			}
		}

		self::$started = [];
	}

	/**
	 * Starts lock_holder.php with the given arguments.
	 *
	 * @param array<string, string> $env
	 */
	public static function holder(string $store, string $resource, string $mode, float $hold, ?float $ttl = null, array $env = []) : self {
		$command = [PHP_BINARY, dirname(__DIR__) . '/fixtures/Lock/lock_holder.php', $store, $resource, $mode, (string) $hold];

		if ($ttl !== null) {
			$command[] = (string) $ttl;
		}

		return new self($command, $env);
	}

	/**
	 * Waits until the output contains $text; returns false on timeout or exit.
	 */
	public function waitFor(string $text, float $timeout = 15.0) : bool {
		$deadline = microtime(true) + $timeout;

		while (microtime(true) < $deadline) {
			$this->read();

			if (str_contains($this->output, $text)) {
				return true;
			}

			if (!$this->running()) {
				$this->read();

				return str_contains($this->output, $text);
			}

			usleep(20000);
		}

		return false;
	}

	public function running() : bool {
		return proc_get_status($this->process)['running'];
	}

	public function pid() : int {
		return proc_get_status($this->process)['pid'];
	}

	public function kill() : void {
		proc_terminate($this->process, 9);

		$deadline = microtime(true) + 10;

		while ($this->running() && microtime(true) < $deadline) {
			usleep(10000);
		}
	}

	/**
	 * Waits for the process to exit and returns its exit code.
	 */
	public function wait(float $timeout = 30.0) : int {
		$deadline = microtime(true) + $timeout;

		do {
			$this->read();
			$status = proc_get_status($this->process);

			if (!$status['running']) {
				$this->read();

				return $status['exitcode'];
			}

			usleep(20000);
		} while (microtime(true) < $deadline);

		$this->kill();

		throw new \RuntimeException('Process did not exit in time; output: ' . $this->output);
	}

	public function output() : string {
		$this->read();

		return $this->output;
	}

	public function __destruct() {
		if ($this->running()) {
			$this->kill();
		}

		foreach ($this->pipes as $pipe) {
			fclose($pipe);
		}

		proc_close($this->process);
	}

	/**
	 * What the process wrote to its standard error so far.
	 */
	public function errorOutput() : string {
		$this->read();

		return $this->errors;
	}

	private function read() : void {
		foreach ($this->pipes as $number => $pipe) {
			$chunk = stream_get_contents($pipe);

			if ($chunk !== false) {
				$this->output .= $chunk;

				if ($number === 2) {
					$this->errors .= $chunk;
				}
			}
		}
	}

}

/**
 * Connection settings for the disposable lock test database, or null when
 * the tests run without one.
 *
 * @return array{dsn: string, user: string, password: string}|null
 */
function lock_test_database() : ?array {
	$dsn  = getenv('CACTI_LOCK_DB_DSN');
	$file = getenv('CACTI_LOCK_DB_PASSWORD_FILE');

	if ($dsn === false || $dsn === '' || $file === false || !is_readable($file)) {
		return null;
	}

	return ['dsn' => $dsn, 'user' => (string) getenv('CACTI_LOCK_DB_USER'), 'password' => trim((string) file_get_contents($file))];
}

function lock_test_pdo() : \PDO {
	$db = lock_test_database() ?? throw new \RuntimeException('No lock test database');

	return new \PDO($db['dsn'], $db['user'], $db['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}
