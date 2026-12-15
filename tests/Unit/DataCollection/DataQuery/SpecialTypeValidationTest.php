<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace SpecialTypeValidationTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 4) . '/include/global_constants.php';

function api_plugin_hook_function($name, $param = null) {
	return $param;
}

\cacti_fixture_source_block(dirname(__DIR__, 4) . '/include/global_form.php', __NAMESPACE__, '/(if \(!defined\(\'VALID_HOST_FIELDS\'\)\) \{.*?\n\})/s');

function __($text, ...$args) {
	return vsprintf($text, $args);
}

function is_error_message() {
	return false;
}

function raise_message($id, $message = '', $level = 0) {
	$GLOBALS['special_type_messages'][] = $message;
}

/**
 * Run the special type check of the data input field save.
 *
 * @param string $data_name    The field name
 * @param string $type_code    The special type code that was posted
 * @param string $input_output Whether the field is an input or an output
 *
 * @return array The messages and the fields marked as wrong
 */
function special_type_check($data_name, $type_code, $input_output = 'in') {
	$GLOBALS['special_type_messages'] = array();
	$session                          = $_SESSION ?? array();
	$_SESSION                         = array();

	\cacti_fixture_source_block(
		dirname(__DIR__, 4) . '/data_input.php',
		__NAMESPACE__,
		'#(if \(!is_error_message\(\) && \$save\[\'input_output\'\] == \'in\'.*?\n\t\t\}\n)#s',
		array('save' => array('data_name' => $data_name, 'type_code' => $type_code, 'input_output' => $input_output))
	);

	$fields   = array_keys($_SESSION['sess_error_fields'] ?? array());
	$_SESSION = $session;

	return array($GLOBALS['special_type_messages'], $fields);
}

test('a host field without a special type code is refused', function ($data_name) {
	expect(special_type_check($data_name, ''))
		->toBe(array(array('Input field <' . $data_name . '> requires Special Type Code "' . $data_name . '".'), array('type_code')));
})->with(array('hostname', 'snmp_community', 'host_id', 'HOSTNAME'));

test('other fields need no special type code', function ($data_name, $type_code, $input_output) {
	expect(special_type_check($data_name, $type_code, $input_output))->toBe(array(array(), array()));
})->with(array(
	'the code is given'      => array('hostname', 'hostname', 'in'),
	'a name of its own'      => array('volume', '', 'in'),
	'part of a host field'   => array('hostname_alias', '', 'in'),
	'an output field'        => array('hostname', '', 'out'),
));
