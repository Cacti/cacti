<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The fetch and graph entry points flush on-demand Boost rows before RRDtool
 * reads a file. The fetch path must reuse the caller's RRDtool connection,
 * including an RRDtool Proxy connection, and the graph path must not serve a
 * cached image when any data source was updated.
 */

namespace BoostCacheCheckReviewFixture;

function boost_error_handler($errno, $errmsg, $filename = '', $linenum = 0, $vars = array()) {
	throw new \ErrorException($errmsg, 0, $errno, $filename, $linenum);
}

function read_config_option($name, $force = false) {
	return array('boost_rrd_update_enable' => $GLOBALS['boost_ccr']['enabled'])[$name] ?? '';
}

function boost_poller_id_check() {
	return $GLOBALS['boost_ccr']['poller_id_ok'];
}

function boost_check_correct_enabled() {
	return true;
}

function rrd_init($output_to_term = true, $read_response = false) {
	$GLOBALS['boost_ccr']['opened']++;

	return array('new-connection');
}

function rrd_close($rrdtool_pipe) {
	$GLOBALS['boost_ccr']['closed']++;
}

function boost_process_poller_output($local_data_id, $rrdtool_pipe = '') {
	$GLOBALS['boost_ccr']['pipes'][] = $rrdtool_pipe;

	return array_shift($GLOBALS['boost_ccr']['handled']);
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	return $GLOBALS['boost_ccr']['local_data_ids'];
}

function boost_return_cached_image($graph_data_array) {
	$GLOBALS['boost_ccr']['cache_reads']++;

	return false;
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

foreach (array('boost_fetch_cache_check', 'boost_graph_cache_check') as $function) {
	if (function_exists(__NAMESPACE__ . '\\' . $function)) {
		continue;
	}

	$source = file_get_contents(dirname(__DIR__, 4) . '/lib/boost.php');

	if ($source === false || preg_match('/^function ' . $function . '\(.*?^}\R/ms', $source, $matches, PREG_OFFSET_CAPTURE) !== 1) {
		throw new \RuntimeException("Unable to extract $function().");
	}

	$temporary = tempnam(sys_get_temp_dir(), 'boost-ccr-');
	file_put_contents($temporary, '<?php namespace ' . __NAMESPACE__ . ';' . str_repeat("\n", substr_count(substr($source, 0, $matches[0][1]), "\n")) . str_replace(
		array("set_error_handler('boost_error_handler')", "include_once(\$config['library_path'] . '/poller.php');"),
		array("set_error_handler('BoostCacheCheckReviewFixture\\\\boost_error_handler')", ''),
		$matches[0][0]
	));
	/* keep the line numbers of the source, so coverage is reported against it */
	$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath(dirname(__DIR__, 4) . '/lib/boost.php');

	try {
		require $temporary;
	} finally {
		unlink($temporary);
	}
}

beforeEach(function () {
	$GLOBALS['config']    = array('library_path' => '');
	$GLOBALS['boost_ccr'] = array(
		'opened'         => 0,
		'closed'         => 0,
		'pipes'          => array(),
		'handled'        => array(),
		'local_data_ids' => array(),
		'cache_reads'    => 0,
		'enabled'        => 'on',
		'poller_id_ok'   => true,
	);
});

test('a fetch reuses the caller RRDtool Proxy connection', function () {
	$proxy = array('socket', 'public-key');

	boost_fetch_cache_check(7, $proxy);

	expect($GLOBALS['boost_ccr']['pipes'])->toBe(array($proxy))
		->and($GLOBALS['boost_ccr']['opened'])->toBe(0)
		->and($GLOBALS['boost_ccr']['closed'])->toBe(0);
});

test('a fetch reuses a caller RRDtool pipe and opens its own only without one', function () {
	$pipe = fopen('php://memory', 'w');

	boost_fetch_cache_check(7, $pipe);

	expect($GLOBALS['boost_ccr']['pipes'])->toBe(array($pipe))
		->and($GLOBALS['boost_ccr']['opened'])->toBe(0);

	fclose($pipe);

	boost_fetch_cache_check(7);

	expect($GLOBALS['boost_ccr']['pipes'][1])->toBe(array('new-connection'))
		->and($GLOBALS['boost_ccr']['opened'])->toBe(1)
		->and($GLOBALS['boost_ccr']['closed'])->toBe(1);
});

test('a graph is not served from the image cache when one data source was updated and another failed', function () {
	$GLOBALS['boost_ccr']['local_data_ids'] = array(array('local_data_id' => 7), array('local_data_id' => 8));
	$GLOBALS['boost_ccr']['handled']        = array(1, -1);
	$graph_data_array                       = array();

	expect(boost_graph_cache_check(3, 0, 'pipe', $graph_data_array, false))->toBeFalse()
		->and($GLOBALS['boost_ccr']['cache_reads'])->toBe(0);
});

test('the image cache is consulted when no data source had rows', function () {
	$GLOBALS['boost_ccr']['local_data_ids'] = array(array('local_data_id' => 7), array('local_data_id' => 8));
	$GLOBALS['boost_ccr']['handled']        = array(0, 0);
	$graph_data_array                       = array();

	expect(boost_graph_cache_check(3, 0, 'pipe', $graph_data_array, false))->toBeFalse()
		->and($GLOBALS['boost_ccr']['cache_reads'])->toBe(1);
});

test('a fetch returns false only when Boost cannot run on this collector and null otherwise', function () {
	$GLOBALS['boost_ccr']['poller_id_ok'] = false;
	expect(boost_fetch_cache_check(7, array('socket', 'key')))->toBeFalse()
		->and($GLOBALS['boost_ccr']['pipes'])->toBe(array());

	$GLOBALS['boost_ccr']['poller_id_ok'] = true;
	$GLOBALS['boost_ccr']['enabled']      = '';
	expect(boost_fetch_cache_check(7, array('socket', 'key')))->toBeNull()
		->and($GLOBALS['boost_ccr']['pipes'])->toBe(array());

	$GLOBALS['boost_ccr']['enabled'] = 'on';
	expect(boost_fetch_cache_check(7, array('socket', 'key')))->toBeNull()
		->and($GLOBALS['boost_ccr']['pipes'])->toHaveCount(1);
});
