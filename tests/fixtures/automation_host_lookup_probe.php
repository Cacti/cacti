<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Runs the device lookups of lib/api_automation_tools.php against a small
 * in-memory host table, in its own process so the database function stubs do
 * not collide with lib/database.php in a shared test run.
 *
 * The stubs follow the two filters the lookups rely on: a "deleted = ''"
 * condition keeps only rows that are not soft-deleted, and ORDER BY ... id
 * returns the lowest id first.
 */

$queries = array();
$hosts   = array(
	array('id' => '4', 'description' => 'edge', 'hostname' => '192.0.2.1', 'host_template_id' => '0', 'deleted' => ''),
	array('id' => '9', 'description' => 'edge', 'hostname' => '192.0.2.1', 'host_template_id' => '3', 'deleted' => ''),
	array('id' => '2', 'description' => 'core', 'hostname' => '192.0.2.2', 'host_template_id' => '3', 'deleted' => 'on'),
	array('id' => '6', 'description' => 'core', 'hostname' => '192.0.2.2', 'host_template_id' => '3', 'deleted' => ''),
	array('id' => '5', 'description' => 'plain', 'hostname' => '192.0.2.3', 'host_template_id' => '0', 'deleted' => ''),
);

/**
 * Applies the filters and ordering of a lookup query to the in-memory hosts.
 *
 * @param string $sql    SQL text of the lookup.
 * @param array  $params Bound template ids.
 *
 * @return array Matching host rows.
 */
function probe_select($sql, $params) {
	global $hosts, $queries;

	$queries[] = array($sql, $params);
	$rows      = array();

	foreach ($hosts as $host) {
		if (strpos($sql, "deleted = ''") !== false && $host['deleted'] !== '') {
			continue;
		}

		if ($params && !in_array((int) $host['host_template_id'], $params, true)) {
			continue;
		}

		$rows[] = $host;
	}

	$order = strpos($sql, 'ORDER BY h.description') !== false ? 'description' : 'hostname';

	usort($rows, function ($a, $b) use ($order) {
		return array($a[$order], (int) $a['id']) <=> array($b[$order], (int) $b['id']);
	});

	return $rows;
}

/**
 * Stand-in for db_fetch_assoc().
 *
 * @param string $sql SQL text.
 *
 * @return array Rows.
 */
function db_fetch_assoc($sql) {
	return probe_select($sql, array());
}

/**
 * Stand-in for db_fetch_assoc_prepared().
 *
 * @param string $sql    SQL text.
 * @param array  $params Bound parameters.
 *
 * @return array Rows.
 */
function db_fetch_assoc_prepared($sql, $params = array()) {
	return probe_select($sql, $params);
}

/**
 * Stand-in for cacti_sizeof().
 *
 * @param mixed $value Value to count.
 *
 * @return int Number of elements.
 */
function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

require_once dirname(__DIR__, 2) . '/lib/api_automation_tools.php';

$all = getHostsByDescription();
$tpl = getHostsByDescription(array(3));
$adr = getAddresses();

print json_encode(array(
	'descriptions'          => $all,
	'descriptions_template' => $tpl,
	'addresses'             => $adr,
	'queries'               => $queries,
));
