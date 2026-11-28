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

test('the orphan filter counts and pages each qualifying graph once', function () {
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

	$source = file_get_contents(dirname(__DIR__, 4) . '/graphs.php');
	expect(preg_match('/\$orphan_join = "([^"]+)";/', $source, $match))->toBe(1);

	$from = ' FROM graph_local AS gl ' . str_replace('$sql_where2', '', $match[1]);
	$list = 'SELECT gl.id' . $from . ' ORDER BY gl.id LIMIT 2 OFFSET ';

	expect((int) $db->query('SELECT COUNT(*)' . $from)->fetchColumn())->toBe(3)
		->and(array_map('intval', $db->query($list . '0')->fetchAll(PDO::FETCH_COLUMN)))->toBe([1, 2])
		->and(array_map('intval', $db->query($list . '2')->fetchAll(PDO::FETCH_COLUMN)))->toBe([4]);
});
