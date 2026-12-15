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

namespace CactiManagerRefusedSaveFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function csrf_require_post() {
}

function isset_request_var($name) {
	return isset($GLOBALS['refused_save']['request'][$name]);
}

function set_request_var($name, $value) {
	$GLOBALS['refused_save']['request'][$name] = $value;
}

function get_nfilter_request_var($name, $default = '') {
	return isset($GLOBALS['refused_save']['request'][$name]) ? $GLOBALS['refused_save']['request'][$name] : $default;
}

function form_snmp_secret_value($field_name, $table, $record_id) {
	return (string) get_nfilter_request_var($field_name);
}

function get_filter_request_var($name) {
	return get_nfilter_request_var($name);
}

function get_request_var($name) {
	return get_nfilter_request_var($name);
}

function form_input_validate($value, $name, $pattern, $allow_empty, $error) {
	return $value;
}

function raise_message($id) {
	$GLOBALS['refused_save']['messages'][] = $id;
}

function is_error_message() {
	return !empty($_SESSION['sess_error_fields']);
}

function sql_save($save, $table) {
	$GLOBALS['refused_save']['saved'][] = $table;

	return 5;
}

function header($header) {
}

beforeAll(function () {
	// Start request coverage before the source slice loads so its lines are credited to managers.php.
	require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/managers.php', 'form_save', __NAMESPACE__);
});

afterEach(function () {
	unset($GLOBALS['refused_save'], $_SESSION['sess_error_fields']);
});

test('an SNMP receiver with mismatched passphrases is not stored', function ($change, $messages, $saved) {
	$GLOBALS['refused_save'] = array(
		'request'  => $change + array('tab' => 'general', 'id' => '4', 'max_log_size' => 31, 'description' => 'NMS', 'hostname' => 'nms', 'snmp_version' => 3,
			'snmp_password' => 'first', 'snmp_password_confirm' => 'first', 'snmp_priv_passphrase' => 'second', 'snmp_priv_passphrase_confirm' => 'second'),
		'messages' => array(),
		'saved'    => array()
	);
	$_SESSION['sess_error_fields'] = array();

	form_save();

	expect($GLOBALS['refused_save']['messages'])->toBe($messages)
		->and($GLOBALS['refused_save']['saved'])->toBe($saved);
})->with(array(
	'matching'                => array(array(), array(1), array('snmpagent_managers')),
	'authentication differs'  => array(array('snmp_password_confirm' => 'other'), array(4), array()),
	'privacy differs'         => array(array('snmp_priv_passphrase_confirm' => 'other'), array(4), array()),
	'not used by version two' => array(array('snmp_version' => 2, 'snmp_password_confirm' => 'other'), array(1), array('snmpagent_managers'))
));
