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
 * One word of the command line that is not an option, taken in order.
 */
final readonly class Positional implements Parameter {
	/**
	 * @param bool    $required whether the command line must give it
	 * @param ?string $default  the value when an optional one is left out
	 */
	public function __construct(public string $name, public string $summary = '', public bool $required = true, public ?string $default = null) {
		Names::parameter($name);
	}

	#[\Override]
	public function name(): string {
		return $this->name;
	}

	#[\Override]
	public function summary(): string {
		return $this->summary;
	}
}
