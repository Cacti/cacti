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
 |                                                                         |
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

namespace Cacti\Tests\Helpers;

/**
 * Shared unit-test stub registry for Cacti plugins so plugins do not have to
 * duplicate core db_*, request-variable, and config stubs in every repo.
 */
final class PluginTestStubs {
	/** @var array<string, mixed> */
	public static array $returns = [];

	/** @var array<int, array{fn:string, args:array<int, mixed>}> */
	public static array $calls = [];

	/** @var array<string, mixed> */
	public static array $configOptions = [];

	public static function reset(): void {
		self::$returns       = [];
		self::$calls         = [];
		self::$configOptions = [];
	}

	public static function willReturn(string $fn, mixed $value): void {
		self::$returns[$fn] = $value;
	}

	public static function record(string $fn, mixed ...$args): mixed {
		self::$calls[] = ['fn' => $fn, 'args' => $args];

		return self::$returns[$fn] ?? null;
	}

	/**
	 * @return array<int, array{fn:string, args:array<int, mixed>}>
	 */
	public static function callsTo(string $fn): array {
		return array_values(array_filter(self::$calls, static fn (array $c): bool => $c['fn'] === $fn));
	}
}
