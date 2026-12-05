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

/** Run the fixture that drives the changed callers with fake database rows. */
function cdef_boost_callers() : array {
	static $results = null;

	if ($results === null) {
		$pipes   = [];
		$process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/fixtures/Core/CdefBoostCallers.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

		expect($process)->not->toBeFalse();

		$output = stream_get_contents($pipes[1]);
		$error  = stream_get_contents($pipes[2]);

		fclose($pipes[1]);
		fclose($pipes[2]);

		expect(proc_close($process))->toBe(0, $error . $output);

		$results = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
	}

	return $results;
}

test('aggregate_cdef_totalling() totals a graph item whose CDEF has no items without a deprecation', function () {
	$aggregate = cdef_boost_callers()['aggregate'];

	expect($aggregate['deprecations'])->toBe([])
		->and($aggregate['updated'])->toBe([[5, 70]]);
});

test('boost_process_local_data_ids() takes each boost.single_ds lock once', function () {
	expect(cdef_boost_callers()['boost'])->toBe(['acquire:10', 'release:boost.single_ds.10', 'acquire:20', 'release:boost.single_ds.20']);
});

test('boost_process_local_data_ids() takes the next lock once after a busy one', function () {
	expect(cdef_boost_callers()['boost_busy'])->toBe(['acquire:10', 'release:boost.single_ds.10', 'acquire:20', 'acquire:30', 'release:boost.single_ds.30']);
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

test('host_export() strips SNMP credentials before writing CSV', function () {
	$hostSrc = (string) file_get_contents(dirname(__DIR__, 3) . '/host.php');

	expect($hostSrc)->toContain("\$credentials = array('snmp_community' => true, 'snmp_password' => true, 'snmp_priv_passphrase' => true);");
	expect($hostSrc)->toContain('array_keys(array_diff_key($hosts[0], $credentials))');
	expect($hostSrc)->toContain('$h = array_diff_key($h, $credentials);');
});
