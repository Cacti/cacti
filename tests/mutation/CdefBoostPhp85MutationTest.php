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

test('lib/rrd.php and lib/aggregate.php must coalesce get_cdef() null return (Mutation Protection)', function () {
	$rrdSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/lib/rrd.php');
	$aggSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/lib/aggregate.php');

	expect($rrdSrc)->not->toContain("\$cdef = get_cdef(\$graph_item['cdef_id']);");
	expect($aggSrc)->not->toContain("\$cdefs[\$_cdef['id']]['cdef_text'] = get_cdef(\$_cdef['id']);");
});

test('poller_boost.php must not release and re-acquire lock for same local_data_id (Mutation Protection)', function () {
	$boostSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/poller_boost.php');

	expect($boostSrc)->toContain('$current_lock != $item[\'local_data_id\']');
	expect($boostSrc)->toContain('$current_lock === false && cacti_version_compare($rrdtool_version');
});

test('lib/functions.php and lib/spikekill.php must use colon and (float) cast (Mutation Protection)', function () {
	$functionsSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/lib/functions.php');
	$spikekillSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/lib/spikekill.php');

	expect($functionsSrc)->not->toMatch('/(?<!\$)\bdefault\s*;/');
	expect($spikekillSrc)->toContain('((float) $val)');
});

test('lib/ldap.php and host.php must avoid PHP 8.3/8.4 deprecations (Mutation Protection)', function () {
	$ldapSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/lib/ldap.php');
	$hostSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/host.php');

	expect($ldapSrc)->not->toMatch('/ldap_connect\([^,)]+,/');
	expect($hostSrc)->not->toMatch('/fputcsv\([^,]+,[^,)]+\)/');
	expect($hostSrc)->toContain('array_diff_key($h, $credentials)');
});
