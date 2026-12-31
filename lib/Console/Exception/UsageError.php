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

use Cacti\Console\Spec\CommandSpec;

/**
 * The command line asks for something the command does not accept.
 *
 * The message is shown to the operator after "ERROR: ", followed by the usage
 * of the command $spec describes, or a pointer to bin/cacti's help when it
 * is null. A command that finds a value it cannot use throws it with
 * $in->spec.
 */
final class UsageError extends \RuntimeException implements ConsoleError {
	public function __construct(string $message, public readonly ?CommandSpec $spec = null) {
		parent::__construct($message);
	}
}
