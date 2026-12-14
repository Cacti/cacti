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
 * Pre-flight checks report every reason a plugin does not fit this server
 * before any file changes.
 */

use Cacti\Plugin\PluginPreflight;

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 3) . '/include/global.php';
require_once dirname(__DIR__, 3) . '/lib/plugins.php';
require_once dirname(__DIR__, 2) . '/Helpers/PluginServiceHarness.php';

$installed = static fn (string $name) : ?string => ['thold' => '1.8.2', 'monitor' => '2.0'][$name] ?? null;

test('a plugin that fits passes', function () use ($installed) {
	$preflight = new PluginPreflight(['compat' => '>=1.2.0 <9.0', 'requires' => 'thold:>=1.8 monitor', 'php' => '>=8.1', 'extensions' => 'json, pcre'], $installed, '1.3.0', '8.3.0', ['json', 'PCRE']);

	expect($preflight->errors())->toBe([]);
});

test('each failing check is reported', function (array $info, string $message) use ($installed) {
	$errors = (new PluginPreflight($info + ['compat' => '1.0.0'], $installed, '1.3.0', '8.3.0', ['json']))->errors();

	expect(implode("\n", $errors))->toContain($message);
})->with([
	'compat range'        => [['compat' => '>=1.4.0 <1.5'], 'requires Cacti >= 1.4.0, < 1.5, but this is Cacti 1.3.0'],
	'compat empty'        => [['compat' => ''], 'requires Cacti (no version declared)'],
	'missing dependency'  => [['requires' => 'absent'], 'the plugin \'absent\', which is not installed'],
	'dependency range'    => [['requires' => 'thold:>=2.0'], 'requires \'thold\' >= 2.0, but version 1.8.2 is installed'],
	'php floor'           => [['php' => '>=99.0'], 'requires PHP >= 99.0, but this is PHP 8.3.0'],
	'php malformed'       => [['php' => '>=eight'], 'requires PHP >= eight'],
	'extension'           => [['extensions' => 'json ldap'], 'PHP extension \'ldap\''],
]);

test('every problem is listed together', function () use ($installed) {
	$errors = (new PluginPreflight(['compat' => '>=9.0', 'requires' => 'absent', 'php' => '>=99', 'extensions' => 'ldap'], $installed, '1.3.0', '8.3.0', []))->errors();

	expect($errors)->toHaveCount(4);
});

test('the default extension list comes from PHP', function () use ($installed) {
	expect((new PluginPreflight(['compat' => '1.0.0', 'extensions' => 'pcre'], $installed, '1.3.0'))->errors())->toBe([]);
});

test('filesystem checks report free space and write permission', function () {
	$root = sys_get_temp_dir() . '/cacti_preflight_' . bin2hex(random_bytes(4));
	mkdir($root);

	try {
		expect(PluginPreflight::filesystemErrors($root, 100, static fn () => 1000.0))->toBe([])
			->and(PluginPreflight::filesystemErrors($root, 100, static fn () => 150.0))->toBe([__('There is not enough free disk space to stage the plugin.')])
			->and(PluginPreflight::filesystemErrors($root, 100, static fn () => null))->toBe([])
			->and(PluginPreflight::filesystemErrors($root, 100))->toBe([])
			->and(PluginPreflight::filesystemErrors($root . '/missing', 100, static fn () => null))->toBe([__('The plugins directory is not writable by Cacti.')]);
	} finally {
		rmdir($root);
	}
});

test('compatibility text shows the declared range rather than a fixed minimum', function () {
	expect(plugin_compat_requirement('1.3.0'))->toBe('>= 1.3.0')
		->and(plugin_compat_requirement(' >=1.3.0  <1.4.0 '))->toBe('>= 1.3.0, < 1.4.0')
		->and(plugin_compat_requirement('=1.3.1'))->toBe('= 1.3.1')
		->and(plugin_compat_requirement(''))->toBe('(no version declared)');
});

test('plugin_is_compatible reports the declared range', function () {
	$name      = 'compat_fixture_' . bin2hex(random_bytes(4));
	$directory = CACTI_PATH_PLUGINS . '/' . $name;
	mkdir($directory);

	try {
		file_put_contents($directory . '/INFO', "[info]\nname = $name\ncompat = \">=1.0.0 <1.1.0\"\n");

		expect(plugin_is_compatible($name))->toBe(['compat' => false, 'requires' => 'Requires: Cacti >= 1.0.0, < 1.1.0']);

		file_put_contents($directory . '/INFO', "[info]\nname = $name\ncompat = 1.0.0\n");

		expect(plugin_is_compatible($name))->toBe(['compat' => true, 'requires' => 'Requires: Cacti >= 1.0.0']);

		unlink($directory . '/INFO');

		expect(plugin_is_compatible($name))->toBe(['compat' => false, 'requires' => 'Legacy Plugin']);
	} finally {
		@unlink($directory . '/INFO');
		rmdir($directory);
	}
});

test('plugin_valid_dependencies accepts a bare plugin name without a version range', function () {
	$h = new PluginServiceHarness();

	try {
		$h->installed('thold', [], '1.8.2');

		expect(plugin_valid_dependencies('thold'))->toBeTrue()
			->and(plugin_valid_dependencies('thold:>=1.8'))->toBeTrue()
			->and(plugin_valid_dependencies('thold:>=2.0'))->toBeFalse()
			->and(plugin_valid_dependencies('thold  absent'))->toBeFalse()
			->and(plugin_valid_dependencies(''))->toBeTrue();
	} finally {
		$h->close();
	}
});

test('a missing compat key means 1.0.0, as Cacti reads INFO', function () use ($installed) {
	expect((new PluginPreflight(['name' => 'fixture'], $installed, '1.3.0'))->errors())->toBe([]);
});
