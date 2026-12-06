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

namespace Cacti\Console\Spec;

use Cacti\Console\Exception\SpecError;

/**
 * Everything bin/cacti needs to know about a command: its name, what it
 * does, how it is called and what it accepts.
 *
 * Every command answers -h and --help with its usage, so no parameter may be
 * called help or h.
 *
 * $stopOn lists the signals that end the command where it is, the way a
 * cli/ script's sig_handler() does: the application throws Interrupted at
 * that point, so the command's finally blocks run, and exits with 128 plus
 * the signal number. Other signals keep their usual handling.
 */
final readonly class CommandSpec {
	/** @var list<string> */
	public array $usage;

	/** @var list<string> */
	public array $aliases;

	/** @var list<Parameter> */
	public array $parameters;

	/** @var array<string, Option> each form of each option, such as '--poller' and '-p' */
	private array $options;

	/** @var array<string, Parameter> */
	private array $byName;

	/**
	 * @param string          $name       the command name, such as 'device:add'
	 * @param string          $summary    one line for the command list
	 * @param list<string>    $usage      lines after "usage: cacti", or [] to derive one from the parameters
	 * @param list<Parameter> $parameters options and positional parameters, in help order
	 * @param list<string>    $aliases    other names that run the command
	 * @param list<int>       $stopOn     signals that stop the command, such as SIGTERM and SIGINT
	 */
	public function __construct(public string $name, public string $summary, array $usage = [], array $parameters = [], array $aliases = [], public array $stopOn = []) {
		Names::command($name);
		$this->aliases = array_map(Names::command(...), $aliases);
		$this->usage   = $usage;

		$options = [];
		$byName  = [];
		$tail    = null;

		foreach ($parameters as $parameter) {
			$name = $parameter->name();

			if (isset($byName[$name]) || $name === 'help') {
				throw new SpecError(sprintf('The command %s cannot name a parameter "%s": the name is taken.', $this->name, $name));
			}

			$byName[$name] = $parameter;

			if ($parameter instanceof Option) {
				$forms = ['--' . $name, ...array_map(static fn (string $short): string => '-' . $short, $parameter->shortNames())];

				foreach ($forms as $key) {
					if (isset($options[$key]) || $key === '-h') {
						throw new SpecError(sprintf('The command %s cannot use the option %s: it is taken.', $this->name, $key));
					}

					$options[$key] = $parameter;
				}

				continue;
			}

			if (!$parameter instanceof Positional && !$parameter instanceof PositionalList) {
				throw new SpecError(sprintf('The command %s has a parameter "%s" of an unknown kind.', $this->name, $name));
			}

			// only the last positional parameter may be a list, and a required one cannot follow an optional one
			if ($tail !== null && ($tail instanceof PositionalList || (!$tail->required && $parameter->required))) {
				throw new SpecError(sprintf('The command %s cannot take "%s" after "%s".', $this->name, $name, $tail->name));
			}

			$tail = $parameter;
		}

		$this->parameters = $parameters;
		$this->options    = $options;
		$this->byName     = $byName;
	}

	/**
	 * The option written as $form, such as '--poller' or '-p', if there is one.
	 */
	public function option(string $form): ?Option {
		return $this->options[$form] ?? null;
	}

	/**
	 * The parameter called $name.
	 */
	public function parameter(string $name): Parameter {
		return $this->byName[$name] ?? throw new SpecError(sprintf('The command %s has no parameter "%s".', $this->name, $name));
	}

	/**
	 * The positional parameters in command-line order.
	 *
	 * @return list<Positional|PositionalList>
	 */
	public function positionals(): array {
		return array_values(array_filter(
			$this->parameters,
			static fn (Parameter $parameter): bool => $parameter instanceof Positional || $parameter instanceof PositionalList
		));
	}
}
