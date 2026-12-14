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
 * An SNMPv3 session that cannot be configured makes cacti_snmp_session() return
 * false with a fixed message, and test_data_source() then reports the data
 * source as failing for both SNMP data input types. The extension answers the
 * setSecurity() call; only the database and the data query definition are
 * replaced.
 */

namespace CactiSnmpSessionSetupFailureFixture;

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$snmp_auth_protocols = ['SHA' => 'SHA'];
$snmp_priv_protocols = ['AES' => 'AES'];
$config              = ['php_snmp_support' => true, 'library_path' => dirname(__DIR__, 3) . '/lib', 'include_path' => dirname(__DIR__, 3) . '/include'];

foreach (['SQL_NO_CACHE' => '', 'DATA_INPUT_TYPE_SCRIPT' => 1, 'DATA_INPUT_TYPE_SNMP' => 2, 'DATA_INPUT_TYPE_SNMP_QUERY' => 3,
	'DATA_INPUT_TYPE_SCRIPT_QUERY' => 4, 'DATA_INPUT_TYPE_PHP_SCRIPT_SERVER' => 5, 'DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER' => 6] as $name => $value) {
	if (!defined($name)) {
		define($name, $value);
	}
}

require_once dirname(__DIR__, 3) . '/lib/snmp.php';

if (!class_exists('SNMP')) {
	throw new \RuntimeException('The SNMP extension is required');
}

$GLOBALS['fixture_type_id'] = DATA_INPUT_TYPE_SNMP;

/**
 * Discard the data source debug trace.
 *
 * @param mixed ...$arguments The trace label and value
 *
 * @return void
 */
function dsv_log(...$arguments): void {
}

/**
 * Return no configured options, so the native session defaults apply.
 *
 * @param string $name  The option name
 * @param bool   $force Unused; matches the production signature
 *
 * @return string
 */
function read_config_option($name, $force = false) {
	return '';
}

/**
 * Return an active data input of the type under test, or an SNMPv3 device.
 *
 * @param string $sql    The query
 * @param array  $params The bound parameters
 *
 * @return array
 */
function db_fetch_row_prepared($sql, $params = []) {
	if (strpos($sql, 'data_template_data') !== false) {
		return ['id' => 1, 'type_id' => $GLOBALS['fixture_type_id'], 'data_template_data_id' => 5, 'data_template_id' => 3, 'active' => 'on', 'rrd_step' => 300, 'name' => 'fixture'];
	}

	return [
		'id'                   => 2,
		'hostname'             => '192.0.2.1',
		'snmp_community'       => '',
		'snmp_version'         => '3',
		'snmp_username'        => 'probe',
		'snmp_password'        => $GLOBALS['fixture_auth_pass'],
		'snmp_auth_protocol'   => 'SHA',
		'snmp_priv_passphrase' => $GLOBALS['fixture_priv_pass'],
		'snmp_priv_protocol'   => 'AES',
		'snmp_context'         => '',
		'snmp_engine_id'       => '',
		'snmp_port'            => 161,
		'snmp_timeout'         => 100,
		'ping_retries'         => 0,
		'max_oids'             => 10,
		'snmp_oid'             => '.1.3.6.1.2.1.1.1.0',
	];
}

/**
 * Return one query output for the data query type, and no field overrides.
 *
 * @param string $sql    The query
 * @param array  $params The bound parameters
 *
 * @return array
 */
function db_fetch_assoc_prepared($sql, $params = []) {
	if (strpos($sql, 'snmp_query_graph_rrd') !== false) {
		return [['snmp_field_name' => 'ifDescr', 'data_template_rrd_id' => 7]];
	}

	return [];
}

/**
 * Return no output type for the data template.
 *
 * @param int $data_template_data_id The data template data id
 *
 * @return array
 */
function data_query_field_list($data_template_data_id) {
	return [];
}

/**
 * Return a data query definition with one OID field.
 *
 * @param int $snmp_query_id The data query id
 *
 * @return array
 */
function get_data_query_array($snmp_query_id) {
	return ['fields' => ['ifDescr' => ['oid' => '.1.3.6.1.2.1.2.2.1.2']]];
}

/**
 * Fail the case when a condition does not hold.
 *
 * @param bool   $condition The condition
 * @param string $message   The failure description
 *
 * @return void
 */
function check(bool $condition, string $message): void {
	if (!$condition) {
		throw new \RuntimeException($message);
	}
}

// the slice loader does not import a class named after the error suppression operator
class_alias('CactiSnmpNativeSession', __NAMESPACE__ . '\\CactiSnmpNativeSession');

foreach (['cacti_snmp_session', 'cacti_snmp_session_call'] as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/snmp.php', $function, __NAMESPACE__);
}

foreach (['cacti_sizeof', 'array_rekey', 'is_hexadecimal', 'strip_alpha', 'prepare_validate_result', 'test_data_source'] as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/functions.php', $function, __NAMESPACE__);
}


$results = [];

foreach (['authentication' => ['aShort7', 'privpass1'], 'privacy' => ['authpass1', 'pShort7']] as $case => $pass_phrases) {
	[$GLOBALS['fixture_auth_pass'], $GLOBALS['fixture_priv_pass']] = $pass_phrases;

	foreach (['snmp' => DATA_INPUT_TYPE_SNMP, 'snmp_query' => DATA_INPUT_TYPE_SNMP_QUERY] as $label => $type_id) {
		$GLOBALS['fixture_type_id'] = $type_id;
		$GLOBALS['snmp_error']      = '';
		$handled                    = [];

		set_error_handler(static function (int $level, string $message) use (&$handled): bool {
			$handled[] = $message;

			return true;
		});

		try {
			$result = test_data_source(3, 2, 9, '1');
		} finally {
			restore_error_handler();
		}

		check($result === false, "A refused $case session fails the $label data source test");
		check($handled === [], "A refused $case session raised a warning for the $label data source test");
		check(strpos($GLOBALS['snmp_error'], 'were rejected') !== false, "A refused $case session left no fixed message for the $label data source test");
		check(strpos($GLOBALS['snmp_error'], $pass_phrases[0]) === false && strpos($GLOBALS['snmp_error'], $pass_phrases[1]) === false, "The message for the refused $case session names a value");

		$results[$case][$label] = $result;
	}
}

print json_encode($results);
