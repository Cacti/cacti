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
 * An option that may be given several times, each with a value: --id=1 --id=2.
 */
final readonly class RepeatableSetting implements Option {
	/** @var list<string> */
	public array $short;

	/**
	 * @param string       $placeholder            how the help shows the value, such as 'ID'
	 * @param list<string> $short                  one-character forms
	 * @param bool         $allowSeparateDashValue whether a value starting with a dash can follow as a separate word
	 */
	public function __construct(public string $name, public string $summary = '', public string $placeholder = 'VALUE', array $short = [], public bool $allowSeparateDashValue = true) {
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
		return true;
	}

	#[\Override]
	public function defaultValue(): ?string {
		return null;
	}
}
