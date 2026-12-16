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

require __DIR__ . '/FunctionHarness.php';

function rrdtool_function_info_from_ds(int $id) : array {
	if ($id === 0) {
		return [];
	}

	return ['step' => 300, 'rra' => [
		['cf' => 'AVERAGE', 'steps' => 1, 'xff' => 0.5, 'rows' => 600],
		['cf' => 'AVERAGE', 'steps' => 6, 'xff' => 0.5, 'rows' => 700],
		['cf' => 'MAX', 'steps' => 1, 'xff' => 0.5, 'rows' => 600]
	]];
}

function __(string $text, mixed ...$args) : string {
	return vsprintf($text, $args);
}

load_rrd_functions('rrdtool_cacti_compare_ds', 'rrdtool_compare_definitions', 'rrdtool_cacti_compare');

$warnings = [];

set_error_handler(static function (int $level, string $message) use (&$warnings) : bool {
	$warnings[] = $message;

	return true;
});

$file    = ['filename' => 'x.rrd', 'step' => 300, 'rra' => [['cf' => 'AVERAGE', 'pdp_per_row' => 1, 'xff' => 0.5, 'rows' => 600]]];
$unknown = $file;
$compare = $file;

$verdict = [
	'unknown'  => rrdtool_cacti_compare(0, $unknown),
	'warnings' => $warnings,
	'missing'  => array_column(rrdtool_cacti_compare(1, $compare)['rra'] ?? [], 'error')
];

$step            = ['step' => 60] + $file;
$verdict['step'] = isset(rrdtool_cacti_compare(1, $step)['step']);

finish($verdict);
