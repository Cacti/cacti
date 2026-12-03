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
 * Runs the unchanged Web Basic Single Logout code from lib/auth.php,
 * draw_login_status() and logout.php for one scenario, and reports the
 * redirect, the session teardown, the rendered page and the user menu.
 */

namespace CactiBasicAuthLogoutProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root     = dirname(__DIR__, 3);
$scenario = json_decode($argv[1] ?? '{}', true, 8, JSON_THROW_ON_ERROR);

\define('OPER_MODE_NATIVE', 0);
\define('OPER_MODE_RESKIN', 1);
\define('CACTI_LOCALE', 'en-US');
\define('COPYRIGHT_YEARS_SHORT', '(c) 2004-2026');

$GLOBALS['config'] = array('url_path' => '/cacti/');
$GLOBALS['probe']  = array('headers' => array(), 'destroyed' => 0, 'hooks' => array());

function read_config_option($name, $force = false) {
	return $GLOBALS['probe_options'][$name] ?? '';
}

function set_default_action($default = '') {
}

function get_request_var($name, $default = '') {
	return $name == 'action' ? $GLOBALS['probe_action'] : $default;
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['probe_request'][$name] ?? $default;
}

function csrf_get_tokens() {
	return 'sid:abc,123';
}

function csrf_check_tokens($tokens) {
	return $tokens === 'sid:abc,123';
}

function csrf_check($fatal = true) {
	return csrf_check_tokens($GLOBALS['probe_request']['__csrf_magic'] ?? '');
}

function __($text, ...$args) {
	return $args ? vsprintf($text, $args) : $text;
}

function __esc($text, ...$args) {
	return htmlspecialchars(__($text, ...$args), ENT_QUOTES);
}

function html_escape($text) {
	return htmlspecialchars((string) $text, ENT_QUOTES);
}

function header($line) {
	$GLOBALS['probe']['headers'][] = $line;
}

function api_plugin_hook($name) {
	$GLOBALS['probe']['hooks'][] = $name;
}

function api_plugin_hook_function($name, $data = null) {
	return $data;
}

function clear_auth_cookie() {
}

function cacti_cookie_logout() {
}

function cacti_session_destroy() {
	$GLOBALS['probe']['destroyed']++;
}

function get_cacti_version() {
	return '1.2.x';
}

function html_common_header($title) {
}

function get_locale_direction() {
	return 'ltr';
}

function get_guest_account() {
	return 0;
}

function db_fetch_row_prepared($sql, $params = array()) {
	return array('username' => 'alice', 'password_change' => '', 'realm' => 2);
}

function is_realm_allowed($realm) {
	return false;
}

class CactiSecureHeaders {
	public static function getNonceAttribute() {
		return '';
	}
}

\cacti_fixture_source_function($root . '/lib/auth.php', 'auth_basic_logout_url_validate', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/auth.php', 'auth_basic_logout_url', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/auth.php', 'auth_basic_logout_request_valid', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/functions.php', 'draw_login_status', __NAMESPACE__);

$GLOBALS['probe_options'] = $scenario['options'] ?? array();
$GLOBALS['probe_action']  = $scenario['action'] ?? '';
$GLOBALS['probe_request'] = $scenario['request'] ?? array();

$_SERVER['REQUEST_METHOD'] = $scenario['method'] ?? 'GET';

if (($scenario['mode'] ?? '') == 'validate') {
	$result = array();

	foreach ($scenario['urls'] as $label => $url) {
		$result[$label] = auth_basic_logout_url_validate($url);
	}

	print json_encode($result, JSON_THROW_ON_ERROR) . "\n";

	exit;
}

if (($scenario['mode'] ?? '') == 'menu') {
	$_SESSION = array('sess_user_id' => 7);

	ob_start();
	draw_login_status();

	$menu = ob_get_clean();
	$href = preg_match("/href='([^']*logout\\.php[^']*)'/", $menu, $match) ? html_entity_decode($match[1], ENT_QUOTES) : null;

	print json_encode(array('logout' => $href !== null, 'href' => $href), JSON_THROW_ON_ERROR) . "\n";

	exit;
}

/* logout.php includes ./include/global_session.php for its message page */
$work = sys_get_temp_dir() . '/cacti-basic-logout-probe-' . getmypid();
mkdir($work . '/include', 0700, true);
file_put_contents($work . '/include/global_session.php', '<?php ');
chdir($work);

register_shutdown_function(static function () use ($work) : void {
	$page = (string) ob_get_clean();

	unlink($work . '/include/global_session.php');
	rmdir($work . '/include');
	rmdir($work);

	print json_encode(array(
		'headers'   => $GLOBALS['probe']['headers'],
		'destroyed' => $GLOBALS['probe']['destroyed'],
		'page'      => $page,
	), JSON_THROW_ON_ERROR) . "\n";
});

ob_start();

\cacti_fixture_source_block($root . '/logout.php', __NAMESPACE__, '/^(set_default_action\(\);\n.*)\z/ms');
