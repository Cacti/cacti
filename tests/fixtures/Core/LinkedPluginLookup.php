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
 * Prints which plugin api_plugin_get_script_plugin() finds for each script, and
 * every PHP warning it raises. The caller builds the directory tree.
 */

if (PHP_SAPI !== 'cli') {
	exit(1);
}

$case = json_decode((string) base64_decode($argv[1] ?? '', true), true, 8, JSON_THROW_ON_ERROR);

// Coverage is written at the end, which open_basedir would refuse.
if (empty($case['open_basedir'])) {
	require_once dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
}

$plugins_integrated = [];
$warnings           = [];
$found              = [];

function db_fetch_cell_prepared($sql, $params = [], $col = '', $log = true) {
	global $case;

	return in_array($params[0], $case['enabled'], true) ? '1' : '4';
}

function get_executed_script() {
	return '';
}

require_once dirname(__DIR__, 3) . '/lib/plugins.php';

set_error_handler(static function (int $level, string $message) use (&$warnings) : bool {
	if (error_reporting() & $level) {
		$warnings[] = $message;
	}

	return true;
});

if (!empty($case['unlisted'])) {
	// file modes do not apply to root, so root hands the tree to another user first
	if (function_exists('posix_getuid') && posix_getuid() === 0) {
		$tree = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($case['root'], FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);

		foreach ($tree as $entry) {
			if (!$entry->isLink()) {
				chown($entry->getPathname(), 65534);
			}
		}

		chown($case['root'], 65534);
		posix_setuid(65534);
	}

	chmod($case['root'] . '/cacti/plugins', 0300);
}

if (!empty($case['open_basedir'])) {
	ini_set('open_basedir', $case['root'] . '/cacti' . PATH_SEPARATOR . $case['root'] . '/opt/monitor');
}

foreach ($case['scripts'] as $script) {
	$found[$script] = api_plugin_get_script_plugin($case['root'] . '/' . $script, '/index.php', $case['root'] . '/cacti/plugins', '/');
}

print json_encode(['found' => $found, 'warnings' => $warnings], JSON_THROW_ON_ERROR);
