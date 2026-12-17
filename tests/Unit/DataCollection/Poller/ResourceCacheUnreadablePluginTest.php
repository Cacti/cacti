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
 * update_resource_cache() lists the plugins directory and each plugin's
 * directory to cache their files for remote data collectors. A directory the
 * poller account cannot list, such as a plugin unpacked as another user with
 * mode 0700, makes scandir() return false. The main poller must log and skip
 * it, and still cache the other plugins, instead of ending with a TypeError.
 */

namespace ResourceCacheUnreadablePluginFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function db_fetch_cell($sql, $column = '', $log = true, $conn = false) {
	return 2;
}

function db_fetch_assoc($sql, $log = true, $conn = false) {
	return array();
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function cacti_log($message, $output = false, $environ = '', $level = 0) {
	$GLOBALS['resource_cache_log'][] = $message;
}

function cache_in_path($path, $type, $recursive = true) {
	$GLOBALS['resource_cache_cached'][] = $type . ':' . basename($path);
}

function resource_cache_tree() : string {
	$base = sys_get_temp_dir() . '/cacti-resource-cache-' . getmypid() . '-' . bin2hex(random_bytes(4));

	foreach (array('scripts', 'resource', 'plugins/good/setup', 'plugins/locked') as $dir) {
		mkdir($base . '/' . $dir, 0755, true);
	}

	file_put_contents($base . '/plugins/good/INFO', "[info]\nname = good\n");
	file_put_contents($base . '/plugins/good/setup.php', '<?php');
	file_put_contents($base . '/plugins/locked/INFO', "[info]\nname = locked\n");

	/* searchable so INFO can be read, but not listable */
	chmod($base . '/plugins/locked', 0300);

	return $base;
}

test('an unlistable plugin directory is logged and skipped while the others are cached', function () {
	if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
		$this->markTestSkipped('root can list a directory without read permission');
	}

	if (!function_exists(__NAMESPACE__ . '\\update_resource_cache')) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/poller.php', 'update_resource_cache', __NAMESPACE__);
	}

	$base  = resource_cache_tree();
	$saved = $GLOBALS['config'];

	$GLOBALS['config']['cacti_server_os'] = 'unix';
	$GLOBALS['config']['base_path']       = $base;
	$GLOBALS['config']['scripts_path']    = $base . '/scripts';
	$GLOBALS['config']['resource_path']   = $base . '/resource';

	$GLOBALS['resource_cache_log']    = array();
	$GLOBALS['resource_cache_cached'] = array();

	try {
		update_resource_cache(1);
	} finally {
		$GLOBALS['config'] = $saved;
		chmod($base . '/plugins/locked', 0700);
		exec('rm -rf ' . escapeshellarg($base));
	}

	expect($GLOBALS['resource_cache_cached'])->toContain('good_setup:setup', 'plugins:setup.php')
		->and(implode("\n", $GLOBALS['resource_cache_log']))->toContain("Unable to read the plugin path '$base/plugins/locked'");
});
