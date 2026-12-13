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
 * Issue #9375: getHostsByDescription() joined host_template, which dropped
 * every device with host_template_id = 0 (None), so cli/add_device.php did not
 * see them and created duplicates. Devices that share a description or an
 * address also resolved to whichever row came last.
 *
 * The database layer is replaced by stubs that record the SQL and return
 * canned rows, so the helpers run in-process.
 */

$GLOBALS['host_lookup_rows']    = array();
$GLOBALS['host_lookup_queries'] = array();

if (!function_exists('cacti_sizeof')) {
	function cacti_sizeof($value) {
		return is_array($value) ? count($value) : 0;
	}
}

if (!function_exists('db_fetch_assoc')) {
	function db_fetch_assoc($sql) {
		$GLOBALS['host_lookup_queries'][] = array($sql, array());

		return $GLOBALS['host_lookup_rows'];
	}
}

if (!function_exists('db_fetch_assoc_prepared')) {
	function db_fetch_assoc_prepared($sql, $params = array()) {
		$GLOBALS['host_lookup_queries'][] = array($sql, $params);

		return $GLOBALS['host_lookup_rows'];
	}
}

require_once dirname(__DIR__, 4) . '/lib/api_automation_tools.php';

beforeEach(function () {
	$GLOBALS['host_lookup_rows']    = array();
	$GLOBALS['host_lookup_queries'] = array();
});

test('device description lookup does not drop devices without a template (#9375)', function () {
	getHostsByDescription();

	expect($GLOBALS['host_lookup_queries'][0][0])->not->toContain('host_template AS ht');
});

test('device description lookup filters on the device template id (#9375)', function () {
	getHostsByDescription(array(2, 3));

	expect($GLOBALS['host_lookup_queries'][0][0])->toContain('h.host_template_id IN (?, ?)')
		->and($GLOBALS['host_lookup_queries'][0][1])->toBe(array(2, 3));
});

test('duplicate descriptions resolve to the lowest device id (#9375)', function () {
	$GLOBALS['host_lookup_rows'] = array(
		array('id' => '4', 'description' => 'edge'),
		array('id' => '9', 'description' => 'edge'),
		array('id' => '5', 'description' => 'core'),
	);

	expect(getHostsByDescription())->toBe(array('edge' => '4', 'core' => '5'));
});

test('duplicate addresses resolve to the lowest device id (#9375)', function () {
	$GLOBALS['host_lookup_rows'] = array(
		array('id' => '3', 'hostname' => '192.0.2.7'),
		array('id' => '8', 'hostname' => '192.0.2.7'),
	);

	expect(getAddresses())->toBe(array('192.0.2.7' => '3'));
});
