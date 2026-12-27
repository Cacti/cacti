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
 * Every remaining word of the command line; the last positional parameter.
 */
final readonly class PositionalList implements Parameter {
	/**
	 * @param bool $required whether at least one word must be given
	 */
	public function __construct(public string $name, public string $summary = '', public bool $required = false) {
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
