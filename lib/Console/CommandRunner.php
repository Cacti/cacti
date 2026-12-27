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

use Cacti\Console\Command\Command;
use Cacti\Console\Exception\Interrupted;
use Cacti\Console\Exception\UsageError;
use Cacti\Console\Input\ArgumentParser;
use Cacti\Console\Output\CommandConsole;
use Cacti\Console\Output\Stream;
use Cacti\Console\Signal\PcntlSignalTrap;
use Cacti\Console\Signal\SignalTrap;
use Cacti\Console\Spec\CommandSpec;

/**
 * Runs one Command for the cli/ script that holds it.
 *
 * bin/cacti starts the script as before; the script hands its arguments to
 * the command through this class. It answers -h and --help, reports a usage
 * mistake with the usage line and status 1, reports anything else the command
 * throws as an "ERROR: " line with status 1, and ends the command with
 * 128 + the signal number on a signal its spec lists in stopOn.
 */
final class CommandRunner {
	public function __construct(private readonly Command $command, private readonly ?SignalTrap $trap = null) {
	}

	/**
	 * Run the command with the process's own streams, as a cli/ script does.
	 *
	 * @param list<string> $argv the script name followed by its arguments
	 */
	public static function launch(Command $command, array $argv): int {
		return (new self($command, PcntlSignalTrap::whenAvailable()))->run($argv);
	}

	public function command(): Command {
		return $this->command;
	}

	/**
	 * Run a command line and return the exit status.
	 *
	 * The usage, the help and the hint name the program that was run: the
	 * script's own name when it is run directly, as its display_help() did.
	 *
	 * @param list<string>    $argv    the program name followed by the command's arguments
	 * @param ?CommandConsole $console defaults to one on STDOUT, STDERR and STDIN
	 */
	public function run(array $argv, ?CommandConsole $console = null): int {
		$spec    = $this->command->spec();
		$program = basename($argv[0] ?? 'cacti ' . $spec->name);
		$console ??= new CommandConsole(new Stream(STDOUT), new Stream(STDERR), new Stream(STDIN));

		try {
			$arguments = ArgumentParser::parse($spec, array_slice($argv, 1));

			if ($arguments->help) {
				$console->result(implode("\n", [self::usage($program, $spec), '', $spec->summary, '', ...Help::options($spec)]));

				return 0;
			}

			return $this->guarded(fn (): int => $this->command->handle($arguments, $console));
		} catch (UsageError $error) {
			$console->fail($error->getMessage());
			$console->hint([self::usage($program, $spec), Text::__('Try \'%s --help\' for more information.', $program)]);

			return 1;
		} catch (\Throwable $error) {
			$console->fail(
				$error->getMessage() !== '' ? $error->getMessage() : $error::class,
				[sprintf('%s at %s:%d', $error::class, $error->getFile(), $error->getLine()), ...explode("\n", $error->getTraceAsString())]
			);

			return 1;
		}
	}

	/**
	 * The "usage:" line, in the layout of Help::usage() but with the program for the command name.
	 */
	private static function usage(string $program, CommandSpec $spec): string {
		return rtrim('usage: ' . $program . ' ' . Help::synopsis($spec));
	}

	/**
	 * Run the command with the signals in its stopOn caught, and put the old handlers back after.
	 *
	 * @param \Closure(): int $run
	 */
	private function guarded(\Closure $run): int {
		$signals = $this->command->spec()->stopOn;

		// without a trap the signal numbers may not be defined either
		if ($this->trap === null || $signals === []) {
			return $run();
		}

		try {
			$this->trap->catch($signals, static fn (int $signal): never => throw new Interrupted($signal));

			return $run();
		} catch (Interrupted $interrupted) {
			return 128 + $interrupted->signal;
		} finally {
			$this->trap->release();
		}
	}
}
