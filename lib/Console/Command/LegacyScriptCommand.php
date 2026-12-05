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
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\LogicException as ProcessLogicException;
use Symfony\Component\Process\Process;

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
final class LegacyScriptCommand {
	/** the script once start() has returned; bin/cacti dispatches a command at most once per run */
	private ?Process $running = null;

	/** a signal that came while no script was known to be running */
	private ?int $pending = null;

	/**
	 * @param string                  $name       the command name, such as 'device:add'
	 * @param string                  $script     the basename under cli/, such as 'add_device'; also accepted as a name
	 * @param string                  $root       the Cacti directory holding cli/
	 * @param (\Closure(): void)|null $afterStart called between start() returning and the script being recorded as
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

		try {
			/* Several scripts under cli/ prompt with fgets(STDIN). Behind a pipe
			 * the prompt sits in a buffer while the child blocks on the read, so
			 * hand the terminal over whenever there is one. Pest runs each mutant
			 * with pipes for stdin, stdout and stderr, so no mutant of the two
			 * terminal lines can be run; the line-coverage job runs their test
			 * under script(1). */
			if (Process::isTtySupported() && $out->ownsTerminal()) {
				$process->setTty(true); // @pest-mutate-ignore: TrueToFalse,RemoveMethodCall
				$process->start(); // @pest-mutate-ignore: RemoveMethodCall
			} else {
				/* Process::buildCallback() appends every byte to a php://temp stream
				 * as well as calling this callback, and nothing ever reads it back.
				 * With no timeout, a long poller run spooled its whole output to disk
				 * for no reader. Only memory use shows whether the copy is kept, so
				 * removing this call is not a mutant a test can observe. */
				$process->disableOutput(); // @pest-mutate-ignore: RemoveMethodCall
				$process->start(static function (string $type, string $buffer) use ($out): void {
					$out->passthrough($buffer, $type === Process::ERR);
				});
			}

			if ($this->afterStart !== null) {
				($this->afterStart)();
			}

			/* From here forward() signals the child itself. A signal that came
			 * while start() ran was only recorded, because the child was not
			 * known yet: hand it on now. */
			$this->running = $process;
			$late          = $this->pending;
			$this->pending = null;

			if ($late !== null) {
				$this->deliver($process, $late);
			}

			return $process->wait();
		} catch (ProcessSignaledException $exception) {
			/* A child the kernel killed has no exit code of its own, and Process
			 * throws rather than returning one. Report it the way a shell does so
			 * cron and systemd see 137 or 143, not a rendered stack trace. */
			return 128 + $exception->getSignal();
		}
	}

	/**
	 * Pass a signal on to the running script, or keep it for dispatch().
	 *
	 * Without this a SIGTERM to bin/cacti leaves the legacy script running,
	 * possibly mid-write to the database, with nothing left to reap it. This
	 * runs inside a signal handler, so it never throws and never asks the
	 * process for its state: until start() has returned the signal is only
	 * recorded, and dispatch() either does not start the script or passes the
	 * signal on as soon as it has.
	 */
	public function forward(int $signal): void {
		if ($this->running === null) {
			$this->pending = $signal;

			return;
		}

		$this->deliver($this->running, $signal);
	}

	private function deliver(Process $process, int $signal): void {
		try {
			$process->signal($signal);
		} catch (ProcessLogicException) {
			/* The child can exit between signal delivery and Process::signal().
			 * Its real exit status remains authoritative in that race. */
		}
	}
}
