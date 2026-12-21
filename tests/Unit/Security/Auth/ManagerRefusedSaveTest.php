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

// A form that reports an error must not store the record as well.

namespace CactiManagerRefusedSaveFixture\Assert {
	class NotBlank {
	}

	class Regex {
		public function __construct(string $pattern) {
		}
	}
}

namespace CactiManagerRefusedSaveFixture {
	require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

	class CactiValidator {
		public static function validateInput($value, $name, $constraints, $error) {
			return $value;
		}
	}

	class Redirected extends \RuntimeException {
	}

	function isrv($name) {
		return isset($GLOBALS['refused_save']['request'][$name]);
	}

	function srv($name, $value) {
		$GLOBALS['refused_save']['request'][$name] = $value;
	}

	function gnrv($name, $default = '') {
		return $GLOBALS['refused_save']['request'][$name] ?? $default;
	}

	function grv($name, $default = '') {
		return gnrv($name, $default);
	}

	function gfrv($name) {
		return gnrv($name);
	}

	function get_request_var_post($name) {
		return gnrv($name);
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

	// the group form ends the request after its redirect
	function header($header) {
		throw new Redirected($header);
	}

	beforeAll(function () : void {
		// Start request coverage before the source slice loads so its lines are credited to managers.php.
		require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/managers.php', 'form_save', __NAMESPACE__);
	});

	afterEach(function () : void {
		unset($GLOBALS['refused_save'], $_SESSION['sess_error_fields']);
	});

	/** Submit the form and return the messages raised and the tables written. */
	function submit(array $request, array $duplicate = []) : array {
		$GLOBALS['refused_save']       = ['request' => $request, 'duplicate' => $duplicate, 'messages' => [], 'saved' => []];
		$_SESSION['sess_error_fields'] = [];

		try {
			form_save();
		} catch (Redirected $e) {
			return [$GLOBALS['refused_save']['messages'], $GLOBALS['refused_save']['saved']];
		}

		throw new \RuntimeException('The form did not redirect');
	}

	test('an SNMP receiver with mismatched passphrases is not stored', function (array $change, array $expected) : void {
		$receiver = ['tab' => 'general', 'id' => '4', 'max_log_size' => 31, 'description' => 'NMS', 'hostname' => 'nms', 'snmp_version' => 3,
			'snmp_password'   => 'first', 'snmp_password_confirm' => 'first', 'snmp_priv_passphrase' => 'second', 'snmp_priv_passphrase_confirm' => 'second'];

		expect(submit($change + $receiver))->toBe($expected);
	})->with([
		'matching'                => [[], [[1], ['snmpagent_managers']]],
		'authentication differs'  => [['snmp_password_confirm' => 'other'], [[4], []]],
		'privacy differs'         => [['snmp_priv_passphrase_confirm' => 'other'], [[4], []]],
		'not used by version two' => [['snmp_version' => 2, 'snmp_password_confirm' => 'other'], [[1], ['snmpagent_managers']]],
	]);

	// the hostname reaches snmptrap as its target
	test('an SNMP receiver whose hostname snmptrap could misread is not stored', function (string $hostname, array $expected) : void {
		$receiver = ['tab' => 'general', 'id' => '4', 'max_log_size' => 31, 'description' => 'NMS', 'hostname' => $hostname, 'snmp_version' => 2];

		expect(submit($receiver))->toBe($expected);
	})->with([
		'leading dash'  => ['-nms', [[3], []]],
		'after udp'     => ['udp:-nms', [[3], []]],
		'brackets'      => ['udp6:[-nms]', [[3], []]],
		'space'         => ['nms host', [[3], []]],
		'control'       => ["nms\x01", [[3], []]],
		'inner hyphen'  => ['nms-1', [[1], ['snmpagent_managers']]],
		'transport'     => ['udp:nms', [[1], ['snmpagent_managers']]],
	]);
}
