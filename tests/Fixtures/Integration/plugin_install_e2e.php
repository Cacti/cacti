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
 * End-to-end check of the plugin service in an installed Cacti.
 *
 * Builds release tarballs of a fixture plugin in GitHub's layout, stores them
 * as downloaded releases, then loads, installs, upgrades and restores the
 * plugin through the same calls the Plugins page and cli/plugin_manage.php
 * make. Run it as the web server user against a disposable installation; see
 * tests/Integration/plugin_install_e2e.sh.
 */

use Cacti\Plugin\PluginArchive;

$root = dirname(__DIR__, 3);

require $root . '/include/cli_check.php';
require_once CACTI_PATH_LIBRARY . '/plugins.php';

$plugin  = 'e2efixture';
$target  = CACTI_PATH_PLUGINS . '/' . $plugin;
$failed  = 0;

/**
 * Records one check.
 *
 * @param bool   $passed Whether the check held.
 * @param string $label  What was checked.
 */
function e2e_check(bool $passed, string $label) : void {
	global $failed;

	print ($passed ? 'PASS ' : 'FAIL ') . $label . PHP_EOL;

	if (!$passed) {
		$failed++;
	}
}

/**
 * Builds a GitHub-style release tarball of the fixture plugin.
 *
 * @param string                $version The release version.
 * @param array<string, string> $extra   Extra files, relative path => contents.
 * @param string                $name    The plugin name written to INFO.
 * @param string                $upgrade The upgrade step source put in setup.php.
 *
 * @return string The tar.gz bytes.
 */
function e2e_release(string $version, array $extra = [], string $name = 'e2efixture', string $upgrade = '') : string {
	$work = sys_get_temp_dir() . '/e2e_release_' . bin2hex(random_bytes(4));
	$top  = $work . '/Cacti-plugin_e2efixture-' . substr(md5($version), 0, 7);

	mkdir($top, 0755, true);

	foreach (['INFO', 'setup.php'] as $file) {
		file_put_contents($top . '/' . $file, str_replace(['@VERSION@', 'name = e2efixture', '// @UPGRADE@'], [$version, 'name = ' . $name, $upgrade], (string) file_get_contents(__DIR__ . '/plugin_install/' . $file)));
	}

	foreach ($extra as $path => $contents) {
		file_put_contents($top . '/' . $path, $contents);
	}

	$archive = PluginArchive::build($work);

	exec('rm -rf ' . escapeshellarg($work));

	return $archive;
}

/**
 * Stores a release as plugin_fetch_latest_plugins() would.
 *
 * @param string $tag     The tag or branch.
 * @param string $archive The tar.gz bytes.
 * @param int    $branch  1 when the archive is a branch rather than a release.
 */
function e2e_publish(string $tag, string $archive, int $branch = 0) : void {
	db_execute_prepared('REPLACE INTO plugin_available
		(plugin, description, author, webpage, tag_name, compat, requires, published_at, body, info, readme, changelog, archive, is_branch)
		VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?, ?)',
		['e2efixture', 'Plugin install fixture', 'The Cacti Group', '', $tag, '1.3.0', '', '', '', '', '', base64_encode($archive), $branch]);
}

/**
 * Returns the plugin's recorded status.
 *
 * @return int The plugin_config status, or -99 when there is no row.
 */
function e2e_status() : int {
	$status = db_fetch_cell_prepared('SELECT status FROM plugin_config WHERE directory = ?', ['e2efixture']);

	return $status === false || $status === null ? -99 : (int) $status;
}

// Start clean.
db_execute('DROP TABLE IF EXISTS plugin_e2efixture_marker');
db_execute_prepared('DELETE FROM settings WHERE name = ?', ['plugin_upgrade_pending_' . $plugin]);
db_execute_prepared('DELETE FROM plugin_available WHERE plugin = ?', [$plugin]);
db_execute_prepared('DELETE FROM plugin_archive WHERE plugin = ?', [$plugin]);
db_execute_prepared('DELETE FROM plugin_config WHERE directory = ?', [$plugin]);
exec('rm -rf ' . escapeshellarg($target));

// 1. Load release 1.0 and install it with the command line tool.
e2e_publish('v1.0', e2e_release('1.0'));

