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

/* The Graphs and Data Sources pages refuse the edit pages and saves of a graph or data source
 * the user may not change, as their bulk actions do, and their bulk action confirmations offer
 * only the objects the action will change. A refusal returns to a full page when the page was
 * opened directly. */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function management_access(array $scenario) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/ManagementAccessProbe.php', array(json_encode($scenario)));
}

test('the graph edit pages refuse a graph the user may not view and keep a permitted or new graph', function () {
	$denied = management_access(array('case' => 'graph_check', 'id' => 5, 'allowed' => array(4)));
	$inline = management_access(array('case' => 'graph_check', 'id' => 5, 'allowed' => array(4), 'request' => array('header' => 'false')));
	$edit   = management_access(array('case' => 'graph_edit_case', 'allowed' => array(4), 'request' => array('id' => '5')));

	expect($denied['headers'])->toBe(array('Location: graphs.php'))
		->and($denied['messages'])->toBe(array('permission_denied'))
		->and($denied['finished'])->toBeFalse()
		->and($inline['headers'])->toBe(array('Location: graphs.php?header=false'))
		->and($edit['headers'])->toBe(array('Location: graphs.php'))
		->and($edit['finished'])->toBeFalse();

	foreach (array(array('case' => 'graph_check', 'id' => 4, 'allowed' => array(4)), array('case' => 'graph_check', 'id' => 0), array('case' => 'graph_edit_case', 'allowed' => array(4), 'request' => array('id' => '4'))) as $scenario) {
		$result = management_access($scenario);

		expect($result['headers'])->toBe(array())
			->and($result['finished'])->toBeTrue();
	}
});

test('a graph save for a graph the user may not view changes nothing', function () {
	$save = management_access(array('case' => 'graph_save', 'allowed' => array(4), 'request' => array('local_graph_id' => '5', 'header' => 'false')));

	expect($save['headers'])->toBe(array('Location: graphs.php?header=false'))
		->and($save['finished'])->toBeFalse();
});

test('the data source pages refuse a data source of a device the user may not view', function () {
	$hosts = array(10 => 7, 11 => 8, 12 => 0);

	$edit   = management_access(array('case' => 'ds_edit', 'ds_hosts' => $hosts, 'allowed_devices' => array(7), 'request' => array('id' => '11')));
	$inline = management_access(array('case' => 'ds_edit', 'ds_hosts' => $hosts, 'allowed_devices' => array(7), 'request' => array('id' => '11', 'header' => 'false')));
	$input  = management_access(array('case' => 'data_edit', 'ds_hosts' => $hosts, 'allowed_devices' => array(7), 'request' => array('id' => '11')));
	$save   = management_access(array('case' => 'ds_save', 'ds_hosts' => $hosts, 'allowed_devices' => array(7), 'request' => array('local_data_id' => '11', 'header' => 'false')));
	$own    = management_access(array('case' => 'data_edit', 'ds_hosts' => $hosts, 'allowed_devices' => array(7), 'request' => array('id' => '10')));
	$none   = management_access(array('case' => 'data_edit', 'ds_hosts' => $hosts, 'allowed_devices' => array(7), 'request' => array('id' => '12')));

	expect($edit['headers'])->toBe(array('Location: data_sources.php'))
		->and($edit['messages'])->toBe(array('data_source_denied'))
		->and($inline['headers'])->toBe(array('Location: data_sources.php?header=false'))
		->and($input['headers'])->toBe(array('Location: data_sources.php'))
		->and($input['finished'])->toBeFalse()
		->and($save['headers'])->toBe(array('Location: data_sources.php?header=false'))
		->and($save['finished'])->toBeFalse()
		->and($own['headers'])->toBe(array())
		->and($own['finished'])->toBeTrue()
		->and($none['finished'])->toBeTrue();
});

test('the bulk action confirmations list only the graphs and data sources the action will change', function () {
	$graphs  = management_access(array('case' => 'graph_confirm', 'allowed' => array(4), 'post' => array('chk_4' => 'on', 'chk_5' => 'on', 'drp_action' => '1')));
	$sources = management_access(array('case' => 'ds_confirm', 'ds_hosts' => array(10 => 7, 11 => 8), 'allowed_devices' => array(7), 'post' => array('chk_10' => 'on', 'chk_11' => 'on')));
	$none    = management_access(array('case' => 'graph_confirm', 'allowed' => array(), 'post' => array('chk_5' => 'on')));

	expect($graphs['list'])->toBe('<li>Graph 4</li>')
		->and($graphs['array'])->toBe(array('4'))
		->and($sources['list'])->toBe('<li>Data Source 10</li>')
		->and($sources['array'])->toBe(array('10'))
		->and($none['list'])->toBe('')
		->and($none['array'])->toBe(array());
});
