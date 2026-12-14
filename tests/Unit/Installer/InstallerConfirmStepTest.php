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

/*
 * The confirm page goes on to the install itself. An upgrade from a version that
 * ran cmd.php from cron is told there to change the crontab entry.
 */

function installer_confirm_object(string $old_version, int $mode) : Installer {
	$installer = (new ReflectionClass(Installer::class))->newInstanceWithoutConstructor();

	foreach (['old_cacti_version' => $old_version, 'mode' => $mode, 'stepCurrent' => Installer::STEP_INSTALL_CONFIRM, 'stepNext' => Installer::STEP_INSTALL_OLDVERSION, 'stepPrevious' => Installer::STEP_CHECK_TABLES] as $name => $value) {
		(new ReflectionProperty(Installer::class, $name))->setValue($installer, $value);
	}

	(new ReflectionMethod(Installer::class, 'updateButtons'))->invoke($installer);

	return $installer;
}

test('the confirm page leads to the install step', function (string $old_version, int $mode, string $label) : void {
	$installer = installer_confirm_object($old_version, $mode);
	$button    = (new ReflectionProperty(Installer::class, 'buttonNext'))->getValue($installer);

	expect((new ReflectionProperty(Installer::class, 'stepNext'))->getValue($installer))->toBe(Installer::STEP_INSTALL)
		->and($button->Step)->toBe(Installer::STEP_INSTALL)
		->and($button->Text)->toBe($label);
})->with([
	'new install'         => ['new_install', Installer::MODE_INSTALL, 'Next'],
	'upgrade'             => ['1.2.20', Installer::MODE_UPGRADE, 'Upgrade'],
	'upgrade from 0.8.5a' => ['0.8.5a', Installer::MODE_UPGRADE, 'Upgrade'],
	'downgrade'           => ['1.2.20', Installer::MODE_DOWNGRADE, 'Downgrade'],
]);

test('only an upgrade from 0.8.5a or earlier gets the crontab notice', function (string $old_version, bool $notice) : void {
	$installer = installer_confirm_object($old_version, Installer::MODE_UPGRADE);
	$html      = (new ReflectionMethod(Installer::class, 'showCrontabNotice'))->invoke($installer);

	expect(str_contains($html, 'change the crontab entry of Cacti to run poller.php instead of cmd.php'))->toBe($notice);
})->with([
	'0.8.4'  => ['0.8.4', true],
	'0.8.5a' => ['0.8.5a', true],
	'0.8.6'  => ['0.8.6', false],
	'1.2.20' => ['1.2.20', false],
]);