$result = plugin_installer()->load($plugin, 'v1.0');
e2e_check($result->ok, 'load v1.0: ' . $result->message);
e2e_check(str_contains((string) @file_get_contents($target . '/INFO'), 'version = 1.0'), 'v1.0 files are in place');
e2e_check(glob(CACTI_PATH_PLUGINS . '/.staging/' . $plugin . '-*') === [], 'no staging copy is left');

exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(CACTI_PATH_CLI . '/plugin_manage.php') . ' --plugin=' . $plugin . ' --install --enable 2>&1', $output, $code);
e2e_check($code === 0 && e2e_status() === 1, 'cli/plugin_manage.php installs and enables v1.0: ' . implode(' ', $output));

file_put_contents($target . '/config.php', '<?php // local settings');

// 2. Load release 2.0 over it. The current copy is archived first and local files stay.
$upgrade_step = 'function plugin_e2efixture_upgrade(string $old_version, string $new_version) : bool { db_execute("CREATE TABLE IF NOT EXISTS plugin_e2efixture_marker (id int)"); db_execute_prepared("INSERT INTO plugin_e2efixture_marker VALUES (?)", [1]); return $old_version === "1.0" && $new_version === "2.0"; }';
e2e_publish('v2.0', e2e_release('2.0', ['new.php' => '<?php'], 'e2efixture', $upgrade_step));

$result = plugin_installer()->load($plugin, 'v2.0');
e2e_check($result->ok && $result->fromVersion === '1.0' && $result->toVersion === '2.0', 'load v2.0 over v1.0: ' . $result->message);
e2e_check(str_contains((string) @file_get_contents($target . '/INFO'), 'version = 2.0') && is_file($target . '/new.php'), 'v2.0 files are in place');
e2e_check(is_file($target . '/config.php'), 'the local config.php is kept');
e2e_check(e2e_status() === 3, 'the plugin is awaiting upgrade');

$archive_id = (int) db_fetch_cell_prepared('SELECT MAX(id) FROM plugin_archive WHERE plugin = ?', [$plugin]);
e2e_check($archive_id > 0, 'the v1.0 copy was archived automatically');

// The upgrade runs in its own process, as the Upgrade action's request does.
$output = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(CACTI_PATH_CLI . '/plugin_manage.php') . ' --plugin=' . $plugin . ' --upgrade 2>&1', $output, $code);
e2e_check($code === 0 && e2e_status() === 1 && db_fetch_cell_prepared('SELECT version FROM plugin_config WHERE directory = ?', [$plugin]) === '2.0', 'cli/plugin_manage.php --upgrade runs the upgrade step: ' . implode(' ', $output));
e2e_check((int) db_fetch_cell('SELECT COUNT(*) FROM plugin_e2efixture_marker') === 1, 'the upgrade step ran once with the old and new versions');

// 2a. A release whose upgrade step fails is rolled back to 2.0.
e2e_publish('v3.0', e2e_release('3.0', [], 'e2efixture', 'function plugin_e2efixture_upgrade(string $old_version, string $new_version) : bool { throw new RuntimeException("fixture upgrade failure"); }'));
$result = plugin_installer()->load($plugin, 'v3.0');
$output = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(CACTI_PATH_CLI . '/plugin_manage.php') . ' --plugin=' . $plugin . ' --upgrade 2>&1', $output, $code);
e2e_check($result->ok && $code === 1 && str_contains(implode(' ', $output), "failed at step 'hook'"), 'a failing upgrade step is reported: ' . implode(' ', $output));
// The step threw after the plugin's code ran, so its database work cannot be
// ruled out: the files and version go back to 2.0 and the plugin stays off.
e2e_check(str_contains((string) file_get_contents($target . '/INFO'), 'version = 2.0') && e2e_status() === 7 && db_fetch_cell_prepared('SELECT version FROM plugin_config WHERE directory = ?', [$plugin]) === '2.0', 'the failed upgrade restored the 2.0 files and version and left the plugin disabled');

$output = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(CACTI_PATH_CLI . '/plugin_manage.php') . ' --plugin=' . $plugin . ' --enable 2>&1', $output, $code);
e2e_check(e2e_status() === 1, 'an administrator re-enables the plugin: ' . implode(' ', $output));

