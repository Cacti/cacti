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
 * Runs the unchanged file path validation block of settings.php and reports
 * whether each submitted value would be saved and which errors it raised.
 */

namespace CactiSettingsPathSaveProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['fixture_request'][$name] ?? $default;
}

\cacti_fixture_source_function($root . '/lib/functions.php', 'is_valid_pathname', __NAMESPACE__);

$block = '/^(\t\t\t\t\$continue = true;\n.*?\n\t\t\t\t\}\n)\n\t\t\t\tif \(\$continue\) \{/ms';
$cases = [];

foreach ([
	'valid binary path'    => ['path_rrdtool', '/usr/bin/rrdtool'],
	'empty binary path'    => ['path_rrdtool', ''],
	'shell metacharacters' => ['path_rrdtool', '/usr/bin/rrdtool;id'],
	'command substitution' => ['path_snmpget', '/usr/bin/$(id)'],
	'valid log path'       => ['path_cactilog', '/var/log/cacti/cacti.log'],
	'wrong log extension'  => ['path_cactilog', '/var/log/cacti/cacti.txt'],
] as $case => [$field, $value]) {
	$GLOBALS['fixture_request'] = [$field => $value];
	$_SESSION                   = [];

	$vars = \cacti_fixture_source_block($root . '/settings.php', __NAMESPACE__, $block, ['field_name' => $field, 'errors' => []]);

	$cases[$case] = [
		'saved'  => $vars['continue'],
		'errors' => array_keys($vars['errors']),
		'marked' => isset($_SESSION['sess_error_fields'][$field]),
	];
}

print json_encode($cases, JSON_THROW_ON_ERROR) . "\n";
