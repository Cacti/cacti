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

use Cacti\Console\Output\Console;
use Cacti\Console\Spec\Names;
use Cacti\Console\Text;
use Cacti\Process\Process;

require_once dirname(__DIR__, 2) . '/Process/Process.php';

/**
 * A script under cli/ that bin/cacti runs under a command name.
 *
 * It is not a Command: the script reads its own arguments, so bin/cacti
 * parses nothing for it and hands over every word of the command line except
 * the command name, in the order given, together with stdin, stdout, stderr,
 * the terminal and the exit status. While it runs, SIGTERM, SIGINT and SIGHUP
 * to bin/cacti are passed on to it; one that comes before it has started
 * stops it from starting.
 */
final class CapturedScriptCommand {
	/** the script once launch() has returned; bin/cacti dispatches a command at most once per run */
	private ?Process $running = null;

	private ?LegacyScriptCommand $direct = null;

	/** a signal that came while no script was known to be running */
	private ?int $pending = null;

	/**
	 * @param string                  $name       the command name, such as 'device:add'
	 * @param string                  $script     the basename under cli/, such as 'add_device'; also accepted as a name
	 * @param string                  $root       the Cacti directory holding cli/
	 * @param (\Closure(): void)|null $afterStart called between launch() returning and the script being recorded as
	 *                                            running; it exists so a test can put a signal into that moment
	 */
	public function __construct(
		private readonly string $name,
		private readonly string $script,
		private readonly string $root,
		private readonly ?\Closure $afterStart = null,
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
		return Text::__('Runs the legacy cli/%s.php command.', $this->script);
	}

	/**
	 * Lines for "cacti help NAME" after the usage line.
	 *
	 * @return list<string>
	 */
	public function help(): array {
		return [$this->summary(),
			Text::__('This compatibility command forwards arguments, input, output, and the exit status to cli/%s.php.', $this->script),
			Text::__('It also runs as %s.', $this->script),
			Text::__('Its options are those of the script: run it with --help to see them.'),
		];
	}

	/**
	 * Run the script with $arguments and return its exit status.
	 *
	 * @param list<string> $arguments
	 */
	public function dispatch(array $arguments, Console $out): int {
		$streams = $out->descriptors();

		if ($streams !== null) {
			$this->direct = new LegacyScriptCommand($this->name, $this->script, $this->root);

			if ($this->pending !== null) {
				$this->direct->forward($this->pending);
				$this->pending = null;
			}

			return $this->direct->dispatch($arguments, ...$streams);
		}

		/* Inherit the caller's directory. The script path is absolute, and the
		 * legacy scripts resolve relative path arguments against the cwd with no
		 * normalization. Anchoring here would send a relative output into the
		 * web-served root instead of the directory the operator ran it from.
		 * The script reads the console's input, which for bin/cacti is STDIN. */
		$process = new Process(
			array_merge([PHP_BINARY, $this->root . '/cli/' . $this->script . '.php'], $arguments),
			null,
			null,
			$out->input()?->resource(),
			null
		);

		// stopped before the script started: do not start it
		$early         = $this->pending;
		$this->pending = null;

		if ($early !== null) {
			return 128 + $early;
		}

		/* Several scripts under cli/ prompt with fgets(STDIN). Behind a pipe
		 * the prompt sits in a buffer while the child blocks on the read, so
		 * hand the terminal over whenever there is one. Pest runs each mutant
		 * with pipes for stdin, stdout and stderr, so no mutant of the two
		 * terminal lines can be run; the line-coverage job runs their test
		 * under script(1). */
		if (Process::terminalAvailable() && $out->ownsTerminal()) {
			$process->handOverTerminal(); // @pest-mutate-ignore: RemoveMethodCall
			$process->launch(); // @pest-mutate-ignore: RemoveMethodCall
		} else {
			/* Stream directly to the console. Keeping a second copy would
			 * grow memory for the entire lifetime of a poller run. */
			$process->keepNoOutput(); // @pest-mutate-ignore: RemoveMethodCall
			$process->launch(static function (string $type, string $buffer) use ($out): void {
				$out->passthrough($buffer, $type === Process::FROM_STDERR);
			});
		}

		if ($this->afterStart !== null) {
			($this->afterStart)();
		}

		/* From here forward() signals the child itself. A signal that came
		 * while launch() ran was only recorded, because the child was not
		 * known yet: hand it on now. */
		$this->running = $process;
		$late          = $this->pending;
		$this->pending = null;

		if ($late !== null) {
			$process->sendSignal($late);
		}

		return $process->awaitExit();
	}

	/**
	 * Pass a signal on to the running script, or keep it for dispatch().
	 *
	 * Without this a SIGTERM to bin/cacti leaves the legacy script running,
	 * possibly mid-write to the database, with nothing left to reap it. This
	 * runs inside a signal handler, so it never throws and never asks the
	 * process for its state: until launch() has returned the signal is only
	 * recorded, and dispatch() either does not start the script or passes the
	 * signal on as soon as it has.
	 */
	public function forward(int $signal): void {
		if ($this->direct !== null) {
			$this->direct->forward($signal);

			return;
		}

		if ($this->running === null) {
			$this->pending = $signal;

			return;
		}

		// the child may have just ended: then its own exit status stands
		$this->running->sendSignal($signal);
	}
}
