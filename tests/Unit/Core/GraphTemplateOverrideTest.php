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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * New Graphs draws the fields a template lets the user override inside a form only when
 * graph_template_has_override() says so. A Data Source item field left open on the Data
 * Template (Net-SNMP - Interrupts) was drawn outside any form, so Create did nothing.
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

function graph_template_override_probe(array $rrd, int $inputs = 0) : bool {
	$scenario = array(
		'graph'  => array('t_title' => '', 'title' => 'x'),
		'dtd'    => array(array('id' => 4, 't_name' => '', 't_rrd_step' => '')),
		'inputs' => array(),
		'rrd'    => $rrd,
		'gti'    => $inputs,
	);

	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/GraphTemplateOverrideProbe.php', array(json_encode($scenario)))['result'];
}

test('a Data Source item field open on the Data Template is an override', function () {
	expect(graph_template_override_probe(array(
		array('id' => 1, 't_rrd_maximum' => '', 't_data_source_type_id' => ''),
		array('id' => 2, 't_rrd_maximum' => '', 't_data_source_type_id' => 'on'),
	)))->toBeTrue();
});

test('a template without open fields has no override', function () {
	expect(graph_template_override_probe(array(array('id' => 1, 't_rrd_maximum' => '', 't_data_source_type_id' => ''))))->toBeFalse()
		->and(graph_template_override_probe(array()))->toBeFalse()
		->and(graph_template_override_probe(array(), 1))->toBeTrue();
});
