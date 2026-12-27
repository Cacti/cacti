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

namespace Cacti\Console\Exception;

/**
 * A command chose to stop when a signal arrived.
 *
 * Thrown from the signal handler, so it unwinds the command from wherever it
 * was; the application then exits the way a shell reports a signal, with
 * 128 plus the signal number.
 */
final class Interrupted extends \RuntimeException implements ConsoleError {
	public function __construct(public readonly int $signal) {
		parent::__construct(sprintf('Interrupted by signal %d.', $signal));
	}
}
