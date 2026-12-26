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
require_once dirname(__DIR__, 2) . '/Fixtures/Plugin/InstallDatabase.php';

beforeEach()->saveGlobals(
	'database_total_queries', 'database_log', 'database_last_error', 'affected_rows', 'error_logged'
);

test('failed configuration checks explain install and enable failures without activating hooks (#7968)', function ($operation, $result) {
	$name      = 'cfg_' . bin2hex(random_bytes(5));
	$directory = CACTI_PATH_PLUGINS . '/' . $name;
	mkdir($directory);

	try {
		$db = plugin_install_database($name, hookStatus: 0);
		file_put_contents($directory . '/INFO', "[info]\nname = $name\nversion = 1.0\n");
		file_put_contents($directory . '/setup.php', '<?php function plugin_' . $name . '_version() { return ["longname" => "Configuration fixture", "author" => "Cacti tests", "version" => "1.0"]; } function plugin_' . $name . '_install() {} function plugin_' . $name . '_check_config() { return ' . $result . '; }');

		if ($operation === 'install') {
			expect(api_plugin_install($name))->toBeTrue();
		} else {
			$db->prepare('INSERT INTO plugin_config (directory, status) VALUES (?, 2)')->execute([$name]);
			api_plugin_enable($name);
		}
		expect((int) $db->query('SELECT status FROM plugin_config')->fetchColumn())->toBe(2);
		expect((int) $db->query('SELECT status FROM plugin_hooks')->fetchColumn())->toBe(0);
		expect($_SESSION[SESS_MESSAGES]['plugin_config']['message'])->toContain($name);
		expect($_SESSION[SESS_MESSAGES]['plugin_config']['level'])->toBe($result === 'null' ? MESSAGE_LEVEL_WARN : MESSAGE_LEVEL_ERROR);
	} finally {
		unlink($directory . '/setup.php');
		unlink($directory . '/INFO');
		rmdir($directory);
	}
})->with([
	['install', 'false'],
	['install', 'null'],
	['enable', 'false'],
	['enable', 'null'],
]);
