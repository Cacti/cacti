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

/*
 * Draws the SNMP community field with the unchanged draw_edit_control() of
 * lib/html_form.php, with the 'type' that the argument names, and prints it.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';

function html_escape($string) {
	return htmlspecialchars((string) $string, ENT_QUOTES, 'UTF-8');
}

function __esc($text) {
	return html_escape($text);
}

$_SESSION = array();

require dirname(__DIR__, 3) . '/lib/html_form.php';

$field = array('method' => 'textbox', 'friendly_name' => "Nom de l'hôte", 'value' => $argv[2], 'max_length' => 100) + ($argv[1] === '' ? array() : array('type' => $argv[1]));

ob_start();
draw_edit_control('snmp_community', $field);
print json_encode(array('html' => ob_get_clean()));
