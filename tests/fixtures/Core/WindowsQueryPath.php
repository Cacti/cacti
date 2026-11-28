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

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
$root = dirname(__DIR__, 3);
require $root . '/include/global_constants.php';
require $root . '/lib/functions.php';
require $root . '/lib/data_query.php';

$directory = sys_get_temp_dir() . '/Cacti query (test) ' . bin2hex(random_bytes(6));
mkdir($directory);
$log = $directory . '/query.log';
$script = $directory . '/query.php';
$config = array(
	'is_web' => false,
	'poller_id' => 1,
	'library_path' => $root . '/lib',
	'base_path' => $directory,
	'cacti_server_os' => 'win32',
	'config_options_array' => array(
		'path_php_binary' => PHP_BINARY,
		'path_cactilog' => $log,
		'log_destination' => 1,
		'log_verbosity' => POLLER_VERBOSITY_MEDIUM,
		'selective_debug' => ''
	)
);

try {
	file_put_contents($script, '<?php print "selected fixture";');
	$cmd = get_script_query_path('', '"|path_php_binary|" -q "|path_cacti|/query.php"', 0);
	$expected = '"' . str_replace('/', '\\', PHP_BINARY) . '" -q "' . str_replace('/', '\\', $script) . '" ';
	if ($cmd !== $expected || get_script_query_path('', 'C:/CactiLab/query.php', 0) !== 'C:\CactiLab\query.php ') {
		throw new RuntimeException('A valid Windows path was changed');
	}
	if (get_script_query_path('', 'C:/Cacti[Lab]/query.php', 0) !== false || !is_file($log)) {
		throw new RuntimeException('The unsupported path must be rejected and logged');
	}
	if (DIRECTORY_SEPARATOR === '\\') {
		exec($cmd, $lines, $status);
		if ($status !== 0 || $lines !== array('selected fixture')) {
			throw new RuntimeException('The configured script did not run');
		}
	}
} finally {
	if (is_file($log)) {
		unlink($log);
	}
	unlink($script);
	rmdir($directory);
}
