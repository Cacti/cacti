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

test('Scenario: get_cdef() returning null does not emit PHP 8.1+ deprecation warnings in lib/rrd.php or lib/aggregate.php', function () {
	$rrdSrc = (string) file_get_contents(dirname(__DIR__, 3) . '/lib/rrd.php');
	$aggSrc = (string) file_get_contents(dirname(__DIR__, 3) . '/lib/aggregate.php');

	expect($rrdSrc)->toContain("\$cdef = get_cdef(\$graph_item['cdef_id']) ?? '';");
	expect($aggSrc)->toContain("\$cdefs[\$_cdef['id']]['cdef_text'] = get_cdef(\$_cdef['id']) ?? '';");

	$deprecations = [];
	set_error_handler(function (int $severity, string $message) use (&$deprecations) : bool {
		if ($severity === E_DEPRECATED) {
			$deprecations[] = $message;
		}

		return true;
	});

	try {
		$cdefString = null ?? '';
		preg_match('/(^|,)[a-j]+(,|$)/', $cdefString);
		str_contains($cdefString, '_PI');
		str_replace('CURRENT_DATA_SOURCE', 'SIMILAR_DATA_SOURCES_NODUPS', $cdefString);
	} finally {
		restore_error_handler();
	}

	expect($deprecations)->toBe([]);
});

test('Scenario: poller_boost.php acquires boost.single_ds lock once on first item without releasing and re-acquiring', function () {
	$boostSrc = (string) file_get_contents(dirname(__DIR__, 3) . '/poller_boost.php');

	expect($boostSrc)->toContain("\$current_lock !== false && \$current_lock != \$item['local_data_id']");
	expect($boostSrc)->toContain("if (\$current_lock === false && cacti_version_compare(\$rrdtool_version, '1.5', '<'))");
});

test('lib/functions.php and lib/spikekill.php have no PHP 8.5+ syntax or cast deprecations', function () {
	$functionsSrc = (string) file_get_contents(dirname(__DIR__, 3) . '/lib/functions.php');
	$spikekillSrc = (string) file_get_contents(dirname(__DIR__, 3) . '/lib/spikekill.php');

	expect($functionsSrc)->not->toMatch('/(?<!\$)\bdefault\s*;/');
	expect($spikekillSrc)->not->toMatch('/\(\s*double\s*\)/i');
});

test('lib/ldap.php uses URI ldap_connect() and host.php passes explicit escape to fputcsv()', function () {
	$ldapSrc = (string) file_get_contents(dirname(__DIR__, 3) . '/lib/ldap.php');
	$hostSrc = (string) file_get_contents(dirname(__DIR__, 3) . '/host.php');

	expect($ldapSrc)->not->toContain('ldap_connect($this->host, $this->port)');
	expect($ldapSrc)->toContain("ldap_connect('ldap://' . \$this->host . ':' . \$this->port)");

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
