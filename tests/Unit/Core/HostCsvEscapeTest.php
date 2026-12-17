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

test('host.php passes explicit escape parameter to fputcsv() without PHP 8.4+ deprecation', function () {
	$hostSrc = (string) file_get_contents(dirname(__DIR__, 3) . '/host.php');

	expect($hostSrc)->not->toContain('fputcsv($stdout, $columns);');
	expect($hostSrc)->not->toContain('fputcsv($stdout, $h);');
	expect($hostSrc)->not->toMatch('/fputcsv\([^,]+,[^,)]+\)/');
	expect($hostSrc)->toContain("fputcsv(\$stdout, \$columns, ',', '\"', '');");
	expect($hostSrc)->toContain("fputcsv(\$stdout, \$h, ',', '\"', '');");

	$deprecations = [];
	set_error_handler(function (int $severity, string $message) use (&$deprecations) : bool {
		if ($severity === E_DEPRECATED) {
			$deprecations[] = $message;
		}

		return true;
	});

	$stream = fopen('php://memory', 'r+');

	try {
		fputcsv($stream, ['col1', 'col2'], ',', '"', '');
	} finally {
		fclose($stream);
		restore_error_handler();
	}

	expect($deprecations)->toBe([]);
});

test('host_export() strips SNMP credentials before writing CSV', function () {
	$hostSrc = (string) file_get_contents(dirname(__DIR__, 3) . '/host.php');

	expect($hostSrc)->toContain("\$credentials = ['snmp_community' => true, 'snmp_password' => true, 'snmp_priv_passphrase' => true];");
	expect($hostSrc)->toContain('array_keys(array_diff_key($hosts[0], $credentials))');
	expect($hostSrc)->toContain('$h = array_diff_key($h, $credentials);');
});
