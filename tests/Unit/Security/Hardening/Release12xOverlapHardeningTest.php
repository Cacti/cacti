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

$root = dirname(__DIR__, 4);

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

test('a denied data source edit redirects to the full Data Sources page', function () {
	$res = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/HideDisabledManagementProbe.php', array('denied'));

	expect($res['messages'])->toBe(array('data_source_denied'))
		->and($res['location'])->toBe('Location: data_sources.php');
});

test('graphs.php filters bulk selected_items with is_graph_allowed()', function () use ($root) {
	$source = file_get_contents($root . '/graphs.php');
	$pos = strpos($source, 'function form_actions()');
	$body = substr($source, $pos, 1200);

	expect($body)->toContain('is_graph_allowed(');
});

test('data_sources.php enforces data_source_authorized() in form_actions, ds_rrd_remove, ds_rrd_add, and ds_edit', function () use ($root) {
	$source = file_get_contents($root . '/data_sources.php');

	$actBody = substr($source, strpos($source, 'function form_actions()'), 1200);
	expect($actBody)->toContain('data_source_authorized(');

	$rmBody = substr($source, strpos($source, 'function ds_rrd_remove()'), 800);
	expect($rmBody)->toContain('data_source_authorized(');

	$addBody = substr($source, strpos($source, 'function ds_rrd_add()'), 800);
	expect($addBody)->toContain('data_source_authorized(');

	$editBody = substr($source, strpos($source, 'function ds_edit()'), 1200);
	expect($editBody)->toContain('data_source_authorized(');
});

test('api_device_remove_multi() normalizes device_ids with intval and uses prepared queries', function () use ($root) {
	$source = file_get_contents($root . '/lib/api_device.php');
	$pos = strpos($source, 'function api_device_remove_multi(');
	$body = substr($source, $pos, 3000);

	expect($body)->toContain("array_map('intval'")
		->and($body)->toContain('WHERE host_id IN ($placeholders)')
		->and($body)->not->toContain('WHERE host_id IN (\' . implode(\', \', $device_ids)');
});

test('install/functions.php disables network access when parsing template XML', function () use ($root) {
	$source = file_get_contents($root . '/install/functions.php');

	expect($source)->toContain("simplexml_load_string(\$xml, 'SimpleXMLElement', LIBXML_NONET)");
});
