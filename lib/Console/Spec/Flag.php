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

/**
 * An option without a value: --force, or -f.
 *
 * Giving it more than once counts, so -vvv reads as three. A flag that
 * shares its name with an older option that took a value names the setting
 * which now takes it, so --version shows the version and --version=3 does not.
 */
final readonly class Flag implements Option {
	/** @var list<string> */
	public array $short;

	/**
	 * @param list<string> $short    one-character forms, such as ['f']
	 * @param string       $valueFor the setting that receives VALUE of --name=VALUE, or '' to refuse one
	 */
	public function __construct(public string $name, public string $summary = '', array $short = [], public string $valueFor = '') {
		Names::parameter($name);
		$this->short = Names::short($short);
	}

	#[\Override]
	public function name(): string {
		return $this->name;
	}

	#[\Override]
	public function summary(): string {
		return $this->summary;
	}

	#[\Override]
	public function shortNames(): array {
		return $this->short;
	}

	#[\Override]
	public function takesValue(): bool {
		return false;
	}

	#[\Override]
	public function defaultValue(): ?string {
		return null;
	}
}
