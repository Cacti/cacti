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

namespace Cacti\Console;

use RuntimeException;

/**
 * One child process, started without a shell on streams the caller has open.
 *
 * The child inherits the environment, the working directory and the three
 * streams themselves; nothing it reads or writes passes through this process.
 * It stays in the caller's process group, because a terminal sends Ctrl-C to
 * that group and lets only that group read from it.
 */
final class ScriptProcess {
	/** seconds an abandoned child has to end after SIGTERM, and again after SIGKILL */
	private const GRACE = 1.0;

	private mixed $child;
	private ?int $exit = null;

	/**
	 * Start the child.
	 *
	 * @param non-empty-list<string> $command
	 * @param resource               $stdin   an open stream backed by a file descriptor, like the other two
	 * @param resource               $stdout
	 * @param resource               $stderr
	 */
	public function __construct(array $command, mixed $stdin, mixed $stdout, mixed $stderr) {
		// disable_functions in php.ini can take away any of them
		$missing     = array_filter(['proc_open', 'proc_get_status', 'proc_terminate', 'proc_close'], static fn (string $name): bool => !function_exists($name));
		$pipes       = [];
		$this->child = $missing === [] ? @proc_open($command, [$stdin, $stdout, $stderr], $pipes) : null;

		if (!is_resource($this->child)) {
			throw new RuntimeException($missing === []
				? sprintf('Unable to start %s.', $command[0])
				: sprintf('Unable to start %s: PHP has no %s(). Check disable_functions in php.ini.', $command[0], implode('(), ', $missing)));
		}
	}

	/**
	 * End a child nobody waits for any more: ask first, so it can clean up.
	 *
	 * A child that now belongs to another user cannot be signalled. It is left
	 * running after the second wait.
	 */
	public function __destruct() {
		// SIGTERM and SIGKILL; without ext-pcntl PHP has no names for them
		foreach ([15, 9] as $signal) {
			$this->sendSignal($signal);
			$until = microtime(true) + self::GRACE;

			while (!$this->ended() && microtime(true) < $until) {
				usleep(10000);
			}
		}
	}

	/** Wait for the child to end and return its exit status, or 128 plus the signal that ended it. */
	public function awaitExit(): int {
		while (!$this->ended()) {
			usleep(10000);
		}

		return (int) $this->exit;
	}

	/** Safe in a signal handler: a child that has already ended is left alone. */
	public function sendSignal(int $signal): void {
		if (is_resource($this->child)) {
			proc_terminate($this->child, $signal);
		}
	}

	private function ended(): bool {
		if (!is_resource($this->child)) {
			return true;
		}

		$status = proc_get_status($this->child);

		if ($status['running']) {
			return false;
		}

		$this->exit = $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];
		proc_close($this->child);

		return true;
	}
}
