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

/*
 * object_cache_get_totals() primes the object counts that removal and diff
 * updates compare against. It is loaded unchanged into a fixture namespace
 * with the real db_in_params(), array_rekey() and cacti_sizeof(); only the
 * database read is replaced, recording every statement and its parameters.
 */

namespace CactiObjectCacheTotalsFixture;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$GLOBALS['object_cache_queries'] = [];

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	$GLOBALS['object_cache_queries'][] = [preg_replace('/\s+/', ' ', trim($sql)), $params];

	return [['id' => 7, 'totals' => 2]];
}

if (!function_exists(__NAMESPACE__ . '\\object_cache_get_totals')) {
	$root = dirname(__DIR__, 3);

	\cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_sizeof', __NAMESPACE__);
	\cacti_fixture_source_function($root . '/lib/functions.php', 'array_rekey', __NAMESPACE__);
	\cacti_fixture_source_function($root . '/lib/database.php', 'db_in_params', __NAMESPACE__);
	\cacti_fixture_source_function($root . '/lib/utility.php', 'object_cache_get_totals', __NAMESPACE__);
}

/**
 * The counts each class loads, in order, for the objects 3 and 4.
 *
 * @return array<string, list<array{0: string, 1: string}>>
 */
function object_cache_expected_queries() : array {
	return [
	'device_state' => [
		['host_data_sources', 'SELECT host_id AS id, COUNT(*) AS totals FROM data_local AS dl WHERE host_id IN (?, ?) GROUP BY host_id'],
		['host_graphs', 'SELECT host_id AS id, COUNT(*) AS totals FROM graph_local AS gl WHERE host_id IN (?, ?) GROUP BY host_id'],
		['sites', 'SELECT site_id AS id, COUNT(*) AS totals FROM host AS h WHERE id IN (?, ?) GROUP BY site_id'],
		['host_templates', 'SELECT host_template_id AS id, COUNT(*) AS totals FROM host AS h WHERE id IN (?, ?) GROUP BY host_template_id'],
		['graph_templates', 'SELECT graph_template_id AS id, COUNT(*) AS totals FROM graph_local AS gl WHERE host_id IN (?, ?) GROUP BY graph_template_id'],
		['data_templates', 'SELECT data_template_id AS id, COUNT(*) AS totals FROM data_local AS dl WHERE host_id IN (?, ?) GROUP BY data_template_id'],
		['data_queries', 'SELECT snmp_query_id AS id, COUNT(*) AS totals FROM data_local AS dl WHERE host_id IN (?, ?) GROUP BY snmp_query_id'],
		['cdefs', 'SELECT cdef_id AS id, COUNT(DISTINCT local_graph_id) AS totals FROM graph_templates_item AS gti INNER JOIN graph_local AS gl ON gl.id = gti.local_graph_id WHERE cdef_id > 0 AND host_id IN (?, ?) GROUP BY cdef_id'],
		['vdefs', 'SELECT vdef_id AS id, COUNT(DISTINCT local_graph_id) AS totals FROM graph_templates_item AS gti INNER JOIN graph_local AS gl ON gl.id = gti.local_graph_id WHERE vdef_id > 0 AND host_id IN (?, ?) GROUP BY vdef_id'],
		['colors', 'SELECT color_id AS id, COUNT(DISTINCT local_graph_id) AS totals FROM graph_templates_item AS gti INNER JOIN graph_local AS gl ON gl.id = gti.local_graph_id WHERE color_id > 0 AND host_id IN (?, ?) GROUP BY color_id'],
		['gprints', 'SELECT gprint_id AS id, COUNT(DISTINCT local_graph_id) AS totals FROM graph_templates_item AS gti INNER JOIN graph_local AS gl ON gl.id = gti.local_graph_id WHERE gprint_id > 0 AND host_id IN (?, ?) GROUP BY gprint_id'],
		['data_inputs', 'SELECT data_input_id AS id, COUNT(DISTINCT local_data_id) AS totals FROM data_template_data AS dtd INNER JOIN data_local AS dl ON dl.id = dtd.local_data_id WHERE data_input_id > 0 AND host_id IN (?, ?) GROUP BY data_input_id'],
		['data_profiles', 'SELECT data_source_profile_id AS id, COUNT(DISTINCT local_data_id) AS totals FROM data_template_data AS dtd INNER JOIN data_local AS dl ON dl.id = dtd.local_data_id WHERE data_source_profile_id > 0 AND host_id IN (?, ?) GROUP BY data_source_profile_id'],
	],
	'device_delete' => [
		['host_data_sources', 'SELECT host_id AS id, COUNT(*) AS totals FROM data_local AS dl WHERE host_id IN (?, ?) GROUP BY host_id'],
		['host_graphs', 'SELECT host_id AS id, COUNT(*) AS totals FROM graph_local AS gl WHERE host_id IN (?, ?) GROUP BY host_id'],
		['sites', 'SELECT site_id AS id, COUNT(*) AS totals FROM host AS h WHERE id IN (?, ?) GROUP BY site_id'],
		['host_templates', 'SELECT host_template_id AS id, COUNT(*) AS totals FROM host AS h WHERE id IN (?, ?) GROUP BY host_template_id'],
		['graph_templates', 'SELECT graph_template_id AS id, COUNT(*) AS totals FROM graph_local AS gl WHERE host_id IN (?, ?) GROUP BY graph_template_id'],
		['data_templates', 'SELECT data_template_id AS id, COUNT(*) AS totals FROM data_local AS dl WHERE host_id IN (?, ?) GROUP BY data_template_id'],
		['data_queries', 'SELECT snmp_query_id AS id, COUNT(*) AS totals FROM data_local AS dl WHERE host_id IN (?, ?) GROUP BY snmp_query_id'],
		['cdefs', 'SELECT cdef_id AS id, COUNT(DISTINCT local_graph_id) AS totals FROM graph_templates_item AS gti INNER JOIN graph_local AS gl ON gl.id = gti.local_graph_id WHERE cdef_id > 0 AND host_id IN (?, ?) GROUP BY cdef_id'],
		['vdefs', 'SELECT vdef_id AS id, COUNT(DISTINCT local_graph_id) AS totals FROM graph_templates_item AS gti INNER JOIN graph_local AS gl ON gl.id = gti.local_graph_id WHERE vdef_id > 0 AND host_id IN (?, ?) GROUP BY vdef_id'],
		['colors', 'SELECT color_id AS id, COUNT(DISTINCT local_graph_id) AS totals FROM graph_templates_item AS gti INNER JOIN graph_local AS gl ON gl.id = gti.local_graph_id WHERE color_id > 0 AND host_id IN (?, ?) GROUP BY color_id'],
		['gprints', 'SELECT gprint_id AS id, COUNT(DISTINCT local_graph_id) AS totals FROM graph_templates_item AS gti INNER JOIN graph_local AS gl ON gl.id = gti.local_graph_id WHERE gprint_id > 0 AND host_id IN (?, ?) GROUP BY gprint_id'],
		['data_inputs', 'SELECT data_input_id AS id, COUNT(DISTINCT local_data_id) AS totals FROM data_template_data AS dtd INNER JOIN data_local AS dl ON dl.id = dtd.local_data_id WHERE data_input_id > 0 AND host_id IN (?, ?) GROUP BY data_input_id'],
		['data_profiles', 'SELECT data_source_profile_id AS id, COUNT(DISTINCT local_data_id) AS totals FROM data_template_data AS dtd INNER JOIN data_local AS dl ON dl.id = dtd.local_data_id WHERE data_source_profile_id > 0 AND host_id IN (?, ?) GROUP BY data_source_profile_id'],
	],
	'device_leave' => [
		['host_data_sources', 'SELECT host_id AS id, COUNT(*) AS totals FROM data_local AS dl WHERE host_id IN (?, ?) GROUP BY host_id'],
		['host_graphs', 'SELECT host_id AS id, COUNT(*) AS totals FROM graph_local AS gl WHERE host_id IN (?, ?) GROUP BY host_id'],
		['sites', 'SELECT site_id AS id, COUNT(*) AS totals FROM host AS h WHERE id IN (?, ?) GROUP BY site_id'],
		['host_templates', 'SELECT host_template_id AS id, COUNT(*) AS totals FROM host AS h WHERE id IN (?, ?) GROUP BY host_template_id'],
	],
	'graph_delete' => [
		['host_graphs', 'SELECT host_id AS id, COUNT(*) AS totals FROM graph_local AS gl WHERE id IN (?, ?) GROUP BY host_id'],
		['host_data_sources', 'SELECT host_id AS id, COUNT(DISTINCT local_data_id) AS totals FROM data_local AS dl INNER JOIN data_template_rrd AS dtr ON dl.id = dtr.local_data_id INNER JOIN graph_templates_item AS gti ON dtr.id = gti.task_item_id WHERE local_graph_id IN (?, ?) GROUP BY host_id'],
		['graph_templates', 'SELECT graph_template_id AS id, COUNT(*) AS totals FROM graph_local AS gl WHERE id IN (?, ?) GROUP BY graph_template_id'],
		['data_templates', 'SELECT data_template_id AS id, COUNT(DISTINCT local_data_id) AS totals FROM data_template_rrd AS dtr INNER JOIN graph_templates_item AS gti ON dtr.id = gti.task_item_id WHERE local_graph_id IN (?, ?) GROUP BY data_template_id'],
		['data_queries', 'SELECT snmp_query_id AS id, COUNT(DISTINCT local_data_id) AS totals FROM data_local AS dl INNER JOIN data_template_rrd AS dtr ON dl.id = dtr.local_data_id INNER JOIN graph_templates_item AS gti ON dtr.id = gti.task_item_id WHERE local_graph_id IN (?, ?) GROUP BY snmp_query_id'],
		['cdefs', 'SELECT cdef_id AS id, COUNT(DISTINCT local_graph_id) AS totals FROM graph_templates_item AS gti INNER JOIN graph_local AS gl ON gl.id = gti.local_graph_id WHERE cdef_id > 0 AND local_graph_id IN (?, ?) GROUP BY cdef_id'],
		['vdefs', 'SELECT vdef_id AS id, COUNT(DISTINCT local_graph_id) AS totals FROM graph_templates_item AS gti INNER JOIN graph_local AS gl ON gl.id = gti.local_graph_id WHERE vdef_id > 0 AND local_graph_id IN (?, ?) GROUP BY vdef_id'],
		['colors', 'SELECT color_id AS id, COUNT(DISTINCT local_graph_id) AS totals FROM graph_templates_item AS gti INNER JOIN graph_local AS gl ON gl.id = gti.local_graph_id WHERE color_id > 0 AND local_graph_id IN (?, ?) GROUP BY color_id'],
		['gprints', 'SELECT gprint_id AS id, COUNT(DISTINCT local_graph_id) AS totals FROM graph_templates_item AS gti INNER JOIN graph_local AS gl ON gl.id = gti.local_graph_id WHERE gprint_id > 0 AND local_graph_id IN (?, ?) GROUP BY gprint_id'],
		['data_inputs', 'SELECT dtd.data_input_id AS id, COUNT(DISTINCT dtd.local_data_id) AS totals FROM data_template_data AS dtd INNER JOIN data_local AS dl ON dl.id = dtd.local_data_id INNER JOIN data_template_rrd AS dtr ON dtr.local_data_id = dtd.local_data_id INNER JOIN graph_templates_item AS gti ON dtr.id = gti.task_item_id WHERE dtd.data_input_id > 0 AND gti.local_graph_id IN (?, ?) GROUP BY dtd.data_input_id'],
		['data_profiles', 'SELECT dtd.data_source_profile_id AS id, COUNT(DISTINCT dtd.local_data_id) AS totals FROM data_template_data AS dtd INNER JOIN data_local AS dl ON dl.id = dtd.local_data_id INNER JOIN data_template_rrd AS dtr ON dtr.local_data_id = dtd.local_data_id INNER JOIN graph_templates_item AS gti ON dtr.id = gti.task_item_id WHERE dtd.data_input_id > 0 AND gti.local_graph_id IN (?, ?) GROUP BY dtd.data_source_profile_id'],
	],
	'graph_leave' => [
		['host_graphs', 'SELECT host_id AS id, COUNT(*) AS totals FROM graph_local AS gl WHERE id IN (?, ?) GROUP BY host_id'],
		['graph_templates', 'SELECT graph_template_id AS id, COUNT(*) AS totals FROM graph_local AS gl WHERE id IN (?, ?) GROUP BY graph_template_id'],
		['cdefs', 'SELECT cdef_id AS id, COUNT(DISTINCT local_graph_id) AS totals FROM graph_templates_item AS gti INNER JOIN graph_local AS gl ON gl.id = gti.local_graph_id WHERE cdef_id > 0 AND local_graph_id IN (?, ?) GROUP BY cdef_id'],
		['vdefs', 'SELECT vdef_id AS id, COUNT(DISTINCT local_graph_id) AS totals FROM graph_templates_item AS gti INNER JOIN graph_local AS gl ON gl.id = gti.local_graph_id WHERE vdef_id > 0 AND local_graph_id IN (?, ?) GROUP BY vdef_id'],
		['colors', 'SELECT color_id AS id, COUNT(DISTINCT local_graph_id) AS totals FROM graph_templates_item AS gti INNER JOIN graph_local AS gl ON gl.id = gti.local_graph_id WHERE color_id > 0 AND local_graph_id IN (?, ?) GROUP BY color_id'],
		['gprints', 'SELECT gprint_id AS id, COUNT(DISTINCT local_graph_id) AS totals FROM graph_templates_item AS gti INNER JOIN graph_local AS gl ON gl.id = gti.local_graph_id WHERE gprint_id > 0 AND local_graph_id IN (?, ?) GROUP BY gprint_id'],
	],
	'data_source' => [
		['host_data_sources', 'SELECT host_id AS id, COUNT(*) AS totals FROM data_local AS dl WHERE id IN (?, ?) GROUP BY host_id'],
		['data_templates', 'SELECT data_template_id AS id, COUNT(*) AS totals FROM data_template_data AS dtd WHERE local_data_id IN (?, ?) GROUP BY data_template_id'],
		['data_queries', 'SELECT snmp_query_id AS id, COUNT(*) AS totals FROM data_local AS dl WHERE id IN (?, ?) GROUP BY snmp_query_id'],
		['data_inputs', 'SELECT data_input_id AS id, COUNT(*) AS totals FROM data_template_data AS dtd WHERE data_input_id > 0 AND local_data_id IN (?, ?) GROUP BY data_input_id'],
		['data_profiles', 'SELECT data_source_profile_id AS id, COUNT(*) AS totals FROM data_template_data AS dtd WHERE data_source_profile_id > 0 AND local_data_id IN (?, ?) GROUP BY data_source_profile_id'],
	],
	];
}

