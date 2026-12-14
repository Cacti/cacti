<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A data query XML file can build an index from another field (rewrite_index)
 * and translate a value (rewrite_value).
 */

namespace DataQueryRewriteFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function __esc($text) {
	return $text;
}

function debug_log_insert($type, $text) {
}

function db_qstr($value) {
	return "'" . addslashes($value) . "'";
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	return $GLOBALS['dq_rewrite_cache'][$params[2]] ?? array();
}

beforeAll(function () {
	foreach (array('data_query_rewrite_indexes', 'rewrite_snmp_enum_value') as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/data_query.php', $function, __NAMESPACE__);
	}
});

beforeEach(function () {
	unset($GLOBALS['data_query_rewrite_indexes_cache']);

	$GLOBALS['dq_rewrite_cache'] = array(
		'port' => array(array('snmp_index' => '1', 'field_value' => '5'), array('snmp_index' => '2', 'field_value' => '6')),
		'slot' => array(array('snmp_index' => '1', 'field_value' => '8'), array('snmp_index' => '2', 'field_value' => '9')),
	);
});

test('an index is built from the values of other fields', function () {
	$errors = array();

	expect(data_query_rewrite_indexes($errors, 1, 1, '|query_slot|.|query_port|.|index|', array('a' => '1', 'b' => '2')))
		->toBe(array(1 => '8.5.1', 2 => '9.6.2'))
		->and($errors)->toBe(array());
});

test('a field without values is reported by its name', function () {
	$errors = array();

	data_query_rewrite_indexes($errors, 1, 1, '|query_other|', array('a' => '1'));

	expect($errors[0])->toBe(" field 'other' was not found either in cache nor in DB");
});

test('a field that returned nothing in this run does not use the values of the last run', function () {
	$errors = array();

	expect(data_query_rewrite_indexes($errors, 1, 1, '|query_port|', array('a' => '1'), array('port')))->toBe(array())
		->and($errors[0])->toBe(" field 'port' was not found either in cache nor in DB");
});

test('a value is translated by its match', function ($match, $replace, $value, $expected) {
	rewrite_snmp_enum_value(null);

	expect(rewrite_snmp_enum_value('field', $value, array(array('match' => $match, 'replace' => $replace))))->toBe($expected);
})->with(array(
	'expression matches'        => array('REGEXP:^up$', '1', 'up', '1'),
	'expression does not match' => array('REGEXP:^up$', '1', 'down', 'down'),
	'expression without case'   => array('REGEXPNC:^up$', '1', 'UP', '1'),
	'plain text'                => array('up', '1', 'up', '1'),
	'plain text with a slash'   => array('Gi0/1', 'uplink', 'Gi0/1', 'uplink'),
	'plain text with brackets'  => array('unknown (0)', '0', 'unknown (0)', '0'),
	'text that is no pattern'   => array('half (open', '0', 'half (open', '0'),
	'plain text as a pattern'   => array('up.*', '1', 'upper', '1'),
));
