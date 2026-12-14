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

/* Test plugin for the HTTP tests of the plugin request helpers. Each page the
 * plugin serves is registered in a realm, as include/auth.php requires. */

function plugin_reqprobe_install() {
	api_plugin_register_realm('reqprobe', 'reqprobe.php', 'Request Probe View', false);
	api_plugin_register_realm('reqprobe', 'reqprobe_manage.php', 'Request Probe Manage', false);
}

function plugin_reqprobe_uninstall() {
}

function plugin_reqprobe_check_config() {
	return true;
}

function plugin_reqprobe_version() {
	return array(
		'name'     => 'reqprobe',
		'version'  => '1.0',
		'longname' => 'Plugin request helper probe',
		'author'   => 'Cacti tests',
		'homepage' => 'https://www.cacti.net',
		'compat'   => '1.2.32'
	);
}