beforeEach(function () {
	$GLOBALS['object_cache_queries'] = [];
	$GLOBALS['object_totals']        = [];
	$GLOBALS['object_totals_diff']   = [];
});

test('each object class loads its own counts with the ids bound', function (string $class) {
	$expected = object_cache_expected_queries()[$class];

	object_cache_get_totals($class, [3, 4]);

	expect($GLOBALS['object_cache_queries'])->toBe(array_map(static fn ($query) => [$query[1], [3, 4]], $expected))
		->and($GLOBALS['object_totals'])->toBe(array_fill_keys(array_column($expected, 0), [7 => 2]));
})->with(array_keys(object_cache_expected_queries()));

test('a diff load fills the diff totals and leaves the primed totals alone', function () {
	$GLOBALS['object_totals'] = ['sites' => [1 => 1]];

	object_cache_get_totals('graph_leave', '3,4', true);

	expect($GLOBALS['object_totals'])->toBe(['sites' => [1 => 1]])
		->and(array_keys($GLOBALS['object_totals_diff']))->toBe(array_column(object_cache_expected_queries()['graph_leave'], 0));
});

test('ids that are not numbers run no count', function () {
	object_cache_get_totals('device_delete', ['x', '']);

	expect($GLOBALS['object_cache_queries'])->toBe([])
		->and($GLOBALS['object_totals'])->toBe([]);
});

test('an unknown class runs no count', function () {
	object_cache_get_totals('host_template', [3]);

	expect($GLOBALS['object_cache_queries'])->toBe([]);
});
