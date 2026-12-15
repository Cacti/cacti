<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 +-------------------------------------------------------------------------+
 */


require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 3) . '/include/global_constants.php';
require_once dirname(__DIR__, 3) . '/lib/functions.php';
require_once dirname(__DIR__, 3) . '/install/functions.php';
require_once dirname(__DIR__, 3) . '/lib/installer.php';

if (!defined('CACTI_VERSION')) {
	define('CACTI_VERSION', '1.2.32');
}

test('upgrade steps below the running release are recorded so a failed upgrade resumes', function () {
	expect(Installer::shouldStampUpgradeVersion('1.2.30', '1.2.31'))->toBeTrue()
		->and(Installer::shouldStampUpgradeVersion('1.2.31', '1.2.31'))->toBeFalse();
});

test('the running release is never recorded before the install has finished', function () {
	/*
	 * A database that reads as CACTI_VERSION makes getMode() return MODE_NONE,
	 * so an upgrade that failed in templates or in the final schema check could
	 * not be run again.
	 */
	expect(Installer::shouldStampUpgradeVersion('1.2.31', CACTI_VERSION))->toBeFalse()
		->and(Installer::shouldStampUpgradeVersion('1.2.31', '9.9.9'))->toBeFalse();
});

test('upgradeDatabase leaves the final version to install()', function () {
	$source = file_get_contents(dirname(__DIR__, 3) . '/lib/installer.php');
	$start  = strpos($source, 'private function upgradeDatabase()');
	$body   = substr($source, $start, strpos($source, 'private function checkDatabaseUpgrade', $start) - $start);

	expect(substr_count($body, 'UPDATE version SET cacti'))->toBe(1)
		->and($body)->toContain('Installer::shouldStampUpgradeVersion(');
});

test('an installed database cannot be installed over, only upgraded or downgraded', function () {
	/*
	 * cli/install_cacti.php --mode=1 on a 1.2.30 database ran the new install
	 * without the upgrade steps and re-created the default device, automation
	 * network and RSA keys of the existing installation.
	 */
	expect(Installer::isModeAllowed('1.2.30', Installer::MODE_UPGRADE))->toBeTrue()
		->and(Installer::isModeAllowed('1.2.30', Installer::MODE_INSTALL))->toBeFalse()
		->and(Installer::isModeAllowed('1.2.30', Installer::MODE_POLLER))->toBeFalse()
		->and(Installer::isModeAllowed('9.9.9', Installer::MODE_DOWNGRADE))->toBeTrue()
		->and(Installer::isModeAllowed('9.9.9', Installer::MODE_UPGRADE))->toBeFalse()
		->and(Installer::isModeAllowed(CACTI_VERSION, Installer::MODE_INSTALL))->toBeFalse()
		->and(Installer::isModeAllowed('new_install', Installer::MODE_INSTALL))->toBeTrue()
		->and(Installer::isModeAllowed('new_install', Installer::MODE_POLLER))->toBeTrue()
		->and(Installer::isModeAllowed('new_install', Installer::MODE_UPGRADE))->toBeFalse();
});

test('setMode() refuses to install over an existing database', function () {
	$GLOBALS['config']['is_web'] = $GLOBALS['config']['is_web'] ?? false;

	$installer = (new ReflectionClass(Installer::class))->newInstanceWithoutConstructor();

	(new ReflectionProperty(Installer::class, 'old_cacti_version'))->setValue($installer, '1.2.30');
	(new ReflectionMethod(Installer::class, 'setMode'))->invoke($installer, Installer::MODE_INSTALL);

	expect((new ReflectionProperty(Installer::class, 'errors'))->getValue($installer))->toHaveKey('mode')
		->and((new ReflectionProperty(Installer::class, 'mode'))->getValue($installer))->toBeNull();
});