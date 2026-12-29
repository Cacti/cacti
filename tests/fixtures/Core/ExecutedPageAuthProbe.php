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
 * Runs the real include/auth.php for one simulated request and prints
 * PROBE_ALLOWED_REACHED when it lets the page continue.
 */

if (PHP_SAPI !== 'cli') {
	exit(1);
}

$root     = dirname(__DIR__, 3);
$scenario = json_decode((string) base64_decode($argv[1] ?? '', true), true, 8, JSON_THROW_ON_ERROR);

require_once $root . '/tests/Helpers/SourceSlice.php';

define('OPER_MODE_NATIVE', 0);
define('OPER_MODE_RESKIN', 1);
define('CACTI_VERSION', '1.2.32');
define('COPYRIGHT_YEARS_SHORT', '2004-2026');
define('CACTI_LOCALE', 'en-US');

$config = ['base_path' => $root, 'url_path' => '/cacti/', 'is_web' => true, 'cacti_db_version' => '1.2.32'];

$plugins_integrated        = [];
$user_auth_realm_filenames = [
	'index.php'               => 8,
	'settings.php'            => 15,
	'monitor.php'             => 105,
	'about.php'               => -1,
	'logout.php'              => -1,
	'auth_changepassword.php' => -1,
];

$_SERVER['SCRIPT_FILENAME'] = $scenario['script_filename'];
$_SERVER['SCRIPT_NAME']     = $scenario['script_name'];
$_SERVER['HTTP_USER_AGENT'] = 'Test';
$_SESSION                   = empty($scenario['signed_out']) ? ['sess_user_id' => 1] : [];

if (!empty($scenario['auth_text'])) {
	$auth_text = true;
}

function __($text, ...$args) {
	return $text;
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function check_reset_no_authentication(&$auth_method) {
}

function read_config_option($name, $force = false) {
	return $name === 'auth_method' ? 1 : '';
}

function is_install_needed() {
	return false;
}

function check_auth_cookie() {
	return false;
}

function get_guest_account() {
	return 0;
}

function auth_password_change_pending($user_id) {
	return false;
}

function auth_session_revoked($user_id) {
	return false;
}

function auth_clear_session_caches() {
}

function db_table_exists($table) {
	return false;
}

function db_fetch_assoc_prepared($sql, $params = []) {
	return [];
}

function db_fetch_row_prepared($sql, $params = []) {
	return ['id' => 1, 'username' => 'admin', 'enabled' => 'on'];
}

function db_fetch_cell_prepared($sql, $params = [], $col = '', $log = true) {
	global $scenario;

	if (str_contains($sql, 'FROM plugin_config')) {
		return '1';
	}

	if (str_contains($sql, 'FROM plugin_realms')) {
		return 'monitor';
	}

	// the user lacks the settings realm when the scenario says so
	if (str_contains($sql, 'FROM user_auth_realm')) {
		return end($params) == 15 && !empty($scenario['deny_user']) ? 0 : 1;
	}

	return false;
}

function raise_ajax_permission_denied() {
}

function validate_redirect_url($url, $default = '') {
	return $default;
}

function html_common_header($title) {
}

function get_locale_direction() {
	return 'ltr';
}

class CactiSecureHeaders {
	public static function getNonceAttribute() {
		return '';
	}
}

foreach (['resolve_executed_script', 'get_page_scripts', 'get_executed_script', 'get_current_page'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}

require_once $root . '/lib/plugins.php';

$source    = (string) file_get_contents($root . '/include/auth.php');
$source    = str_replace("require_once('global.php');", '// loaded by the probe', $source, $replaced);
$source    = str_replace("include_once('global_session.php');", '// not needed by the probe', $source);
$temporary = (string) tempnam(sys_get_temp_dir(), 'cacti-auth-probe-');

if ($replaced !== 1) {
	throw new RuntimeException('include/auth.php no longer loads global.php as expected.');
}

file_put_contents($temporary, $source);
register_shutdown_function(static function () use ($temporary) : void {
	unlink($temporary);
});

require $temporary;

print 'PROBE_ALLOWED_REACHED';
