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

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);
cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_csv_safe', 'CsvSecurityHardening1231Test');

test('Scenario: cacti_csv_safe() neutralizes leading tab and CR triggers without corrupting plain signed numbers', function () {
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe('=CMD()'))->toBe("'=CMD()");
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe(" =1"))->toBe("' =1");
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe("\n=1"))->toBe("'\n=1");
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe("\tfoo"))->toBe("'\tfoo");
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe("\rfoo"))->toBe("'\rfoo");
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe('-1.234'))->toBe('-1.234');
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe('+5'))->toBe('+5');
	expect(\CsvSecurityHardening1231Test\cacti_csv_safe('plain'))->toBe('plain');
});

test('Scenario: graph_xport.php sanitizes filename and quotes all CSV cells with formula protection', function () use ($root) {
	$src = (string) file_get_contents($root . '/graph_xport.php');

	expect($src)->toContain('function graph_xport_csv_cell(');
	expect($src)->toContain('cacti_csv_safe((string) $value)');
	expect($src)->toContain('graph_xport_csv_cell(__(\'Title\'))');
	expect($src)->toContain('graph_xport_csv_cell(__(\'Date\'))');
	expect($src)->toContain('graph_xport_csv_cell($xport_array[\'meta\'][\'title_cache\'])');
	expect($src)->toContain('graph_xport_csv_cell($row[\'col\' . $i] ?? \'\')');
	expect($src)->toContain('str_replace(array("\r", "\n", \'"\', \'\\\\\'), \'\'');
});

test('Scenario: automation_devices.php fixes $host[$h] typo and quotes all CSV cells with formula protection', function () use ($root) {
	$src = (string) file_get_contents($root . '/automation_devices.php');

	expect($src)->not->toContain("\$host['\$h']");
	expect($src)->toContain("export_data(\$host['hostname'] == '' ? __('Not Detected') : \$host['hostname'])");
	expect($src)->toContain("export_data(\$host['ip'])");
	expect($src)->toContain('cacti_csv_safe((string) $item)');
	expect($src)->toContain('str_replace(array("\r", "\n", \'"\'), array(\' \', \' \', \'""\')');
});

test('Scenario: lib/auth.php, color.php, and install/functions.php pass explicit empty escape to str_getcsv() and skip blank lines', function () use ($root) {
	$authSrc    = (string) file_get_contents($root . '/lib/auth.php');
	$colorSrc   = (string) file_get_contents($root . '/color.php');
	$installSrc = (string) file_get_contents($root . '/install/functions.php');

	expect($authSrc)->not->toMatch('/str_getcsv\(\s*\$r\s*\)/');
	expect($authSrc)->toContain("str_getcsv(\$r, ',', '\"', '')");
	expect($colorSrc)->not->toContain("str_getcsv(\$color_line, ',', '\"', '\\\\')");
	expect($colorSrc)->toContain("str_getcsv(\$color_line, ',', '\"', '')");
	expect($installSrc)->toContain("str_getcsv(\$line, ',', '\"', '')");
});
