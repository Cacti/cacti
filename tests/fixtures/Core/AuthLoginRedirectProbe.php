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
 * Runs the unchanged auth_login_redirect() of lib/auth.php, with the real
 * redirect validation helpers, for one request on a Cacti installed at the
 * web root, and prints the Location it sends. The function ends the request,
 * so each case runs in its own process.
 *
 *   php AuthLoginRedirectProbe.php <SERVER key> <value> [newtheme]
 */

namespace CactiAuthLoginRedirectProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

foreach (['auth_login_redirect', 'auth_basename'] as $function) {
	\cacti_fixture_source_function($root . '/lib/auth.php', $function, __NAMESPACE__);
}

foreach (['validate_redirect_url', 'cacti_redirect_host_key'] as $function) {
	\cacti_fixture_source_function($root . '/lib/html_utility.php', $function, __NAMESPACE__);
}

foreach (['sanitize_uri', 'is_urlencoded'] as $function) {
	\cacti_fixture_source_function($root . '/lib/functions.php', $function, __NAMESPACE__);
}

const POLLER_VERBOSITY_DEBUG = 5;

function header($header) {
	$GLOBALS['probe_headers'][] = $header;
}

function get_nfilter_request_var($name, $default = '') {
	return $default;
}

function user_setting_exists($name, $user_id) {
	return $GLOBALS['probe_newtheme'];
}

function read_config_option($name) {
	return 'modern';
}

function read_user_setting($name) {
	return 'dark';
}

function is_realm_allowed($realm) {
	return true;
}

function api_user_realm_auth($file) {
	return true;
}

function api_plugin_hook_function($name, $data = '') {
	return $data;
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = 0) {
}

$config   = ['url_path' => '/'];
$_SESSION = ['sess_user_id' => 1];
$_SERVER  = ['SERVER_NAME' => 'cacti.test', 'SERVER_PORT' => '80', $argv[1] => $argv[2]];

$GLOBALS['probe_headers']  = [];
$GLOBALS['probe_newtheme'] = ($argv[3] ?? '') === 'newtheme';

register_shutdown_function(static function () : void {
	print json_encode($GLOBALS['probe_headers']);
});

auth_login_redirect('1');
