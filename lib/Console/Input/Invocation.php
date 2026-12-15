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
use Cacti\Console\Spec\Setting;

/**
 * What one command line asked a command to do.
 *
 * Each reader names the parameter and must match its kind: reading a flag as
 * a setting is a mistake in the command and raises SpecError.
 */
final readonly class Invocation {
	/**
	 * @param array<string, string> $values the value given to each setting or positional parameter, by name
	 * @param array<string, true>   $flags  the flags that were given, by name
	 */
	public function __construct(public CommandSpec $spec, private array $values = [], private array $flags = []) {
	}

	/**
	 * Whether a flag was given.
	 */
	public function flag(string $name): bool {
		$this->expect($name, Flag::class);

		return isset($this->flags[$name]);
	}

	/**
	 * The last value of a setting, or its default.
	 */
	public function setting(string $name): ?string {
		$setting = $this->expect($name, Setting::class);

		return $this->values[$name] ?? $setting->default;
	}

	/**
	 * The value of a positional parameter, or null.
	 */
	public function positional(string $name): ?string {
		$this->expect($name, Positional::class);

		return $this->values[$name] ?? null;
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
