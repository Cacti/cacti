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

/** @internal Prevent sink failures from re-entering Cacti's error handler. */
final class Dispatcher {
	private static bool $busy      = false;
	private static int $dropped    = 0;
	private static int $nextNotice = 0;

	public static function dropped() : int {
		return self::$dropped;
	}

	/** @param callable(): Sink $factory */
	public static function dispatch(callable $factory, mixed $input, string $app = 'CMDPHP') : void {
		self::attempt(static function () use ($factory, $input, $app) : void {
			// cacti_log() accepts any scalar, and the text log prints it.
			$factory()->write($input instanceof LogEvent ? $input : LogEvent::legacy(is_array($input) ? $input : (string) $input, $app));
		});
	}

	public static function rotate(string $directory, string $textLog, \DateTimeInterface $date, int $days) : void {
		self::attempt(static fn () => (new JsonFile($directory, $textLog))->rotate($date, $days));
	}

	private static function attempt(callable $operation) : void {
		if (self::$busy) {
			self::$dropped++;

			return;
		}

		self::$busy = true;
		set_error_handler(static function () : never {
			throw new \RuntimeException('Structured logging failed.');
		});

		try {
			$operation();
		} catch (\Throwable) {
			self::$dropped++;

			if (time() >= self::$nextNotice) {
				self::$nextNotice = time() + 60;

				try {
					error_log('Cacti structured log unavailable. Check directory, permissions, lock and disk space. Failed operations in this process: ' . self::$dropped);
				} catch (\Throwable) {
					// The fallback must never interrupt a poll.
				}
			}
		} finally {
			restore_error_handler();
			self::$busy = false;
		}
	}
}
