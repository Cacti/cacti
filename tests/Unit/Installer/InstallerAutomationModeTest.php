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

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 3) . '/include/global.php';
require_once dirname(__DIR__, 3) . '/install/functions.php';
require_once dirname(__DIR__, 3) . '/lib/installer.php';

/*
 * Issue #9306: a 0.8.x database has neither the install_automation_mode setting
 * nor the automation_networks table. getAutomationMode() returned null for it,
 * which broke its int return type and stopped the CLI upgrade in setDefaults().
 */
test('automation mode falls back to 0 when the setting and the table are missing (#9306)', function () {
	$installer = (new ReflectionClass(Installer::class))->newInstanceWithoutConstructor();
	// read_config_option() reads the database; the setting is absent there.
	expect(read_config_option('install_automation_mode', true))->toBeNull();
	expect($installer->getAutomationMode())->toBe(0);
});
