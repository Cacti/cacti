<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

namespace Cacti\Console\Command;

use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\Console;

/** Native option parsing with execution delegated to the matching CLI script. */
abstract class ScriptBackedCommand extends VersionedCommand {
	private ?CapturedScriptCommand $script = null;

	/** a signal that came before the script was known */
	private ?int $pending = null;

	#[\Override]
	final protected function execute(Invocation $in, Console $out, string $root): int {
		$this->script = new CapturedScriptCommand($in->spec->name, $in->spec->aliases[0], $root);

		if ($this->pending !== null) {
			$this->script->forward($this->pending);
			$this->pending = null;
		}

		return $this->script->dispatch($this->arguments($in), $out);
	}

	/**
	 * Pass a signal on to the script, as CapturedScriptCommand::forward() does.
	 *
	 * This runs inside a signal handler: it only records a signal that comes
	 * before execute() has made the script.
	 */
	final public function forward(int $signal): void {
		if ($this->script === null) {
			$this->pending = $signal;

			return;
		}

		$this->script->forward($signal);
	}

	/** @return list<string> */
	protected function arguments(Invocation $in): array {
		return InvocationArgv::toArgv($in);
	}

	#[\Override]
	final protected function readVersion(string $root): string {
		return $this->fileVersion($root);
	}
}
