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

/*
 * Loads the lock test helpers, one class per file in this directory. The
 * test suite has no Composer autoload-dev mapping, so tests require this.
 */
spl_autoload_register(static function (string $class) : void {
	if (str_starts_with($class, __NAMESPACE__ . '\\')) {
		$file = __DIR__ . '/' . substr($class, strlen(__NAMESPACE__) + 1) . '.php';

		if (is_file($file)) {
			require $file;
		}
	}
});
