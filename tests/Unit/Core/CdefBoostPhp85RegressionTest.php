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

	// Execute the actual lock-transition logic from poller_boost.php in an isolated namespace.
	$startPos = strpos($boostSrc, 'if (!$locked) {');
	$endPos   = strpos($boostSrc, '/* reset the rrd file path and templates');
	expect($startPos)->not->toBeFalse();
	expect($endPos)->not->toBeFalse();

	$lockSnippet = substr($boostSrc, $startPos, $endPos - $startPos);

	$harness = <<<'PHP'
namespace BoostLockExecTest;

function cacti_version_compare($a, $b, $op) { return true; }
function cacti_sizeof($a) { return is_array($a) ? count($a) : 0; }
function db_fetch_assoc_prepared($sql, $params = []) { return []; }
function array_rekey($arr, $k, $v) { return []; }
function boost_timer($name, $mode) {}
function boost_process_output($id, $out, $path, $tmpl, $pipe) {}
function boost_acquire_single_ds_lock($id) {
	$GLOBALS['boost_lock_events'][] = 'acquire:' . $id;
	return !in_array((int) $id, $GLOBALS['boost_lock_fail_ids'], true);
}
function db_execute_prepared($sql, $params = []) {
	$GLOBALS['boost_lock_events'][] = 'release:' . $params[0];
}

function run_boost_lock_loop(array $items, array $failIds = []) : array {
	$GLOBALS['boost_lock_events']   = [];
	$GLOBALS['boost_lock_fail_ids'] = $failIds;

	$rrdtool_version = '1.4.9';
	$local_data_id   = -1;
	$locked          = false;
	$current_lock    = false;
	$vals_in_buffer  = 0;
	$outarray        = [];
	$tv_tmpl         = '';
	$rrd_path        = '';
	$rrd_tmplp       = '';
	$rrdtool_pipe    = null;

	foreach ($items as $item) {
		$item['timestamp'] = trim($item['timestamp']);
PHP
	. "\n" . $lockSnippet . "\n\t\t}\n" . <<<'PHP'
		$local_data_id = $item['local_data_id'];
	}

	return $GLOBALS['boost_lock_events'];
}
PHP;

	eval($harness);

	// 1. First item acquires once (no release+reacquire), transition releases 10 and acquires 20 once.
	$events = \BoostLockExecTest\run_boost_lock_loop([
		['local_data_id' => 10, 'rrd_name' => 'traffic_in', 'timestamp' => '100'],
		['local_data_id' => 10, 'rrd_name' => 'traffic_out', 'timestamp' => '100'],
		['local_data_id' => 20, 'rrd_name' => 'traffic_in', 'timestamp' => '100'],
	]);
	expect($events)->toBe(['acquire:10', 'release:boost.single_ds.10', 'acquire:20']);

	// 2. After lock contention on 20, resuming on 30 acquires 30 once without releasing/reacquiring 30.
	$eventsRetry = \BoostLockExecTest\run_boost_lock_loop([
		['local_data_id' => 10, 'rrd_name' => 'traffic_in', 'timestamp' => '100'],
		['local_data_id' => 20, 'rrd_name' => 'traffic_in', 'timestamp' => '100'],
		['local_data_id' => 30, 'rrd_name' => 'traffic_in', 'timestamp' => '100'],
	], [20]);
	expect($eventsRetry)->toBe(['acquire:10', 'release:boost.single_ds.10', 'acquire:20', 'acquire:30']);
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
