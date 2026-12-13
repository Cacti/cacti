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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

$root = dirname(__DIR__, 3);

test('the installer checks dependencies before its first side effect', function () use ($root) {
	$source = file_get_contents($root . '/lib/installer.php');
	$body   = substr($source, strpos($source, 'private function install()'));

	expect(strpos($body, 'DependencyPreflight'))->toBeLessThan(strpos($body, '$this->setCSRFSecret()'));
});

test('all installer transports check dependencies before application bootstrap', function () use ($root) {
	foreach (['cli/install_cacti.php', 'cli/upgrade_database.php', 'install/background.php', 'install/install.php', 'install/step_json.php'] as $file) {
		$source    = file_get_contents($root . '/' . $file);
		$preflight = strpos($source, 'preflight.php');
		$bootstrap = strpos($source, $file === 'install/install.php' || $file === 'install/step_json.php' ? 'include/auth.php' : 'include/cli_check.php');
		expect($preflight)->not->toBeFalse()->and($preflight)->toBeLessThan($bootstrap);
	}
});
