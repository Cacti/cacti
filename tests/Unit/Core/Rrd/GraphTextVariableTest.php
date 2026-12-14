<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Graph text may hold several variables and can be searched for them more than
 * once. A value that replaces a variable is plain text, whatever it contains.
 */

namespace GraphTextVariableFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

const SQL_NO_CACHE = '';

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function get_uptime($host) {
	return '';
}

function api_plugin_hook_function($name, $data) {
	$data['string'] = strtr($data['string'], array('|plugin_text|' => 'plugin'));

	return $data;
}

function db_fetch_row_prepared($sql, $params = array()) {
	$host = array('id' => 1, 'description' => 'Router |query_ifDescr| |host_id|', 'snmp_community' => 'a|host_b');

	foreach (array('hostname', 'site_name', 'notes', 'location', 'polling_time', 'avg_time', 'cur_time', 'availability', 'snmp_version', 'snmp_username', 'snmp_password', 'snmp_auth_protocol', 'snmp_priv_passphrase', 'snmp_priv_protocol', 'snmp_context', 'snmp_engine_id', 'snmp_port', 'snmp_timeout', 'snmp_sysDescr', 'snmp_sysObjectID', 'snmp_sysContact', 'snmp_sysLocation', 'snmp_sysName', 'snmp_sysUpTimeInstance', 'ping_retries', 'max_oids', 'external_id') as $column) {
		$host[$column] = '';
	}

	return $host;
}

function db_fetch_cell_prepared($sql, $params = array()) {
	return strpos($sql, 'data_template_data') !== false ? 20 : 1;
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	if (strpos($sql, 'host_snmp_cache') !== false) {
		return array(
			array('field_name' => 'ifAlias', 'field_value' => 'Uplink |query_ifDescr| |input_label|'),
			array('field_name' => 'ifDescr', 'field_value' => 'eth0'),
			array('field_name' => 'left', 'field_value' => 'A |'),
			array('field_name' => 'right', 'field_value' => 'input_snmp_community|'),
		);
	}

	return array(
		array('data_name' => 'label', 'type_code' => '', 'value' => 'Label |input_other| |host_id|'),
		array('data_name' => 'other', 'type_code' => null, 'value' => 'Other'),
		array('data_name' => 'snmp_community', 'type_code' => '', 'value' => 'secret-value'),
		array('data_name' => 'renamed', 'type_code' => 'snmp_password', 'value' => 'secret-value'),
	);
}

beforeAll(function () {
	$root = dirname(__DIR__, 4);

	\cacti_fixture_source_function($root . '/lib/functions.php', 'stri_replace', __NAMESPACE__);

	foreach (array('strip_credential_variables', 'plain_variable_value', 'substitute_host_data', 'substitute_snmp_query_data', 'substitute_data_input_data') as $function) {
		\cacti_fixture_source_function($root . '/lib/variables.php', $function, __NAMESPACE__);
	}

	\cacti_fixture_source_function($root . '/lib/rrd.php', 'rrd_substitute_host_query_data', __NAMESPACE__);
});

test('a value stays text in the helper that inserts it', function () {
	expect(substitute_snmp_query_data('|query_ifAlias|', 1, 1, '1'))->toBe('Uplink query_ifDescr| input_label|')
		->and(substitute_data_input_data('|input_label|', array(), 10, 0, true))->toBe('Label input_other| host_id|')
		->and(substitute_host_data('|host_description|', '|', '|', 1))->toBe('Router query_ifDescr| host_id|');
});

test('graph text is the same however often it is searched', function () {
	$item     = array('local_data_id' => 10, 'snmp_query_id' => 1, 'snmp_index' => '1');
	$graph    = array('host_id' => 1);
	$expected = 'Router query_ifDescr| host_id| / Uplink query_ifDescr| input_label| / Label input_other| host_id| / eth0';
	$once     = rrd_substitute_host_query_data('|host_description| / |query_ifAlias| / |input_label| / |query_ifDescr|', $graph, $item);

	expect($once)->toBe($expected)
		->and(rrd_substitute_host_query_data($once, $graph, $item))->toBe($expected);
});

