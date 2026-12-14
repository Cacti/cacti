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

/* Runs the installer's default Device Template selection against fake settings
 * and host templates: 20 is a template the administrator picked, 24 is Net-SNMP. */

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 3) . '/lib/installer.php';

$config   = array('cacti_server_os' => 'unix');
$settings = array();

function read_config_option($name, $force = false) { return $GLOBALS['settings'][$name] ?? ''; }
function set_install_config_option($name, $value) { $GLOBALS['settings'][$name] = $value; }
function set_default_action($name, $value) {}
function log_install_always(...$args) {}
function log_install_debug(...$args) {}

function db_fetch_cell_prepared($sql, $params = array()) {
	$ids    = array(20, 24);
	$hashes = array('07d3fe6a52915f99e642d22e27d967a4' => 24);

	if (strpos($sql, 'hash') !== false) {
		return $hashes[$params[0]] ?? false;
	}

	return in_array((int) $params[0], $ids, true) ? $params[0] : false;
}

$installer = (new ReflectionClass(Installer::class))->newInstanceWithoutConstructor();
(new ReflectionProperty(Installer::class, 'defaultAutomation'))->setValue($installer, array(
	array('name' => 'Net-SNMP Device', 'hash' => '07d3fe6a52915f99e642d22e27d967a4', 'sysDescrMatch' => 'Linux'),
	array('name' => 'Windows Device', 'hash' => '5b8300be607dce4f030b026a381b91cd', 'sysDescrMatch' => 'Windows'),
));

$get = new ReflectionMethod(Installer::class, 'getDefaultTemplate');
$set = new ReflectionMethod(Installer::class, 'setDefaultTemplate');

$result = array();

foreach (array('chosen' => '20', 'empty' => '', 'deleted' => '999') as $case => $value) {
	$settings = array('default_template' => $value);

	/* what Installer::setDefaults() does on every wizard page */
	$set->invoke($installer, $get->invoke($installer));

	$result[$case] = (string) $settings['default_template'];
}

print json_encode($result);
