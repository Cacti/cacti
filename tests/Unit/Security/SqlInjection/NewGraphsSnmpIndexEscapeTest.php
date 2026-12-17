<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * GHSA-j3px-vw6r-g25x: snmp_index is stored host_snmp_cache data interpolated
 * raw into an IN() list in graphs_new.php. Both the first-item and the
 * subsequent-item branches must quote/escape it via db_qstr().
 */

$root = dirname(__DIR__, 4);

test('New Graphs binds snmp_index in the IN() pivot instead of concatenating it', function () use ($root) {
	$source = file_get_contents($root . '/graphs_new.php');

	expect($source)->toContain("\$sql_params = array_column(\$indexes, 'snmp_index');")
		->and($source)->toContain("' AND snmp_index IN(' . implode(', ', array_fill(0, cacti_sizeof(\$sql_params), '?')) . ')'")
		// neither the raw value nor an escaped copy may be concatenated into the list
		->and($source)->not->toContain("\" AND snmp_index IN('\" . \$index['snmp_index']")
		->and($source)->not->toContain("db_qstr(\$index['snmp_index'])");
});
