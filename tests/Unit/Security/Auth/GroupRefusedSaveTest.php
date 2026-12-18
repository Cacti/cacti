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

namespace CactiGroupRefusedSaveFixture\Assert {
	class NotBlank {
	}

	class Regex {
		public function __construct(string $pattern) {
		}
	}
}

namespace CactiGroupRefusedSaveFixture {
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

	function gnrv($name, $default = '') {
		return $GLOBALS['refused_save']['request'][$name] ?? $default;
	}

	function grv($name, $default = '') {
		return gnrv($name, $default);
	}

	function gfrv($name) {
		return gnrv($name);
	}

	function cacti_sizeof($value) {
		return is_countable($value) ? count($value) : 0;
	}

	function db_fetch_row_prepared($sql, $params = []) {
		return $GLOBALS['refused_save']['duplicate'];
	}

	function db_fetch_assoc($sql) {
		return [];
	}

	function api_plugin_hook_function($name, $data = []) {
		return $data;
	}

	function reset_group_perms($id) {
	}

	function __($text) {
		return $text;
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

	function csrf_require_post() {
	}

	// the group form ends the request after its redirect
	function header($header) {
		throw new Redirected($header);
	}

	beforeAll(function () : void {
		// Start request coverage before the source slice loads so its lines are credited to user_group_admin.php.
		require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
		require_once dirname(__DIR__, 4) . '/include/global_constants.php';
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/user_group_admin.php', 'form_save', __NAMESPACE__);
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

	test('a group with the name of another group is not stored', function () : void {
		$group = ['save_component_group' => '1', 'id' => '4', 'name' => 'Operators'];

		expect(submit($group, ['id' => 9]))->toBe([['group_exists'], []])
			->and(submit($group))->toBe([[1], ['user_auth_group']]);
	});
}
