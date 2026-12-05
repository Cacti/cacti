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

/*
 * Loads the Cacti\RateLimiter classes for probe scripts that run without the
 * Composer autoloader, so that no vendor helper functions collide with the
 * runtime fakes those probes declare.
 */
spl_autoload_register(static function (string $class) : void {
	$prefix = 'Cacti\\RateLimiter\\';

	if (str_starts_with($class, $prefix)) {
		$file = dirname(__DIR__, 3) . '/lib/RateLimiter/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

		if (is_file($file)) {
			require $file;
		}
	}
});
