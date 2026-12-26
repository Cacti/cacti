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
 *
 * The scenario is a JSON object, or the name of one of the scenarios below,
 * which the coverage runners use to exercise every changed line.
 */

namespace CactiBasicAuthLogoutProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

const PROBE_TOKEN = 'probe-token/abc+123';

$root    = dirname(__DIR__, 3);
$enabled = ['auth_method' => '2', 'basic_auth_logout' => 'on', 'basic_auth_logout_url' => 'https://idp.example.com/slo'];
$lockout = ['admin_user' => '7', 'cacti_lockout_status' => '{"session":"probe-session"}'];
$named   = [
	'validate'       => ['mode' => 'validate', 'urls' => ['ok' => 'https://idp.example.com/slo', 'empty' => '', 'array' => [], 'invalid' => 'not a url', 'scheme' => 'ftp://idp.example.com/slo']],
	'menu-basic'     => ['mode' => 'menu', 'options' => $enabled],
	'menu-basic-off' => ['mode' => 'menu', 'options' => ['auth_method' => '2']],
	'menu-builtin'   => ['mode' => 'menu', 'options' => ['auth_method' => '1']],
	'menu-guest'     => ['mode' => 'menu', 'guest' => 7, 'options' => $enabled],
	'logout-link'    => ['action' => 'logout', 'options' => $enabled + $lockout, 'request' => ['__csrf_magic' => PROBE_TOKEN]],
	'logout-post'    => ['action' => 'logout', 'method' => 'POST', 'options' => $enabled, 'request' => ['__csrf_magic' => PROBE_TOKEN]],
	'logout-confirm' => ['action' => 'logout', 'options' => $enabled + $lockout],
	'logout-bare'    => ['action' => '', 'options' => $enabled],
	'slo'            => ['action' => 'slo', 'options' => $enabled],
	'timeout'        => ['action' => 'timeout', 'options' => $enabled],
];
$argument = $argv[1] ?? '{}';
$scenario = $named[$argument] ?? json_decode($argument, true, 8, JSON_THROW_ON_ERROR);

\define('OPER_MODE_NATIVE', 0);
\define('OPER_MODE_RESKIN', 1);
\define('AUTH_METHOD_BASIC', 2);
\define('SESS_USER_ID', 'sess_user_id');
\define('CACTI_PATH_URL', '/cacti/');
\define('CACTI_VERSION', '1.3.0');

$GLOBALS['probe'] = ['headers' => [], 'destroyed' => 0, 'auth_page' => null, 'unlocked' => false];

final class CactiCsrfGuard {
	public const INPUT_NAME = '__csrf_magic';

	public function token() : string {
		return PROBE_TOKEN;
	}

	public function validate(string $value) : bool {
		return $value === PROBE_TOKEN;
	}
}

function csrf_guard() : CactiCsrfGuard {
	return new CactiCsrfGuard();
}

function session_id() {
	return 'probe-session';
}

function set_config_option($name, $value) {
	$GLOBALS['probe']['unlocked'] = ($name == 'cacti_lockout_status' && $value === '');
}

function csrf_check(bool $fatal = true) : bool {
	$token = $GLOBALS['probe_request']['__csrf_magic'] ?? '';

	return is_string($token) && csrf_guard()->validate($token);
}

function read_config_option($name, $force = false) {
	return $GLOBALS['probe_options'][$name] ?? '';
}

function set_default_action($default = '') {
}

function grv($name, $default = '') {
	return $name == 'action' ? $GLOBALS['probe_action'] : $default;
}

function gnrv($name, $default = '') {
	return $GLOBALS['probe_request'][$name] ?? $default;
}

function __($text, ...$args) {
	return $args ? vsprintf($text, $args) : $text;
}

function __esc($text, ...$args) {
	return htmlspecialchars(__($text, ...$args), ENT_QUOTES);
}

function htmle($text) {
	return htmlspecialchars((string) $text, ENT_QUOTES);
}

function header($line) {
	$GLOBALS['probe']['headers'][] = $line;
}

function api_plugin_hook($name) {
}

function audit_logout_pre_session_destroy() {
}

function audit_logout_post_session_destroy() {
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

// The real header renders a POST form back to logout.php whose hidden action is the section
function html_auth_header($section, $browser_title, $legend, $title, $hook_args = []) {
	$GLOBALS['probe']['auth_page'] = ['section' => $section, 'legend' => $legend, 'title' => $title];
}

function html_auth_footer($section, $error = '', $html = '', $password_reset = false) {
}

function get_guest_account() {
	return $GLOBALS['probe_guest'];
}

function db_fetch_row_prepared($sql, $params = []) {
	return ['username' => 'alice', 'password_change' => '', 'realm' => 2];
}

function is_realm_allowed($realm) {
	return false;
}

\cacti_fixture_source_function($root . '/lib/auth.php', 'auth_basic_logout_url_validate', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/auth.php', 'auth_basic_logout_url', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/auth.php', 'auth_basic_logout_request_valid', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/functions.php', 'draw_login_status', __NAMESPACE__);

$GLOBALS['probe_options'] = $scenario['options'] ?? [];
$GLOBALS['probe_action']  = $scenario['action'] ?? '';
$GLOBALS['probe_request'] = $scenario['request'] ?? [];
$GLOBALS['probe_guest']   = $scenario['guest'] ?? 0;

$_SERVER['REQUEST_METHOD'] = $scenario['method'] ?? 'GET';
$_SESSION                  = [SESS_USER_ID => 7];

if (($scenario['mode'] ?? '') == 'validate') {
	$result = [];

	foreach ($scenario['urls'] as $label => $url) {
		$result[$label] = auth_basic_logout_url_validate($url);
	}

	print json_encode($result, JSON_THROW_ON_ERROR) . "\n";

	exit;
}

if (($scenario['mode'] ?? '') == 'menu') {
	ob_start();
	draw_login_status();

	$menu = ob_get_clean();
	$href = preg_match("/href='([^']*logout\\.php[^']*)'/", $menu, $match) ? html_entity_decode($match[1], ENT_QUOTES) : null;

	print json_encode(['logout' => $href !== null, 'href' => $href, 'token' => PROBE_TOKEN], JSON_THROW_ON_ERROR) . "\n";

	exit;
}

register_shutdown_function(static function () : void {
	$page = (string) ob_get_clean();

	print json_encode([
		'headers'   => $GLOBALS['probe']['headers'],
		'destroyed' => $GLOBALS['probe']['destroyed'],
		'unlocked'  => $GLOBALS['probe']['unlocked'],
		'auth_page' => $GLOBALS['probe']['auth_page'],
		'page'      => $page,
	], JSON_THROW_ON_ERROR) . "\n";
});

ob_start();

\cacti_fixture_source_block($root . '/logout.php', __NAMESPACE__, '/^(set_default_action\(\);\n.*)\z/ms');
