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
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Positional;
use Cacti\Console\Spec\PositionalList;
use Cacti\Console\Spec\RepeatableSetting;
use Cacti\Console\Spec\Setting;

/**
 * Converts a parsed Invocation back into CLI arguments for legacy script delegation.
 */
final class InvocationArgv {
	/**
	 * @return list<string>
	 */
	public static function toArgv(Invocation $in): array {
		$argv = [];

		foreach ($in->spec->parameters as $param) {
			$name = $param->name();

			if ($param instanceof Flag) {
				if ($in->flag($name)) {
					$argv[] = '--' . $name;
				}
			} elseif ($param instanceof Setting) {
				$value = $in->setting($name);

				if ($in->given($name) && $value !== null) {
					$argv[] = '--' . $name . '=' . $value;
				}
			} elseif ($param instanceof RepeatableSetting) {
				foreach ($in->settings($name) as $value) {
					$argv[] = '--' . $name . '=' . $value;
				}
			} elseif ($param instanceof Positional) {
				$value = $in->positional($name);

				if ($value !== null && $value !== '') {
					$argv[] = $value;
				}
			} elseif ($param instanceof PositionalList) {
				foreach ($in->positionals($name) as $value) {
					$argv[] = $value;
				}
			}
		}

		return $argv;
	}
}
