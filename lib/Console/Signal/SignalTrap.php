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

namespace Cacti\Console\Signal;

/**
 * Catches signals for the length of one command.
 */
interface SignalTrap {
	/**
	 * Send each of $signals to $handler until release() is called.
	 *
	 * @param list<int>           $signals
	 * @param \Closure(int): void $handler
	 */
	public function catch(array $signals, \Closure $handler): void;

	/**
	 * Put back the handlers that were in place before catch().
	 */
	public function release(): void;
}
