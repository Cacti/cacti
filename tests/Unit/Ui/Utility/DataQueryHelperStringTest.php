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
 * The aggregate and graph edit pages list the input fields of the Data Query
 * of a Graph Template as replacement values. A Data Query whose XML file can
 * not be read has no fields, and the page then lists none.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function data_query_helper_string(string $file, array $data_query): array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/DataQueryHelperStringProbe.php', array(json_encode(array('file' => $file, 'data_query' => $data_query))));
}

$pages = array('aggregate template' => array('aggregate_templates.php'), 'aggregate graph' => array('aggregate_graphs.php'), 'graph' => array('graphs.php'));

test('a Data Query without a readable XML file adds no replacement values', function (string $file) {
	$verdict = data_query_helper_string($file, array());

	expect($verdict['error'])->toBeNull()
		->and($verdict['helper_string'])->toBe('|host_description|');
})->with($pages);

test('the input fields of a Data Query are listed as replacement values', function (string $file) {
	$verdict = data_query_helper_string($file, array('fields' => array(
		'ifIndex' => array('direction' => 'input'),
		'ifAlias' => array('direction' => 'input-output'),
		'ifInOctets' => array('direction' => 'output'),
	)));

	expect($verdict['error'])->toBeNull()
		->and($verdict['helper_string'])->toBe('|host_description|, |query_ifIndex|, |query_ifAlias|');
})->with($pages);
