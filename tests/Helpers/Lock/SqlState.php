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

namespace Cacti\Tests\Helpers\Lock;

/**
 * Builds PDOExceptions with a given SQLSTATE, as a driver raises them.
 */
final class SqlState {
	public static function error(string $sqlstate, string $message) : \PDOException {
		$error = new \PDOException($message);
		(new \ReflectionProperty(\Exception::class, 'code'))->setValue($error, $sqlstate);

		return $error;
	}
}
