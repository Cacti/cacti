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

test('lib/ldap.php uses URI ldap_connect() instead of deprecated 2-arg form', function () {
	$ldapSrc = (string) file_get_contents(dirname(__DIR__, 3) . '/lib/ldap.php');

	expect($ldapSrc)->not->toContain('ldap_connect($this->host, $this->port)');
	expect($ldapSrc)->toContain("ldap_connect('ldap://' . \$this->host . ':' . \$this->port)");
});

test('host.php passes explicit escape parameter to fputcsv() without PHP 8.4+ deprecation', function () {
	$hostSrc = (string) file_get_contents(dirname(__DIR__, 3) . '/host.php');

	expect($hostSrc)->not->toContain('fputcsv($stdout, $columns);');
	expect($hostSrc)->not->toContain('fputcsv($stdout, $h);');
	expect($hostSrc)->toContain("fputcsv(\$stdout, \$columns, ',', '\"', '\\\\');");
	expect($hostSrc)->toContain("fputcsv(\$stdout, \$h, ',', '\"', '\\\\');");

	$deprecations = [];
	set_error_handler(function (int $severity, string $message) use (&$deprecations) : bool {
		if ($severity === E_DEPRECATED) {
			$deprecations[] = $message;
		}

		return true;
	});

	$stream = fopen('php://memory', 'r+');

	try {
		fputcsv($stream, ['col1', 'col2'], ',', '"', '\\');
	} finally {
		fclose($stream);
		restore_error_handler();
	}

	expect($deprecations)->toBe([]);
});
