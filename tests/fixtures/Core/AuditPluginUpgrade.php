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

namespace AuditPluginUpgrade;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root     = dirname(__DIR__, 3);
$scenario = $argv[1];
$events   = [];

function cacti_log(mixed $string, bool $output = false, string $environ = 'CMDPHP', mixed $level = '') : bool {
	if (str_starts_with($string, 'WARNING: The upgrade function')) {
		$GLOBALS['events'][] = $string;
	}

	return true;
}

function upgrade_standard() : void {
	$GLOBALS['events'][] = 'standard';
}

function upgrade_contract(string $old, string $new) : bool {
	$GLOBALS['events'][] = "contract $old $new";

	return $GLOBALS['scenario'] !== 'upgrade-contract-refused';
}

function upgrade_throws() : void {
	throw new \RuntimeException('broken step');
}

function upgrade_unknown(string $only) : void {
	$GLOBALS['events'][] = 'unexpected';
}

function upgrade_alternate(bool $force) : void {
	$GLOBALS['events'][] = $force ? 'alternate' : 'unexpected';
}

$file = $root . '/cli/audit_database.php';
cacti_fixture_source_functions_in_place($file, __NAMESPACE__);
cacti_fixture_source_block($file, __NAMESPACE__,
	'~(if \(function_exists\(\$ufunc2\)\).*?)(?=\s*if \(file_exists\(\$plugin .*?database_upgrade\.php)~s',
	[
		'ufunc1'  => __NAMESPACE__ . '\\' . match ($scenario) {
			'upgrade-contract', 'upgrade-contract-refused' => 'upgrade_contract',
			'upgrade-throws'                               => 'upgrade_throws',
			'upgrade-unknown'                              => 'upgrade_unknown',
			default                                        => 'upgrade_standard',
		},
		'ufunc2'  => $scenario === 'upgrade-both' ? __NAMESPACE__ . '\\upgrade_alternate' : 'absent_callback',
		'pname'   => 'demo',
		'old'     => '1.0',
		'version' => match ($scenario) {
			'missing-version' => null,
			'array-version'   => ['2.0'],
			'blank-version'   => ' ',
			default           => '2.0',
		},
	]);

print json_encode($events, JSON_THROW_ON_ERROR);
