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

test('the orphan filter selects every qualifying graph exactly once', function () {
	$db = new PDO('sqlite::memory:');
	$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
	$db->exec("CREATE TABLE graph_local (id INTEGER, host_id INTEGER, snmp_query_id INTEGER, snmp_index TEXT);
		CREATE TABLE graph_templates_item (local_graph_id INTEGER, task_item_id INTEGER, graph_type_id INTEGER, cdef_id INTEGER);
		CREATE TABLE data_template_rrd (id INTEGER, local_data_id INTEGER);
		CREATE TABLE data_local (id INTEGER, orphan INTEGER);
		CREATE TABLE host (id INTEGER);
		CREATE TABLE cdef (id INTEGER);
		CREATE TABLE cdef_items (cdef_id INTEGER, type INTEGER, value TEXT);
		INSERT INTO graph_local VALUES (1,1,0,''),(2,1,0,''),(3,1,0,''),(4,1,0,''),(5,1,0,''),(6,1,0,'');
		INSERT INTO graph_templates_item VALUES (1,10,4,0),(2,99,4,0),(3,30,4,0),(4,10,4,0),(4,40,4,0),(5,99,4,7),(6,99,1,0);
		INSERT INTO data_template_rrd VALUES (10,100),(30,300),(40,400);
		INSERT INTO data_local VALUES (100,1),(300,0),(400,1);
		INSERT INTO cdef VALUES (7);
		INSERT INTO cdef_items VALUES (7,4,'');");

	// Execute the unfiltered SELECT from the controller against the disposable tables.
	$source = file_get_contents(dirname(__DIR__, 4) . '/graphs.php');
	expect(preg_match('/\$orphan_join = "INNER JOIN \(\s*(SELECT .*?)\s*\$sql_where2/s', $source, $match))->toBe(1);
	$rows = array_map('intval', $db->query($match[1])->fetchAll(PDO::FETCH_COLUMN));
	sort($rows);

	expect($rows)->toBe([1, 2, 4]);
});

test('the orphan filter counts and pages multi-item orphaned graphs once and supports untemplated filtering', function () {
	$source = file_get_contents(dirname(__DIR__, 4) . '/graphs.php');

	expect(preg_match('/elseif \(get_request_var\(\'template_id\'\) == \'0\'\) \{(.*?)\} elseif/s', $source, $templateMatch))->toBe(1)
		->and($templateMatch[1])->not->toContain('$sql_where2');

	expect(preg_match('/\$orphan_join = "INNER JOIN \(\s*(SELECT .*?)\s*\$sql_where2/s', $source, $joinMatch))->toBe(1);

	$db = new PDO('sqlite::memory:');
	$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
	$db->exec("CREATE TABLE graph_local (id INTEGER, host_id INTEGER, graph_template_id INTEGER, snmp_query_id INTEGER, snmp_index TEXT);
		CREATE TABLE graph_templates_graph (id INTEGER, local_graph_id INTEGER, graph_template_id INTEGER);
		CREATE TABLE graph_templates_item (local_graph_id INTEGER, task_item_id INTEGER, graph_type_id INTEGER, cdef_id INTEGER);
		CREATE TABLE data_template_rrd (id INTEGER, local_data_id INTEGER);
		CREATE TABLE data_local (id INTEGER, orphan INTEGER);
		CREATE TABLE host (id INTEGER);
		CREATE TABLE cdef (id INTEGER);
		CREATE TABLE cdef_items (cdef_id INTEGER, type INTEGER, value TEXT);
		INSERT INTO graph_local VALUES (1,1,10,0,''),(2,1,0,0,''),(3,1,10,0,''),(4,1,0,0,'');
		INSERT INTO graph_templates_graph VALUES (11,1,10),(12,2,0),(13,3,10),(14,4,0);
		INSERT INTO graph_templates_item VALUES (1,10,4,0),(2,99,4,0),(3,30,4,0),(4,10,4,0),(4,40,4,0);
		INSERT INTO data_template_rrd VALUES (10,100),(30,300),(40,400);
		INSERT INTO data_local VALUES (100,1),(300,0),(400,1);");

	$orphanIds = array_map('intval', $db->query($joinMatch[1])->fetchAll(PDO::FETCH_COLUMN));
	$db->exec('CREATE TABLE orphan_ids (local_graph_id INTEGER)');
	$insert = $db->prepare('INSERT INTO orphan_ids (local_graph_id) VALUES (?)');

	foreach ($orphanIds as $orphanId) {
		$insert->execute([$orphanId]);
	}

	$total = (int) $db->query(
		'SELECT COUNT(gtg.id)
		FROM graph_local AS gl
		INNER JOIN graph_templates_graph AS gtg ON gl.id = gtg.local_graph_id
		INNER JOIN orphan_ids AS dtr ON gl.id = dtr.local_graph_id'
	)->fetchColumn();

	$page1 = array_map('intval', $db->query(
		'SELECT gl.id
		FROM graph_local AS gl
		INNER JOIN graph_templates_graph AS gtg ON gl.id = gtg.local_graph_id
		INNER JOIN orphan_ids AS dtr ON gl.id = dtr.local_graph_id
		ORDER BY gl.id LIMIT 2 OFFSET 0'
	)->fetchAll(PDO::FETCH_COLUMN));

	$page2 = array_map('intval', $db->query(
		'SELECT gl.id
		FROM graph_local AS gl
		INNER JOIN graph_templates_graph AS gtg ON gl.id = gtg.local_graph_id
		INNER JOIN orphan_ids AS dtr ON gl.id = dtr.local_graph_id
		ORDER BY gl.id LIMIT 2 OFFSET 2'
	)->fetchAll(PDO::FETCH_COLUMN));

	$untemplated = array_map('intval', $db->query(
		'SELECT gl.id
		FROM graph_local AS gl
		INNER JOIN graph_templates_graph AS gtg ON gl.id = gtg.local_graph_id
		INNER JOIN orphan_ids AS dtr ON gl.id = dtr.local_graph_id
		WHERE gtg.graph_template_id = 0
		ORDER BY gl.id'
	)->fetchAll(PDO::FETCH_COLUMN));

	expect($total)->toBe(3)
		->and($page1)->toBe([1, 2])
		->and($page2)->toBe([4])
		->and($untemplated)->toBe([2, 4]);
});
