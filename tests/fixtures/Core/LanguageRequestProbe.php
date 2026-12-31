<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

/*
 * Loads include/global_languages.php with a language request and prints the
 * User Settings it stored. argv[1] is the forced language, or empty, argv[2] the
 * signed in user id and argv[3] the guest_user setting. User 3 is 'guest'.
 */
$root = dirname(__DIR__, 3);

require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

define('CACTI_PATH_BASE', $root);
define('CACTI_PATH_INCLUDE', $root . '/include');
define('CACTI_LANGUAGE_HANDLER_DEFAULT', 0);
define('CACTI_LANGUAGE_HANDLER_PHPGETTEXT', 1);
define('CACTI_LANGUAGE_HANDLER_MOTRANSLATOR', 3);
define('SESS_USER_LANGUAGE', 'sess_user_language');
define('SESS_USER_ID', 'sess_user_id');

$config   = ['base_path' => $root, 'include_path' => $root . '/include', 'i18n_force_language' => $argv[1] ?? ''];
$_REQUEST = ['language' => 'de-DE'];
$_SESSION = [SESS_USER_ID => (int) ($argv[2] ?? 5)];
$guest    = $argv[3] ?? '';
$stored   = [];

function read_config_option($name, $force = false) {
	return match ($name) {
		'i18n_language_support' => '1',
		'guest_user'            => $GLOBALS['guest'],
		default                 => '',
	};
}

function db_fetch_cell_prepared($sql, $params = []) {
	foreach ([3 => 'guest', 5 => 'alice'] as $id => $username) {
		if ($params[0] === $username || (string) $params[1] === (string) $id) {
			return $id;
		}
	}

	return false;
}

function set_user_setting($name, $value) {
	$GLOBALS['stored'][$name] = $value;
}

function read_user_setting($name, $default = false) {
	return $default;
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function cacti_count($value) {
	return cacti_sizeof($value);
}

function db_fetch_assoc($sql, $log = true) {
	return [];
}

function db_fetch_cell($sql, $col = '', $log = true) {
	return false;
}

function db_table_exists($table, $log = true) {
	return false;
}

function grv($name, $default = '') {
	return $_REQUEST[$name] ?? $default;
}

function isempty_request_var($name) {
	return empty($_REQUEST[$name]);
}

function set_request_var($name, $value) {
	$_REQUEST[$name] = $value;
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = 0) {
}

function cacti_strtoupper($string) {
	return strtoupper((string) $string);
}

function cacti_strtolower($string) {
	return strtolower((string) $string);
}

register_shutdown_function(static function () : void {
	print json_encode($GLOBALS['stored']);
});

cacti_fixture_source_function($root . '/lib/functions.php', 'get_guest_account', '');

require $root . '/include/global_languages.php';