// 2b. An older release needs the downgrade confirmed.
e2e_publish('v1.5', e2e_release('1.5'));
$result = plugin_installer()->load($plugin, 'v1.5');
e2e_check(!$result->ok && str_contains($result->message, 'Confirm the downgrade'), 'a downgrade is refused until confirmed');

// 3. Rejected archives leave v2.0 in place.
$header    = str_pad('Cacti-plugin_e2efixture-bad/../../escape.php', 100, "\0") . sprintf("%07o\0%07o\0%07o\0%011o\0%011o\0", 0644, 0, 0, 5, 0) . '        0' . str_repeat("\0", 100) . "ustar\00000" . str_repeat("\0", 247);
$header    = substr_replace($header, sprintf("%06o\0 ", array_sum(array_map('ord', str_split($header)))), 148, 8);
$traversal = gzencode($header . str_pad('<?php', 512, "\0") . str_repeat("\0", 1024));
e2e_publish('v-bad', (string) $traversal);
$result = plugin_installer()->load($plugin, 'v-bad');
e2e_check(!$result->ok && str_contains($result->message, 'outside the plugin directory') && is_file($target . '/new.php') && !file_exists(CACTI_PATH_BASE . '/escape.php'), 'an archive entry that climbs out of the plugin is refused: ' . $result->message);

e2e_publish('v-wrong', e2e_release('3.0', [], 'otherplugin'));
$result = plugin_installer()->load($plugin, 'v-wrong');
e2e_check(!$result->ok && str_contains((string) file_get_contents($target . '/INFO'), 'version = 2.0'), 'an archive for another plugin is refused: ' . $result->message);

set_config_option('github_allow_unsafe', '');
e2e_publish('main', e2e_release('2.1'), 1);
$result = plugin_installer()->load($plugin, 'main');
e2e_check(!$result->ok && str_contains($result->message, 'Unsafe Plugin Installs'), 'a default branch is refused while unsafe installs are off');
$result = plugin_installer()->load($plugin, 'MAIN');
e2e_check(!$result->ok && str_contains((string) file_get_contents($target . '/INFO'), 'version = 2.0'), 'a case variant of the branch name is refused: ' . $result->message);

// 4. Restore the automatic archive of v1.0, then finish the move back to 1.0.
$result = plugin_installer()->restore($plugin, $archive_id);
e2e_check($result->ok && str_contains((string) file_get_contents($target . '/INFO'), 'version = 1.0') && e2e_status() === 3, 'restore puts v1.0 back and awaits upgrade: ' . $result->message);

$output = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(CACTI_PATH_CLI . '/plugin_manage.php') . ' --plugin=' . $plugin . ' --upgrade 2>&1', $output, $code);
// 1.0 has no upgrade step, only check_config, so it keeps its own version
// bookkeeping as plugins on the older contract do.
e2e_check($code === 0 && e2e_status() === 1, 'the move back to 1.0 runs check_config and re-enables the plugin: ' . implode(' ', $output));

db_execute_prepared('UPDATE plugin_archive SET dir_md5sum = ? WHERE id = ?', [str_repeat('0', 32), $archive_id]);
$result = plugin_installer()->restore($plugin, $archive_id);
e2e_check(!$result->ok && str_contains($result->message, 'checksum'), 'a restore with a wrong checksum is refused');

// 5. A second operation is refused while the plugin is locked.
$lock = plugin_operation_lock($plugin);
e2e_check($lock !== false && $lock->acquire(), 'the plugin lock can be taken');
$result = plugin_installer()->archive($plugin, 'while locked');
e2e_check(!$result->ok && str_contains($result->message, 'in progress'), 'archive is refused while the plugin is locked');
$lock->release();

// Clean up.
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(CACTI_PATH_CLI . '/plugin_manage.php') . ' --plugin=' . $plugin . ' --uninstall 2>&1');
db_execute_prepared('DELETE FROM plugin_available WHERE plugin = ?', [$plugin]);
db_execute_prepared('DELETE FROM plugin_archive WHERE plugin = ?', [$plugin]);
db_execute('DROP TABLE IF EXISTS plugin_e2efixture_marker');
exec('rm -rf ' . escapeshellarg($target));

print ($failed === 0 ? 'ALL PASSED' : "$failed FAILED") . PHP_EOL;

exit($failed === 0 ? 0 : 1);
