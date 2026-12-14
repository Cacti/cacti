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

/*
 * When an upgrade completes, api_plugin_uninstall_integrated() forgets the
 * registration of every plugin core has absorbed.  A copy of the old plugin
 * may still sit in the plugins directory, and its uninstall function drops
 * the tables core now owns, so it must never be loaded or called.
 *
 * The call runs in a child process against database stubs so the stubs do not
 * leak into the rest of the suite.
 */

test('integrated plugins are forgotten without running their own uninstall', function () {
	$root = sys_get_temp_dir() . '/cacti_ipu_' . getmypid() . '_' . uniqid();
	mkdir($root . '/plugins/probe', 0755, true);
	file_put_contents($root . '/poller.php', '<?php');

	$marker = $root . '/uninstalled';

	file_put_contents($root . '/plugins/probe/setup.php', '<?php
function plugin_probe_uninstall() {
	file_put_contents(' . var_export($marker, true) . ', "dropped");
}
');

	$stub = <<<'PHP'
<?php
define('CACTI_PATH_BASE', $argv[2]);
define('CACTI_PATH_PLUGINS', $argv[2] . '/plugins');
define('CACTI_PATH_LIBRARY', $argv[2]);

$GLOBALS['plugins_integrated'] = ['probe'];
$GLOBALS['statements']         = [];

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = 0) {
}

function cacti_sizeof($array) {
	return is_countable($array) ? count($array) : 0;
}

function get_username($user = 0) {
	return 'admin';
}

function read_config_option($name, $force = false) {
	return 300;
}

function array_rekey($array, $key, $value) {
	return [];
}

function db_fetch_cell_prepared($sql, $params = [], $col = '', $log = true) {
	return 0;
}

function db_fetch_assoc($sql, $log = true) {
	$GLOBALS['statements'][] = 'replicate: ' . (str_contains($sql, 'FROM poller') ? 'poller' : $sql);

	return [];
}

function db_execute_prepared($sql, $params = [], $log = true) {
	$GLOBALS['statements'][] = preg_replace('/\s+/', ' ', $sql) . ' [' . implode(',', $params) . ']';

	return true;
}

require $argv[1];

api_plugin_uninstall_integrated();

print json_encode($GLOBALS['statements']);
PHP;

	$script = tempnam(sys_get_temp_dir(), 'cacti_ipu_');
	file_put_contents($script, $stub);

	$cmd = escapeshellarg(PHP_BINARY) . ' ' .
		escapeshellarg($script) . ' ' .
		escapeshellarg(dirname(__DIR__, 3) . '/lib/plugins.php') . ' ' .
		escapeshellarg($root) . ' 2>&1';

	$output = [];
	$status = 0;
	exec($cmd, $output, $status);

	$uninstalled = is_file($marker);

	unlink($script);

	if ($uninstalled) {
		unlink($marker);
	}

	unlink($root . '/plugins/probe/setup.php');
	unlink($root . '/poller.php');
	rmdir($root . '/plugins/probe');
	rmdir($root . '/plugins');
	rmdir($root);

	expect($status)->toBe(0, 'forgetting integrated plugins must not error: ' . implode("\n", $output));
	expect($uninstalled)->toBeFalse();

	expect(json_decode(implode("\n", $output), true))->toBe([
		'DELETE FROM plugin_config WHERE directory = ? [probe]',
		'DELETE FROM plugin_db_changes WHERE plugin = ? [probe]',
		'replicate: poller',
	]);
});
