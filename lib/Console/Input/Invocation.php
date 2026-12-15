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

namespace Cacti\Console\Input;

use Cacti\Console\Exception\SpecError;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Parameter;
use Cacti\Console\Spec\Positional;
use Cacti\Console\Spec\PositionalList;
use Cacti\Console\Spec\RepeatableSetting;
use Cacti\Console\Spec\Setting;

/**
 * What one command line asked a command to do.
 *
 * Each reader names the parameter and must match its kind: reading a flag as
 * a setting is a mistake in the command and raises SpecError.
 */
final readonly class Invocation {
	/**
	 * @param array<string, list<string>> $values every value given to a setting or positional parameter, by name
	 * @param array<string, int>          $counts how many times each flag was given, by name
	 * @param bool                        $help   whether -h or --help came before anything wrong
	 */
	public function __construct(public CommandSpec $spec, private array $values = [], private array $counts = [], public bool $help = false) {
	}

	/**
	 * Whether a flag was given.
	 */
	public function flag(string $name): bool {
		return $this->count($name) > 0;
	}

	/**
	 * How many times a flag was given.
	 */
	public function count(string $name): int {
		$this->expect($name, Flag::class);

		return $this->counts[$name] ?? 0;
	}

	/**
	 * The last value of a setting, or its default.
	 */
	public function setting(string $name): ?string {
		$setting = $this->expect($name, Setting::class);
		$values  = $this->values[$name] ?? [$setting->default];

		return $values[count($values) - 1];
	}

	/**
	 * Every value of a repeatable setting, in command-line order.
	 *
	 * @return list<string>
	 */
	public function settings(string $name): array {
		$this->expect($name, RepeatableSetting::class);

		return $this->values[$name] ?? [];
	}

	/**
	 * The value of a positional parameter, or its default.
	 */
	public function positional(string $name): ?string {
		$positional = $this->expect($name, Positional::class);

		return $this->values[$name][0] ?? $positional->default;
	}

	/**
	 * The words a positional list took.
	 *
	 * @return list<string>
	 */
	public function positionals(string $name): array {
		$this->expect($name, PositionalList::class);

		return $this->values[$name] ?? [];
	}

	/**
	 * Whether the command line gave the parameter at all.
	 */
	public function given(string $name): bool {
		$this->spec->parameter($name);

		return isset($this->values[$name]) || isset($this->counts[$name]);
	}

	/**
	 * @template T of Parameter
	 *
	 * @param class-string<T> $kind
	 *
	 * @return T
	 */
	private function expect(string $name, string $kind): Parameter {
		$parameter = $this->spec->parameter($name);

		if (!$parameter instanceof $kind) {
			throw new SpecError(sprintf('The parameter "%s" of %s is not a %s.', $name, $this->spec->name, basename(strtr($kind, '\\', '/'))));
		}

		return $parameter;
	}
}
