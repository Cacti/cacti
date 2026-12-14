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
 * Loads the Cacti\RateLimiter and Cacti\Auth classes for probe scripts that
 * run without the Composer autoloader, so that no vendor helper functions
 * collide with the runtime fakes those probes declare. The sign-in page the
 * probes load names Cacti\Auth classes such as RememberMePolicy. The
 * limiters read the time through Cacti\Clock, which implements the PSR-20
 * interface from psr/clock.
 */
spl_autoload_register(static function (string $class) : void {
	foreach (['Cacti\\RateLimiter\\' => '/lib/RateLimiter/', 'Cacti\\Auth\\' => '/lib/Auth/', 'Cacti\\Clock\\' => '/lib/Clock/', 'Psr\\Clock\\' => '/include/vendor/psr/clock/src/'] as $prefix => $directory) {
		if (str_starts_with($class, $prefix)) {
			$file = dirname(__DIR__, 3) . $directory . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

			if (is_file($file)) {
				require $file;
			}

			return;
		}
	}
});
