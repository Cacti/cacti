<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once __DIR__ . '/../../../../lib/poller.php';
require_once __DIR__ . '/../../../../lib/api_graph.php';
require_once __DIR__ . '/../../../../lib/api_data_source.php';
require_once __DIR__ . '/../../../../lib/api_device.php';

$root = dirname(__DIR__, 4);

if (!function_exists('api_plugin_hook_function')) {
	function api_plugin_hook_function($hook, $data = null) {
		return $data;
	}
}

if (!function_exists('db_fetch_assoc_prepared')) {
	function db_fetch_assoc_prepared($sql, $params = array()) {
		$GLOBALS['__test_db_queries'][] = array('sql' => $sql, 'params' => $params);
		return array();
	}
}

if (!function_exists('db_fetch_cell_prepared')) {
	function db_fetch_cell_prepared($sql, $params = array()) {
		return 1;
	}
}

if (!function_exists('db_execute_prepared')) {
	function db_execute_prepared($sql, $params = array()) {
		$GLOBALS['__test_db_queries'][] = array('sql' => $sql, 'params' => $params);
		return true;
	}
}

$origBasePath = null;

beforeEach(function () use ($root, &$origBasePath) {
	$origBasePath = $GLOBALS['config']['base_path'] ?? null;
	$GLOBALS['config']['base_path'] = $root;
	$GLOBALS['__test_db_queries'] = array();
});

afterEach(function () use (&$origBasePath) {
	if ($origBasePath === null) {
		unset($GLOBALS['config']['base_path']);
	} else {
		$GLOBALS['config']['base_path'] = $origBasePath;
	}
	unset($GLOBALS['__test_db_queries']);
});

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('managing graphs and data sources ignores the Hide Disabled Devices setting', function () use ($root) {
	$res = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/HideDisabledManagementProbe.php');

	expect($res['graph_view'])->toBeFalse()
		->and($res['device_view'])->toBeFalse()
		->and($res['graph_manage'])->toBeTrue()
		->and($res['device_manage'])->toBeTrue()
		->and($res['data_source_authorized'])->toBeTrue();

	$source = file_get_contents($root . '/graphs.php');
	$body   = substr($source, strpos($source, 'function form_actions()'), 1200);

	expect($body)->toContain('is_graph_allowed((int) $local_graph_id, 0, false)');
});

test('graphs.php filters bulk selected_items with is_graph_allowed()', function () use ($root) {
	$source = file_get_contents($root . '/graphs.php');
	$pos = strpos($source, 'function form_actions()');
	expect($pos)->not->toBeFalse();
	$body = substr($source, $pos, 1200);

	expect($body)->toContain('is_graph_allowed(');
});

test('data_sources.php enforces data_source_authorized() in form_actions, ds_rrd_remove, ds_rrd_add, and ds_edit', function () use ($root) {
	$source = file_get_contents($root . '/data_sources.php');

	foreach (array(
		'function form_actions()'  => array(1200, 'data_source_authorized('),
		'function ds_rrd_remove()' => array(800, 'data_source_authorized('),
		'function ds_rrd_add()'    => array(800, 'data_source_authorized('),
		'function ds_edit()'       => array(1200, 'data_source_require_authorized('),
	) as $fn => [$len, $check]) {
		$pos = strpos($source, $fn);
		expect($pos)->not->toBeFalse();
		expect(substr($source, $pos, $len))->toContain($check);
	}
});

test('api_device_remove_multi() ignores non-array and non-positive IDs without TypeError', function ($input) {
	api_device_remove_multi($input);

	expect($GLOBALS['__test_db_queries'])->toBeEmpty();
})->with(array(
	'boolean false' => array(false),
	'null' => array(null),
	'empty array' => array(array()),
	'non-positive and invalid IDs' => array(array('0', '-5', 'bad')),
));

test('api_device_remove_multi() normalizes valid IDs and executes prepared queries', function () {
	api_device_remove_multi(array('12', '0', '-5', 'bad'));

	expect($GLOBALS['__test_db_queries'])->not->toBeEmpty();

	$sawPreparedHostDelete = false;
	foreach ($GLOBALS['__test_db_queries'] as $call) {
		if (strpos($call['sql'], 'DELETE FROM host WHERE id IN (?)') !== false) {
			$sawPreparedHostDelete = true;
			expect($call['params'])->toBe(array(12));
		}
	}

	expect($sawPreparedHostDelete)->toBeTrue();
});

test('install/functions.php disables network access when parsing template XML', function () use ($root) {
	$source = file_get_contents($root . '/install/functions.php');

	expect($source)->toContain("simplexml_load_string(\$xml, 'SimpleXMLElement', LIBXML_NONET)");
});
