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

test('the template package list is read once per request', function () {
	$source = file_get_contents(dirname(__DIR__, 3) . '/install/functions.php');
	$start  = strpos($source, 'function install_setup_get_templates()');
	$body   = substr($source, $start, strpos($source, "\n}\n", $start) - $start);

	/*
	 * Every call opened and parsed all of the compressed packages, and the
	 * installer asks for them from getTemplates(), setTemplates() and the
	 * template step on each request.
	 */
	expect($body)->toContain('static $cached = null;')
		->and($body)->toContain('if ($cached !== null) {')
		->and($body)->toContain('$cached = $info;');
});

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

test('opening the installer keeps the Default Device Template the administrator chose', function () {
	/*
	 * Every wizard page and cli/install_cacti.php replaced any template with
	 * Net-SNMP Device, so an upgrade silently changed this setting.
	 */
	$result = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Installer/DefaultTemplateProbe.php');

	expect($result)->toBe(['chosen' => '20', 'empty' => '24', 'deleted' => '24']);
});

test('a damaged or missing template package is listed by name without PHP warnings', function () {
	/*
	 * A package that is not valid XML, or not there, raised simplexml parser
	 * warnings, array offset warnings and a false-to-array deprecation on every
	 * installer page and cli/install_cacti.php run. Its import still fails and
	 * stops the installation.
	 */
	$result = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Installer/TemplateInfoProbe.php');

	expect($result['diagnostics'])->toBe([])
		->and($result['count'])->toBe(30)
		->and($result['damaged'])->toBe(['filename' => 'SNMP_UPS.xml.gz', 'name' => 'SNMP_UPS.xml.gz'])
		->and($result['missing'])->toBe(['filename' => 'Windows_Device.xml.gz', 'name' => 'Windows_Device.xml.gz'])
		->and($result['intact'])->toBe(['name' => 'NetSNMP_Device.xml.gz', 'filename' => 'NetSNMP_Device.xml.gz'])
		->and($result['has_author'])->toBeTrue();
});


test('the import of a damaged template package fails without an undefined class warning', function () {
	/*
	 * import_package_get_details() names no class for a package it can not
	 * read, so installTemplate() read an undefined key before the import
	 * failed. The failure still stops the installation.
	 */
	$result = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Installer/TemplateImportProbe.php');

	expect($result['diagnostics'])->toBe([])
		->and($result['imports'])->toBe([['Damaged.xml.gz', ''], ['Intact.xml.gz', 'device']])
		->and($result['failure'])->toBe('ERROR: Unable to import the template packages: Damaged.xml.gz');
});