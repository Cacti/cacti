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
*/

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 3) . '/include/global.php';
require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';

test('plugin lifecycle functions expose $config to legacy setup.php file-level code (#8914)', function (string $lifecycle) {
	$keys  = ['database_hostname', 'database_port', 'database_default', 'database_sessions', 'database_total_queries', 'database_log', 'database_last_error', 'affected_rows', 'error_logged', '_SESSION'];
	$saved = [];

	foreach ($keys as $key) {
		$saved[$key] = [array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null];
	}
	$name      = 'scope_' . bin2hex(random_bytes(5));
	$directory = CACTI_PATH_PLUGINS . '/' . $name;
	mkdir($directory);

	try {
		$db = new FakeMySQLPDO();
		$db->exec('CREATE TABLE user_auth (id INTEGER, username TEXT)');
		$db->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
		$db->exec('CREATE TABLE plugin_config (id INTEGER PRIMARY KEY, directory TEXT, status INTEGER DEFAULT 0)');
		$db->exec('CREATE TABLE plugin_hooks (name TEXT, status INTEGER)');
		$db->exec('CREATE TABLE plugin_realms (plugin TEXT)');
		$db->exec('CREATE TABLE plugin_db_changes (plugin TEXT, `table` TEXT, `column` TEXT, method TEXT)');
		$GLOBALS['database_hostname']      = 'plugin-scope-test';
		$GLOBALS['database_port']          = 0;
		$GLOBALS['database_default']       = 'plugin-scope-test';
		$GLOBALS['database_sessions']      = ['plugin-scope-test:0:plugin-scope-test' => $db];
		$GLOBALS['database_total_queries'] = 0;
		$_SESSION[SESS_MESSAGES]           = [];

		file_put_contents($directory . '/setup.php', '<?php $GLOBALS["' . $name . '_base"] = $config["base_path"] ?? null;' .
			' function plugin_' . $name . '_check_config() { return true; }' .
			' function plugin_' . $name . '_remove_data() { }');

		$lifecycle($name);

		expect($GLOBALS[$name . '_base'])->toBe($GLOBALS['config']['base_path']);
	} finally {
		unset($GLOBALS[$name . '_base']);

		foreach ($saved as $key => [$exists, $value]) {
			if ($exists) {
				$GLOBALS[$key] = $value;
			} else {
				unset($GLOBALS[$key]);
			}
		}
		unlink($directory . '/setup.php');
		rmdir($directory);
	}
})->with(['api_plugin_uninstall', 'api_plugin_check_config', 'api_plugin_remove_data']);
