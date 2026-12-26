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

// A minimal plugin used by the plugin install end-to-end test. The test
// rewrites @VERSION@ to build each release it installs.

/**
 * Returns the plugin's metadata.
 *
 * @return array<string, string> The INFO keys.
 */
function plugin_e2efixture_version() : array {
	return [
		'name'     => 'e2efixture',
		'longname' => 'Plugin install fixture',
		'version'  => '@VERSION@',
		'author'   => 'The Cacti Group',
		'homepage' => 'https://www.cacti.net',
	];
}

/**
 * Installs the plugin; it registers nothing.
 *
 * @return bool True.
 */
function plugin_e2efixture_install() : bool {
	return true;
}

// @UPGRADE@

/**
 * Uninstalls the plugin.
 */
function plugin_e2efixture_uninstall() : void {
}

/**
 * Reports the plugin's configuration as ready.
 *
 * @return bool True.
 */
function plugin_e2efixture_check_config() : bool {
	return true;
}
