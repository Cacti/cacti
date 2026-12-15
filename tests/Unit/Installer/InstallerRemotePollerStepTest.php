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

if (!function_exists('__')) {
	function __(string $text, mixed ...$args) : string {
		return $args ? vsprintf($text, $args) : $text;
	}
}

$GLOBALS['config']['cacti_server_os'] = 'unix';

/*
 * The permission checks run before the installer knows its mode, so the paths a
 * remote poller must keep writable are filed as install time paths. The remote
 * poller page lists only the always writable paths, and so used to show every
 * check passing while the unwritable path kept Next from leaving the page.
 */

function installer_permission_object(int $mode) : Installer {
	$installer = (new ReflectionClass(Installer::class))->newInstanceWithoutConstructor();

	foreach (['mode' => $mode, 'stepCurrent' => Installer::STEP_PERMISSION_CHECK, 'stepNext' => Installer::STEP_BINARY_LOCATIONS, 'stepPrevious' => Installer::STEP_INSTALL_TYPE] as $name => $value) {
		(new ReflectionProperty(Installer::class, $name))->setValue($installer, $value);
	}

	(new ReflectionMethod(Installer::class, 'updateButtons'))->invoke($installer);

	(new ReflectionProperty(Installer::class, 'iconClass'))->setValue($installer, array(
		DB_STATUS_ERROR   => 'fa fa-thumbs-down',
		DB_STATUS_SUCCESS => 'fa fa-thumbs-up',
	));

	(new ReflectionProperty(Installer::class, 'permissions'))->setValue($installer, array(
		'install' => array('/cacti/scripts/' => false),
		'always'  => array('/cacti/log/' => true),
	));

	return $installer;
}

test('the remote poller permission page shows an unwritable install path', function (int $mode, bool $listed) : void {
	$installer = installer_permission_object($mode);
	$html      = $installer->processStepPermissionCheck();
	$sections  = (new ReflectionProperty(Installer::class, 'stepData'))->getValue($installer)['Sections'];
	$button    = (new ReflectionProperty(Installer::class, 'buttonNext'))->getValue($installer);

	expect(substr_count($html, '/cacti/scripts/'))->toBeGreaterThan(0)
		->and($sections['host_access'])->toBe(DB_STATUS_WARNING)
		->and($button->Enabled)->toBeFalse();

	if ($listed) {
		expect($sections['writable_always'])->toBe(DB_STATUS_ERROR)
			->and(isset($sections['writable_install']))->toBeFalse();
	} else {
		expect($sections['writable_install'])->toBe(DB_STATUS_ERROR)
			->and($sections['writable_always'])->toBe(DB_STATUS_SUCCESS);
	}
})->with([
	'remote poller' => [Installer::MODE_POLLER, true],
	'new install'   => [Installer::MODE_INSTALL, false],
]);

test('install log timestamps are shown in the local time zone', function () : void {
	$zone = date_default_timezone_get();
	date_default_timezone_set('America/Detroit');

	try {
		expect(Installer::dateFromMicrotime('1797273305.0147')->format('Y-m-d H:i:s'))->toBe('2026-12-14 13:35:05')
			->and(Installer::dateFromMicrotime('1797273305')->format('Y-m-d H:i:s'))->toBe('2026-12-14 13:35:05');
	} finally {
		date_default_timezone_set($zone);
	}
});
