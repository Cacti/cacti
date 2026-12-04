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
 * A PHP binary path containing a space splits into two words unless the
 * script query quotes it, as the script server queries already do.
 */
test('the host MIB script queries quote the PHP binary placeholder', function (string $file, string $script) {
	$xml = simplexml_load_file(dirname(__DIR__, 3) . '/resource/script_queries/' . $file);

	expect($xml)->not->toBeFalse()
		->and((string) $xml->script_path)->toBe('"|path_php_binary|" -q |path_cacti|/scripts/' . $script);
})->with([
	'CPU'        => ['host_cpu.xml', 'query_host_cpu.php'],
	'partitions' => ['host_disk.xml', 'query_host_partitions.php'],
]);
