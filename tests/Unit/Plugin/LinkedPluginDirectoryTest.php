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
 * The disabled plugin check needs to know which plugin a script belongs to. A
 * plugin directory can be a symlink, and then the script that runs lies outside
 * the plugins directory. These tests use real directories and links.
 */

/**
 * @param array<string, string> $links    Link targets by path, both below the test directory.
 * @param list<string>          $enabled  The enabled plugins.
 * @param array<string, string> $expected The expected plugin by script.
 * @param array<string, bool>   $options  Restrictions the fixture applies.
 */
function linked_plugin_check(array $links, array $enabled, array $expected, array $options = []) : void {
	$root = (string) realpath(sys_get_temp_dir()) . '/cacti-linked-plugin-' . bin2hex(random_bytes(6));

	foreach (['cacti', 'cacti/install', 'cacti/plugins/plain', 'opt/suite', 'opt/suite/inner', 'opt/monitor', 'opt/monitor-old'] as $directory) {
		mkdir($root . '/' . $directory, 0755, true);
		touch($root . '/' . $directory . '/index.php');
	}

	touch($root . '/cacti/install/install.php');
	symlink($root . '/cacti', $root . '/web');

	foreach ($links as $link => $target) {
		symlink($root . '/' . $target, $root . '/' . $link);
	}

	$case    = $options + ['root' => $root, 'enabled' => $enabled, 'scripts' => array_keys($expected)];
	$command = [PHP_BINARY, dirname(__DIR__, 3) . '/tests/fixtures/Core/LinkedPluginLookup.php', base64_encode(json_encode($case, JSON_THROW_ON_ERROR))];
	$process = proc_open($command, [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);

	try {
		$output = (string) stream_get_contents($pipes[1]);
		$errors = (string) stream_get_contents($pipes[2]);

		expect(proc_close($process))->toBe(0, $output . $errors)
			->and(json_decode($output, true))->toBe(['found' => $expected, 'warnings' => []]);
	} finally {
		chmod($root . '/cacti/plugins', 0755);

		$entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

		foreach ($entries as $entry) {
			$entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
		}

		rmdir($root);
	}
}

test('a plugin whose directory is a symlink is found by its real path', function () : void {
	linked_plugin_check(['cacti/plugins/monitor' => 'opt/monitor'], ['monitor'], [
		'opt/monitor/index.php'           => 'monitor',
		'opt/monitor-old/index.php'       => '',
		'cacti/plugins/monitor/index.php' => 'monitor',
		'cacti/plugins/plain/index.php'   => 'plain',
		'cacti/install/index.php'         => '',
		'cacti/index.php'                 => '',
	]);
});

test('a plugin nested in the directory of another plugin is told apart from it', function (array $enabled) : void {
	linked_plugin_check(['cacti/plugins/a_suite' => 'opt/suite', 'cacti/plugins/inner' => 'opt/suite/inner'], $enabled, [
		'opt/suite/inner/index.php'     => 'inner',
		'opt/suite/index.php'           => 'a_suite',
		'web/plugins/inner/index.php'   => 'inner',
		'web/plugins/a_suite/index.php' => 'a_suite',
	]);
})->with([
	'outer plugin enabled' => [['a_suite']],
	'inner plugin enabled' => [['inner']],
]);

test('the plugin in the script path is used when two plugins share a directory', function () : void {
	linked_plugin_check(['cacti/plugins/a_old' => 'opt/monitor', 'cacti/plugins/monitor' => 'opt/monitor', 'cacti/plugins/z_old' => 'opt/monitor'], ['monitor'], [
		'cacti/plugins/a_old/index.php'   => 'a_old',
		'cacti/plugins/monitor/index.php' => 'monitor',
		'web/plugins/a_old/index.php'     => 'a_old',
		'web/plugins/monitor/index.php'   => 'monitor',
		'web/plugins/z_old/index.php'     => 'z_old',
	]);
});

test('a real path shared by two plugins belongs to the enabled one', function (array $enabled, string $expected) : void {
	linked_plugin_check(['cacti/plugins/a_old' => 'opt/monitor', 'cacti/plugins/monitor' => 'opt/monitor', 'cacti/plugins/z_old' => 'opt/monitor'], $enabled, [
		'opt/monitor/index.php' => $expected,
	]);
})->with([
	'first enabled'  => [['a_old'], 'a_old'],
	'second enabled' => [['monitor'], 'monitor'],
	'last enabled'   => [['z_old'], 'z_old'],
	'none enabled'   => [[], 'z_old'],
]);

test('a link to a directory that holds Cacti is not a plugin of its pages', function (string $target) : void {
	linked_plugin_check(['cacti/plugins/a_link' => $target, 'cacti/plugins/monitor' => 'opt/monitor'], ['monitor'], [
		'cacti/index.php'               => '',
		'cacti/install/index.php'       => '',
		'web/install/index.php'         => '',
		'opt/monitor/index.php'         => 'monitor',
		'web/plugins/monitor/index.php' => 'monitor',
	]);
})->with([
	'Cacti directory'  => ['cacti'],
	'parent directory' => ['.'],
]);

test('a link to the install directory leaves its pages core pages', function () : void {
	linked_plugin_check(['cacti/plugins/a_link' => 'cacti/install'], [], [
		'cacti/install/install.php'        => '',
		'web/install/install.php'          => '',
		'cacti/plugins/a_link/install.php' => 'a_link',
	]);
});

test('a plugin link outside open_basedir raises no warning', function () : void {
	linked_plugin_check(['cacti/plugins/a_suite' => 'opt/suite', 'cacti/plugins/monitor' => 'opt/monitor'], ['monitor'], [
		'cacti/install/index.php' => '',
		'opt/monitor/index.php'   => 'monitor',
	], ['open_basedir' => true]);
});

test('a script outside Cacti matches no enabled plugin when the plugins cannot be listed', function () : void {
	linked_plugin_check(['cacti/plugins/monitor' => 'opt/monitor'], ['monitor'], [
		'opt/monitor/index.php'         => '/',
		'web/plugins/monitor/index.php' => 'monitor',
		'cacti/install/index.php'       => '',
		'cacti/index.php'               => '',
	], ['unlisted' => true]);
});
