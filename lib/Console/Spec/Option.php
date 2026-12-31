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
 * A parameter written as --name or as a one-character -x.
 */
interface Option extends Parameter {
	/**
	 * The one-character forms, without the dash.
	 *
	 * @return list<string>
	 */
	public function shortNames(): array;

	/**
	 * Whether the option is followed by a value.
	 */
	public function takesValue(): bool;

	/**
	 * The value when the option is not given, or null for none.
	 */
	public function defaultValue(): ?string;
}
