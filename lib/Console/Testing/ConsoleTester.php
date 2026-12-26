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

namespace Cacti\Console\Testing;

use Cacti\Console\Command\Command;
use Cacti\Console\CommandRunner;
use Cacti\Console\Output\ColourMode;
use Cacti\Console\Output\CommandConsole;
use Cacti\Console\Output\Stream;
use Cacti\Console\Signal\SignalTrap;
use Cacti\Console\Verbosity;

/**
 * Runs commands with in-memory streams, for tests.
 *
 * The first word of a run names the command, by its name or an alias, as on
 * the bin/cacti command line; the rest are its arguments.
 */
final class ConsoleTester {
	/** @var array<string, Command> by name and alias */
	private array $commands = [];

	public function __construct(private readonly ?SignalTrap $trap = null) {
	}

	/**
	 * A tester for one command.
	 */
	public static function of(Command $command, ?SignalTrap $trap = null): self {
		$tester = new self($trap);
		$tester->add($command);

		return $tester;
	}

	public function add(Command $command): void {
		$spec = $command->spec();

		foreach ([$spec->name, ...$spec->aliases] as $name) {
			$this->commands[$name] = $command;
		}
	}

	/**
	 * The command a name or alias stands for.
	 */
	public function find(string $name): Command {
		return $this->commands[$name] ?? throw new \InvalidArgumentException(sprintf('No command is named \'%s\'.', $name));
	}

	/**
	 * Run a command line: the command's name or alias, then its arguments.
	 *
	 * @param non-empty-list<string> $words
	 * @param list<string>|null      $answers     lines typed at the prompts; null when there is no terminal to ask on
	 * @param bool                   $terminal    whether stdout and stderr look like a terminal, for colour and progress
	 * @param bool                   $interactive false to ask no questions and take the default answers
	 */
	public function run(array $words, ?array $answers = null, bool $terminal = false, Verbosity $verbosity = Verbosity::Low, ColourMode $colour = ColourMode::Auto, bool $interactive = true): TestRun {
		$command = $this->find($words[0]);
		$stdout  = Stream::memory(terminal: $terminal);
		$stderr  = Stream::memory(terminal: $terminal);
		$stdin   = Stream::memory(implode('', array_map(static fn (string $line): string => $line . "\n", $answers ?? [])), $answers !== null);
		$console = new CommandConsole($stdout, $stderr, $interactive ? $stdin : null, $verbosity, $colour);
		$status  = (new CommandRunner($command, $this->trap))->run(['cacti ' . $command->spec()->name, ...array_slice($words, 1)], $console);

		return new TestRun($status, $stdout->contents(), $stderr->contents());
	}
}
