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

/**
 * Prepends the coverage helper to the stub a scratch copy of a script includes
 * first, so the lines the copy runs in its own process count for the original.
 */
function credit_scratch_script(string $stub, string $copy, string $original) : void {
	$header = sprintf("<?php\nrequire_once %s;\n\$GLOBALS['cacti_fixture_source_map'][%s] = %s;\n?>",
		var_export(__DIR__ . '/FixtureCoverage.php', true), var_export(realpath($copy), true), var_export(realpath($original), true));

	file_put_contents($stub, $header . file_get_contents($stub));
}
