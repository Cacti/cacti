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
 | Cacti: The Complete RRTool-based Graphing Solution                      |
 +-------------------------------------------------------------------------+
 */

$root = dirname(__DIR__, 3);

test('background installation always releases its lock and propagates failure', function () use ($root) {
	$source = file_get_contents($root . '/install/background.php');

	expect($source)->not->toBeFalse();
	expect($source)->toContain('$installer_process_timeout = 86400;');
	expect($source)->toContain("register_process_start('install', 'master', '0', \$installer_process_timeout)");
	expect($source)->not->toContain("register_process_start('install', 'master', '0', 600)");
	expect($source)->toContain('$registered_process = false;');
	expect($source)->toContain('$registered_process = true;');
	expect($source)->toMatch('/try\s*\{.*Installer::beginInstall\(\$params\[0\]\).*\}\s*finally\s*\{/s');
	expect($source)->toContain("unregister_process('install', 'master', 0);");
	expect($source)->toContain("set_config_option('installer_running', '');");
	expect($source)->toContain('exit($completed ? 0 : 1);');
});

require_once $root . '/tests/Helpers/CactiStubs.php';
require_once $root . '/include/global_constants.php';
require_once $root . '/lib/functions.php';
require_once $root . '/install/functions.php';
require_once $root . '/lib/installer.php';

test('the background installer names no runtime and that is not an error', function () {
	$installer = (new ReflectionClass(Installer::class))->newInstanceWithoutConstructor();

	$installer->setRuntime();
	$errors = (new ReflectionProperty(Installer::class, 'errors'))->getValue($installer);

	expect($errors)->toBeEmpty();

	$installer->setRuntime('Bogus');

	expect((new ReflectionProperty(Installer::class, 'errors'))->getValue($installer))->toHaveKey('');
});

test('install timestamps are reported in the server time zone', function () {
	$zone = date_default_timezone_get();

	date_default_timezone_set('America/New_York');

	try {
		$date = Installer::dateFromMicrotime('1797274157.3614');

		expect($date->format('Y-m-d H:i:s'))->toBe('2026-12-14 13:49:17')
			->and(Installer::dateFromMicrotime('1797274157')->format('H:i:s'))->toBe('13:49:17')
			->and(Installer::dateFromMicrotime('not a time')->getTimestamp())->toBeGreaterThanOrEqual(time() - 5);
	} finally {
		date_default_timezone_set($zone);
	}
});
