<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | Cacti is designed, written and maintained by the Cacti Group.           |
 |                                                                         |
 | Please read the included docs/CONTRIBUTING.md file for more information.|
 +-------------------------------------------------------------------------+
 */

require_once __DIR__ . '/../../../../lib/maintenance_cli.php';

/* poller_data_sources_reapply_names.php takes its host selector and name
 * filter from the command line; both must reach SQL as bound values. */

test('data source reapply binds the filter to every searched column', function () {
	[$where, $params] = cacti_reapply_data_source_names_where('all', "x' OR '1'='1");

	expect($where)->toBe('AND (data_template_data.name_cache LIKE ? OR data_template_data.local_data_id LIKE ?'
		. ' OR data_template.name LIKE ? OR data_input.name LIKE ?)')
		->and($params)->toBe(array_fill(0, 4, "%x' OR '1'='1%"));
});

test('data source reapply keeps the filter and host parameters in order', function () {
	[$where, $params] = cacti_reapply_data_source_names_where('7,9', 'edge');

	expect($where)->toEndWith(' AND data_local.host_id IN (?,?)')
		->and(substr_count($where, '?'))->toBe(count($params))
		->and($params)->toBe(array('%edge%', '%edge%', '%edge%', '%edge%', 7, 9));
});

test('data source reapply accepts all, zero and single host ids', function () {
	expect(cacti_reapply_data_source_names_where('all', ''))->toBe(array('', array()))
		->and(cacti_reapply_data_source_names_where('ALL', ''))->toBe(array('', array()))
		->and(cacti_reapply_data_source_names_where('0', ''))->toBe(array(' AND data_local.host_id=?', array(0)))
		->and(cacti_reapply_data_source_names_where(' 42 ', ''))->toBe(array(' AND data_local.host_id=?', array(42)));
});

test('data source reapply rejects a host selector that is not a list of ids', function () {
	foreach (array('', '1 OR 1=1', '1,2 OR 1=1', '1,,3', '-1', '0e5', '1)', 'abc') as $host_id) {
		expect(cacti_reapply_data_source_names_where($host_id, ''))->toBeFalse($host_id);
	}
});

test('graph reapply keeps its own columns after sharing the host selector', function () {
	expect(cacti_reapply_names_where('5', 'edge'))->toBe(array(
		'AND (graph_templates_graph.title_cache LIKE ? OR graph_templates.name LIKE ?) AND graph_local.host_id=?',
		array('%edge%', '%edge%', 5),
	));
});
