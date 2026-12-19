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

/* Runs Installer::installTemplate() for a damaged package, whose details can not
 * be read, and an intact one, and reports the import calls, the result and the
 * PHP diagnostics raised. */

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 3) . '/lib/installer.php';

$config = array('base_path' => '/cacti', 'cacti_server_os' => 'unix');

function __($text, ...$args) { return $args ? vsprintf($text, $args) : $text; }
function cacti_sizeof($array) { return is_array($array) ? count($array) : 0; }
function log_install_always(...$args) {}
function log_install_medium(...$args) {}
function set_install_config_option($name, $value) {}
function repair_automation() {}
function db_fetch_assoc($sql) { return array(array('value' => 'Damaged.xml.gz'), array('value' => 'Intact.xml.gz')); }

function import_package_get_details($file) {
	return basename($file) == 'Intact.xml.gz' ? array('class' => 'device') : array();
}

function import_package($file, $profile, ...$args) {
	$GLOBALS['imports'][] = array(basename($file), $args[7]);

	return basename($file) == 'Intact.xml.gz' ? array('ok') : false;
}

$GLOBALS['imports'] = array();
$diagnostics        = array();

set_error_handler(function ($errno, $message) use (&$diagnostics) {
	$diagnostics[] = $message;

	return true;
});

$installer = (new ReflectionClass(Installer::class))->newInstanceWithoutConstructor();
(new ReflectionProperty(Installer::class, 'defaultAutomation'))->setValue($installer, array());
(new ReflectionProperty(Installer::class, 'profile'))->setValue($installer, 1);

$failure = (new ReflectionMethod(Installer::class, 'installTemplate'))->invoke($installer);

restore_error_handler();

print json_encode(array('failure' => $failure, 'imports' => $GLOBALS['imports'], 'diagnostics' => $diagnostics));
