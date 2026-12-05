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
 * One thing a command accepts on its command line.
 */
interface Parameter {
	/**
	 * The name the command reads the value by; for an option also its long form.
	 */
	public function name(): string;

	/**
	 * One line for the help, or '' for none.
	 */
	public function summary(): string;
}
