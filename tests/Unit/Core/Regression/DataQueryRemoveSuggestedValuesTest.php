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
 * data_query_remove() in data_queries.php deletes a data query and the rows
 * that belong to it.  The suggested values of its graph template
 * associations (snmp_query_graph_sv and snmp_query_graph_rrd_sv) must go
 * with it, or they are left behind as orphans.
 *
 * The real function is loaded through SourceSlice into this namespace, where
 * the database calls it makes run against an in-memory sqlite database.
 */

namespace CactiDataQueryRemoveTest;

use PDO;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

cacti_fixture_source_function(dirname(__DIR__, 4) . '/data_queries.php', 'data_query_remove', __NAMESPACE__);

function db_fetch_assoc_prepared($sql, $params = array()) {
	$statement = $GLOBALS['data_query_remove_db']->prepare($sql);
	$statement->execute($params);

	return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function db_execute_prepared($sql, $params = array()) {
	return $GLOBALS['data_query_remove_db']->prepare($sql)->execute($params);
}

function cacti_sizeof($array) {
	return is_countable($array) ? count($array) : 0;
}

function update_replication_crc($poller_id, $variable) {
}

// data query 1 (associations 10 and 11) is removed, data query 2 (association 20) is kept
const SEED = '
	CREATE TABLE snmp_query (id INTEGER);
	CREATE TABLE snmp_query_graph (id INTEGER, snmp_query_id INTEGER);
	CREATE TABLE snmp_query_graph_rrd (snmp_query_graph_id INTEGER);
	CREATE TABLE snmp_query_graph_rrd_sv (snmp_query_graph_id INTEGER);
	CREATE TABLE snmp_query_graph_sv (snmp_query_graph_id INTEGER);
	CREATE TABLE host_template_snmp_query (snmp_query_id INTEGER);
	CREATE TABLE host_snmp_query (snmp_query_id INTEGER);
	CREATE TABLE host_snmp_cache (snmp_query_id INTEGER);
	INSERT INTO snmp_query VALUES (1), (2);
	INSERT INTO snmp_query_graph VALUES (10, 1), (11, 1), (20, 2);
	INSERT INTO snmp_query_graph_rrd VALUES (10), (11), (20);
	INSERT INTO snmp_query_graph_rrd_sv VALUES (10), (11), (20);
	INSERT INTO snmp_query_graph_sv VALUES (10), (11), (20);
	INSERT INTO host_template_snmp_query VALUES (1), (2);
	INSERT INTO host_snmp_query VALUES (1), (2);
	INSERT INTO host_snmp_cache VALUES (1), (2);
';

const REMAINING = array(
	'snmp_query'               => 'SELECT id FROM snmp_query ORDER BY id',
	'snmp_query_graph'         => 'SELECT snmp_query_id FROM snmp_query_graph ORDER BY snmp_query_id',
	'snmp_query_graph_rrd'     => 'SELECT snmp_query_graph_id FROM snmp_query_graph_rrd ORDER BY snmp_query_graph_id',
	'snmp_query_graph_rrd_sv'  => 'SELECT snmp_query_graph_id FROM snmp_query_graph_rrd_sv ORDER BY snmp_query_graph_id',
	'snmp_query_graph_sv'      => 'SELECT snmp_query_graph_id FROM snmp_query_graph_sv ORDER BY snmp_query_graph_id',
	'host_template_snmp_query' => 'SELECT snmp_query_id FROM host_template_snmp_query ORDER BY snmp_query_id',
	'host_snmp_query'          => 'SELECT snmp_query_id FROM host_snmp_query ORDER BY snmp_query_id',
	'host_snmp_cache'          => 'SELECT snmp_query_id FROM host_snmp_cache ORDER BY snmp_query_id',
);

function seed() : PDO {
	$db = new PDO('sqlite::memory:');
	$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
	$db->exec(SEED);

	return $db;
}

function remaining(PDO $db) : array {
	$left = array();

	foreach (REMAINING as $table => $query) {
		$left[$table] = array_map('intval', $db->query($query)->fetchAll(PDO::FETCH_COLUMN));
	}

	return $left;
}

test('removing a data query removes the suggested values of its graph associations', function () {
	$GLOBALS['data_query_remove_db'] = seed();

	data_query_remove(1);

	$left = remaining($GLOBALS['data_query_remove_db']);

	expect($left['snmp_query_graph_sv'])->toBe(array(20))
		->and($left['snmp_query_graph_rrd_sv'])->toBe(array(20));
});

test('removing a data query still removes its other rows and keeps other data queries', function () {
	$GLOBALS['data_query_remove_db'] = seed();

	data_query_remove(1);

	expect(remaining($GLOBALS['data_query_remove_db']))->toBe(array(
		'snmp_query'               => array(2),
		'snmp_query_graph'         => array(2),
		'snmp_query_graph_rrd'     => array(20),
		'snmp_query_graph_rrd_sv'  => array(20),
		'snmp_query_graph_sv'      => array(20),
		'host_template_snmp_query' => array(2),
		'host_snmp_query'          => array(2),
		'host_snmp_cache'          => array(2),
	));
});
