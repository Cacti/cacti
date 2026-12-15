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

namespace Cacti\Console\Command;

use Cacti\Console\Spec\Names;
use Cacti\Process\ScriptProcess;

require_once dirname(__DIR__, 2) . '/scripts/ScriptProcess.php';

/**
 * A script under cli/ that bin/cacti runs under a command name.
 *
 * The script reads its own arguments, so bin/cacti parses nothing for it and
 * hands over every word of the command line except the command name, in the
 * order given, together with stdin, stdout, stderr, the terminal and the exit
 * status. While it runs, SIGTERM, SIGINT and SIGHUP
 * to bin/cacti are passed on to it; one that comes before it has started
 * stops it from starting.
 */
final class LegacyScriptCommand {
	/** the script once it has started; bin/cacti dispatches a command at most once per run */
	private ?ScriptProcess $running = null;

	/** a signal that came while no script was known to be running */
	private ?int $pending = null;

	/**
	 * @param string $name   the command name, such as 'device:add'
	 * @param string $script the basename under cli/, such as 'add_device'; also accepted as a name
	 * @param string $root   the Cacti directory holding cli/
	 */
	public function __construct(
		private readonly string $name,
		private readonly string $script,
		private readonly string $root,
	) {
		Names::command($name);
	}

	public function name(): string {
		return $this->name;
	}

	/**
	 * @return list<string>
	 */
	public function aliases(): array {
		return [$this->script];
	}

	public function summary(): string {
		return sprintf('Runs the legacy cli/%s.php command.', $this->script);
	}

	/**
	 * Lines for "cacti help NAME" after the summary.
	 *
	 * @return list<string>
	 */
	public function help(): array {
		return [
			sprintf('This compatibility command forwards arguments, input, output, and the exit status to cli/%s.php.', $this->script),
			sprintf('It also runs as %s.', $this->script),
			'Its options are those of the script: run it with --help to see them.',
		];
	}

	/**
	 * Run the script with $arguments and return its exit status.
	 *
	 * The script gets the three streams themselves. It prompts, colours, stops
	 * at a closed pipe and takes Ctrl-C as it does when it is run directly.
	 *
	 * @param list<string> $arguments
	 * @param resource     $stdin     open streams with a file descriptor
	 * @param resource     $stdout
	 * @param resource     $stderr
	 */
	public function dispatch(array $arguments, mixed $stdin, mixed $stdout, mixed $stderr): int {
		// stopped before the script started: do not start it
		$early = $this->takePending();

		if ($early !== null) {
			return 128 + $early;
		}

		/* The script keeps the caller's directory. Its path is absolute, and the
		 * legacy scripts resolve relative path arguments against the cwd with no
		 * normalization. Anchoring here would send a relative output into the
		 * web-served root instead of the directory the operator ran it from. */
		$process = new ScriptProcess(
			array_merge([PHP_BINARY, $this->root . '/cli/' . $this->script . '.php'], $arguments),
			$stdin,
			$stdout,
			$stderr
		);

		/* From here forward() signals the child itself. A signal that came
		 * while the script started was only recorded, because the child was not
		 * known yet: hand it on now. */
		$this->running = $process;
		$late          = $this->takePending();

		if ($late !== null) {
			$process->sendSignal($late);
		}

		return $process->awaitExit();
	}

	/**
	 * The signal kept by forward(), which can run between any two statements.
	 *
	 * @phpstan-impure
	 */
	private function takePending(): ?int {
		$signal        = $this->pending;
		$this->pending = null;

		return $signal;
	}

	/**
	 * Pass a signal on to the running script, or keep it for dispatch().
	 *
	 * Without this a SIGTERM to bin/cacti leaves the legacy script running,
	 * possibly mid-write to the database, with nothing left to reap it. This
	 * runs inside a signal handler, so it never throws and never asks the
	 * process for its state: until the script has started the signal is only
	 * recorded, and dispatch() either does not start the script or passes the
	 * signal on as soon as it has.
	 */
	public function forward(int $signal): void {
		if ($this->running === null) {
			$this->pending = $signal;

			return;
		}

		// the child may have just ended: then its own exit status stands
		$this->running->sendSignal($signal);
	}
}
