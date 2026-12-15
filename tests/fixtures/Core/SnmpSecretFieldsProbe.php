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
 * Runs the unchanged SNMPv3 secret field helpers of lib/html_form.php, or the
 * block of host_edit() that applies them, for the scenario in the JSON
 * argument. Prints the result, the form fields and the statements run.
 *
 *   php SnmpSecretFieldsProbe.php '{"call":"value","args":["snmp_password","host",7],"request":{}}'
 */

namespace CactiSnmpSecretFieldsProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
$root     = dirname(__DIR__, 3);

$GLOBALS['snmp_secret'] = array('request' => $scenario['request'] ?? array(), 'stored' => array(7 => 'stored-pass'), 'sql' => array());

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['snmp_secret']['request'][$name] ?? $default;
}

function isset_request_var($name) {
	return isset($GLOBALS['snmp_secret']['request'][$name]);
}

function db_fetch_cell_prepared($sql, $params = array()) {
	$GLOBALS['snmp_secret']['sql'][] = array(preg_replace('/\s+/', ' ', trim($sql)), $params);

	return $GLOBALS['snmp_secret']['stored'][$params[0]] ?? false;
}

function read_config_option($name, $force = false) {
	return 'default-' . $name;
}

function form_input_validate($value, $field_name, $regexp, $allow_nulls, $custom_message = 3) {
	$GLOBALS['snmp_secret']['errors'][] = $field_name;

	return $value;
}

foreach (array('form_secret_value', 'form_snmp_secret_fields', 'form_snmp_secret_value') as $function) {
	\cacti_fixture_source_function($root . '/lib/html_form.php', $function, __NAMESPACE__);
}

$fields = $scenario['fields'] ?? array();
$result = null;

switch ($scenario['call']) {
	case 'fields':
		form_snmp_secret_fields($fields, $scenario['record']);

		break;
	case 'value':
		$result = form_snmp_secret_value(...$scenario['args']);

		break;
	case 'host_edit':
		/* the Device form hides the passphrases of the device it draws */
		$vars   = \cacti_fixture_source_block($root . '/host.php', __NAMESPACE__,
			'/^(\t\/\* the SNMPv3 passphrases are not written into the page[^\n]*\n\tform_snmp_secret_fields\(\$fields_host_edit[^\n]*\n)/m',
			array('fields_host_edit' => $fields, 'host' => $scenario['host']));
		$fields = $vars['fields_host_edit'];

		break;
}

print json_encode(array('result' => $result, 'fields' => $fields, 'sql' => $GLOBALS['snmp_secret']['sql'], 'errors' => $GLOBALS['snmp_secret']['errors'] ?? array()));