test('a title still resolves a device variable in an input value', function () {
	expect(substitute_data_input_data('|input_label|', '', 10))->toBe('Label input_other| |host_id|');
});

test('script arguments receive device values as they were entered', function () {
	expect(substitute_host_data('|host_snmp_community|', '|', '|', 1, true))->toBe('a|host_b')
		->and(substitute_host_data('|host_description|', '|', '|', 1, true))->toBe('Router |query_ifDescr| |host_id|')
		->and((string) file_get_contents(dirname(__DIR__, 4) . '/lib/data_query.php'))->toContain("substitute_host_data(\$part, '|', '|', \$host_id, true)");
});

test('comments and horizontal rules use the text that is already resolved', function () {
	$source = (string) file_get_contents(dirname(__DIR__, 4) . '/lib/rrd.php');

	expect($source)->not->toMatch('/(?:rrdtool_resolve_graph_text|rrd_substitute_host_query_data)\(\$graph_variables\[\'(?:text_format|value)\'\]/');
});

test('neighbouring values cannot form a credential variable', function () {
	$item = array('local_data_id' => 10, 'snmp_query_id' => 1, 'snmp_index' => '1');

	expect(rrd_substitute_host_query_data('|query_left||query_right|', array('host_id' => 1), $item))->not->toContain('secret-value')
		->and(substitute_data_input_data('|input_SNMP_community|', '', 10))->toBe('|input_SNMP_community|')
		->and(substitute_data_input_data('|input_renamed|', '', 10))->toBe('|input_renamed|');
});

test('credential variables are removed from visible text', function () {
	expect(strip_credential_variables('[|input_snmp_community|] [|INPUT_SNMP_PASSWORD|] [|host_snmp_community|] |input_label|'))->toBe('[] [] [] |input_label|');

	$functions = (string) file_get_contents(dirname(__DIR__, 4) . '/lib/functions.php');

	expect($functions)->toContain("substitute_data_input_data(strip_credential_variables(\$data['name']), '', \$local_data_id)")
		->toContain("substitute_data_input_data(strip_credential_variables(\$graph['title']), \$graph, 0)");
});

test('only the start of a variable is removed from a value', function ($value, $expected) {
	expect(plain_variable_value($value))->toBe($expected);
})->with(array(
	'plain text'       => array('Uplink a|b | c', 'Uplink a|b | c'),
	'repeated pipes'   => array('||host_id|', 'host_id|'),
	'any case'         => array('|HOST_id| |Query_x|', 'HOST_id| Query_x|'),
	'not a variable'   => array('|hostname| |95:bits:0:max:2|', '|hostname| |95:bits:0:max:2|'),
	'invalid encoding' => array("\xff|host_id|", "\xffhost_id|"),
));

test('other graph text behaves as before', function ($text, $item, $expected) {
	expect(rrd_substitute_host_query_data($text, array('host_id' => 1), $item))->toBe($expected);
})->with(array(
	'repeated'            => array('|query_ifDescr||query_ifDescr| |query_IFDESCR|', array('snmp_query_id' => 1, 'snmp_index' => '1'), 'eth0eth0 eth0'),
	'unknown'             => array('|query_unknown| 5|6 |query_', array('snmp_query_id' => 1, 'snmp_index' => '1'), '|query_unknown| 5|6 |query_'),
	'no data query'       => array('|query_ifDescr|', array(), '|query_ifDescr|'),
	'no Data Source'      => array('|input_label|', array(), '|input_label|'),
	'plugin variable'     => array('|plugin_text| |query_ifDescr|', array('snmp_query_id' => 1, 'snmp_index' => '1'), 'plugin eth0'),
	'credential variable' => array('[|host_snmp_community|] |query_ifDescr|', array('snmp_query_id' => 1, 'snmp_index' => '1'), '[] eth0'),
));

test('an input value with a length limit is shortened', function () {
	expect(substitute_data_input_data('|input_label|', array(), 10, 5))->toBe('Label');
});
