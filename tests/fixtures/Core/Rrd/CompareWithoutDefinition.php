<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

namespace CactiFixture\Rrd;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

// Started before the slices load, so the changed-line gate credits the lines this fixture runs to lib/rrd.php.
require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 4) . '/include/global_constants.php';

function rrdtool_function_info_from_ds($id) {
	if ($id === 0) {
		return array();
	}

	return array('step' => 300, 'rra' => array(
		array('cf' => 'AVERAGE', 'steps' => 1, 'xff' => 0.5, 'rows' => 600),
		array('cf' => 'MAX', 'steps' => 1, 'xff' => 0.5, 'rows' => 600)
	));
}

function db_fetch_cell_prepared($sql, $params) {
	return 600;
}

function __($text, ...$args) {
	return vsprintf($text, $args);
}

$warnings = array();

set_error_handler(static function ($level, $message) use (&$warnings) {
	$warnings[] = $message;

	return true;
});

cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/functions.php', 'cacti_sizeof', __NAMESPACE__);
cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrd.php', 'rrdtool_cacti_compare_ds', __NAMESPACE__);
cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrd.php', 'rrdtool_cacti_compare', __NAMESPACE__);

$info    = array('filename' => 'x.rrd', 'step' => 60, 'rra' => array(array('cf' => 'AVERAGE', 'pdp_per_row' => 1, 'xff' => 0.5, 'rows' => 600)));
$unknown = $info;
$verdict = array('unknown' => rrdtool_cacti_compare(0, $unknown), 'warnings' => $warnings);

$diff               = rrdtool_cacti_compare(1, $info);
$verdict['step']    = isset($diff['step']);
$verdict['missing'] = $diff['rra'];

print json_encode($verdict) . "\n";
