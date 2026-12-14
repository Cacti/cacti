<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Substitutes a Data Query field into a title with the field length setting
 * holding a number, nothing and text, and prints each title as JSON.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

define('SQL_NO_CACHE', '');

function db_fetch_assoc_prepared($sql, $params = array()) {
	return array(array('field_name' => 'ifName', 'field_value' => 'GigabitEthernet0/1'));
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function stri_replace($find, $replace, $string) {
	return str_ireplace($find, $replace, $string);
}

cacti_fixture_source_function($root . '/lib/variables.php', 'plain_variable_value', '');
cacti_fixture_source_function($root . '/lib/variables.php', 'substitute_snmp_query_data', '');

$result = array();

foreach (array('number' => '7', 'zero' => 0, 'text' => 'abc', 'empty' => '') as $case => $max_chars) {
	$result[$case] = substitute_snmp_query_data('Traffic - |query_ifName|', 1, 1, '1', $max_chars);
}

print json_encode($result);
