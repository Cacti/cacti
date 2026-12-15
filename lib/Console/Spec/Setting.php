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
 * An option with one value: --poller=2, --poller 2, -p2 or -p 2.
 *
 * Given more than once, the last value counts.
 */
final readonly class Setting implements Option {
	/** @var list<string> */
	public array $short;

	/**
	 * @param string       $placeholder how the help shows the value, such as 'ID'
	 * @param ?string      $default     the value when the option is not given
	 * @param list<string> $short       one-character forms, such as ['p']
	 */
	public function __construct(
		public string $name,
		public string $summary = '',
		public string $placeholder = 'VALUE',
		public ?string $default = null,
		array $short = [],
	) {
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
		return $this->default;
	}
}
