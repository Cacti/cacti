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

namespace Cacti\Console\Command;

use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\CommandConsole;
use Cacti\Console\Spec\CommandSpec;

/**
 * A command bin/cacti runs in-process.
 *
 * The application reads the command line against spec(), answers -h and
 * --help itself, and calls handle() with the result. handle() returns the
 * exit status; anything it throws is reported as an "ERROR: " line and the
 * command exits with 1. The signals listed in the spec's stopOn end it early.
 */
interface Command {
	public function spec(): CommandSpec;

	public function handle(Invocation $in, CommandConsole $out): int;
}
