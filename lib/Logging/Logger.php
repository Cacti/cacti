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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

namespace Cacti\Logging;

use Psr\Log\AbstractLogger;
use Psr\Log\InvalidArgumentException;
use Psr\Log\LogLevel;

/** PSR-3 entry point. Keep Cacti's routing and verbosity decisions in one place. */
final class Logger extends AbstractLogger {
	public function __construct(private readonly string $app = 'CMDPHP') {
	}

	#[\Override]
	public function log($level, string|\Stringable $message, array $context = []) : void {
		if (!is_string($level) || !in_array($level, LogEvent::LEVELS, true)) {
			throw new InvalidArgumentException('Unknown PSR-3 log level.');
		}

		cacti_log(new LogEvent($level, $message, $context, $this->app), false, $this->app,
			$level === LogLevel::DEBUG ? POLLER_VERBOSITY_DEBUG : POLLER_VERBOSITY_LOW);
	}
}
