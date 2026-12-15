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
 * does and what it accepts.
 */
final readonly class CommandSpec {
	/** @var array<string, Option> each form of each option, such as '--poller' and '-p' */
	private array $options;

	/** @var array<string, Parameter> */
	private array $byName;

	/**
	 * @param string          $name       the command name, such as 'device:add'
	 * @param string          $summary    one line for the command list
	 * @param list<Parameter> $parameters options and positional parameters, in help order
	 */
	public function __construct(public string $name, public string $summary, public array $parameters = []) {
		Names::command($name);

		$options = [];
		$byName  = [];

		foreach ($parameters as $parameter) {
			$name = $parameter->name();

			if (isset($byName[$name])) {
				throw new SpecError(sprintf('The command %s cannot name a parameter "%s": the name is taken.', $this->name, $name));
			}

			$byName[$name] = $parameter;

			if ($parameter instanceof Option) {
				$forms = ['--' . $name, ...array_map(static fn (string $short): string => '-' . $short, $parameter->shortNames())];

				foreach ($forms as $key) {
					if (isset($options[$key])) {
						throw new SpecError(sprintf('The command %s cannot use the option %s: it is taken.', $this->name, $key));
					}

					$options[$key] = $parameter;
				}

				continue;
			}

			if (!$parameter instanceof Positional) {
				throw new SpecError(sprintf('The command %s has a parameter "%s" of an unknown kind.', $this->name, $name));
			}
		}

		$this->options = $options;
		$this->byName  = $byName;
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
	 * @return list<Positional>
	 */
	public function positionals(): array {
		return array_values(array_filter($this->parameters, static fn (Parameter $parameter): bool => $parameter instanceof Positional));
	}
}
