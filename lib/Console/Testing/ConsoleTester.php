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

use Cacti\Console\Application;
use Cacti\Console\Command\Command;
use Cacti\Console\Output\Stream;
use Cacti\Console\Signal\SignalTrap;

/**
 * Runs command lines in memory for tests: stdout and stderr are collected,
 * and stdin holds the answers to type at the prompts.
 */
final class ConsoleTester {
	public function __construct(private readonly Application $application) {
	}

	/**
	 * A tester for one command in an application of its own.
	 */
	public static function of(Command $command, ?SignalTrap $trap = null): self {
		$application = new Application('test', '0.0', $trap);
		$application->add($command);

		return new self($application);
	}

	/**
	 * Run the words after the program name.
	 *
	 * @param list<string>      $words
	 * @param list<string>|null $answers  lines typed at the prompts; null when there is no terminal to ask on
	 * @param bool              $terminal whether stdout and stderr look like a terminal, for colour and progress
	 */
	public function run(array $words, ?array $answers = null, bool $terminal = false): TestRun {
		$stdout = Stream::memory(terminal: $terminal);
		$stderr = Stream::memory(terminal: $terminal);
		$stdin  = Stream::memory(implode('', array_map(static fn (string $line): string => $line . "\n", $answers ?? [])), $answers !== null);
		$status = $this->application->run(['cacti', ...$words], $stdout, $stderr, $stdin);

		return new TestRun($status, $stdout->contents(), $stderr->contents());
	}
}
