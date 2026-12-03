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
 * Loads the real include/global_settings.php and applies the Web Basic Single
 * Logout settings' declared filter the way settings.php does when it saves a
 * textbox, reporting the field definitions and what each value would store.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require __DIR__ . '/UserSettingsGlobalBootstrap.php';

cacti_fixture_source_function($root . '/lib/auth.php', 'auth_basic_logout_url_validate', '');

$toggle = $settings['authentication']['basic_auth_logout'];
$field  = $settings['authentication']['basic_auth_logout_url'];
$names  = array_keys($settings['authentication']);
$saved  = array();

foreach (array(
	'https'      => 'https://idp.example.com/slo',
	'empty'      => '',
	'javascript' => 'javascript:alert(1)',
	'relative'   => '/logout.php',
) as $case => $value) {
	$saved[$case] = filter_var($value, $field['filter'], $field['options']);
}

print json_encode(array(
	'toggle_method' => $toggle['method'],
	'url_method'    => $field['method'],
	'url_callback'  => $field['filter'] === FILTER_CALLBACK,
	'after_mapfile' => array_slice($names, array_search('path_basic_mapfile', $names, true) + 1, 2),
	'saved'         => $saved,
), JSON_THROW_ON_ERROR) . "\n";
