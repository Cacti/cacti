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
 * Runs the unchanged return-page block of auth_changepassword.php for an
 * account whose password Cacti does not manage, and prints the Location it
 * sends. The block ends the request, so the probe runs in its own process.
 *
 *   php ChangePasswordReturnProbe.php <HTTP_REFERER> [saved return page]
 */

namespace CactiChangePasswordReturnProbe;

if (php_sapi_name() !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

\cacti_fixture_source_function($root . '/lib/html_utility.php', 'cacti_redirect_host_key', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/html_utility.php', 'validate_redirect_url', __NAMESPACE__);

foreach (['sanitize_uri', 'is_urlencoded', 'cacti_header', 'cacti_redirect', 'cacti_sizeof'] as $function) {
	\cacti_fixture_source_function($root . '/lib/functions.php', $function, __NAMESPACE__);
}

/**
 * Record a header the block sends instead of sending it.
 *
 * @param string $header  The header line.
 * @param bool   $replace Unused.
 * @param int    $status  Unused.
 *
 * @return void
 */
function header($header, $replace = true, $status = 0) {
	$GLOBALS['probe_headers'][] = $header;
}

/**
 * Return the default; the block reads no request variables here.
 *
 * @param string $name    The request variable.
 * @param mixed  $default The default value.
 *
 * @return mixed The default.
 */
function get_nfilter_request_var($name, $default = '') {
	return $default;
}

/**
 * Return the signed-in user row.
 *
 * @param string $sql    Unused.
 * @param array  $params Unused.
 *
 * @return array The user row.
 */
function db_fetch_row_prepared($sql, $params = []) {
	// An LDAP account: Cacti cannot change its password.
	return ['id' => 5, 'realm' => 3];
}

/**
 * Return a fixed version.
 *
 * @return string The version.
 */
function get_cacti_version() {
	return '1.2.32';
}

/**
 * Ignore page messages.
 *
 * @param string $name The message.
 *
 * @return void
 */
function raise_message($name) {
}

$config   = ['url_path' => '/cacti/'];
$_SESSION = ['sess_user_id' => 5];
$_SERVER  = ['SERVER_NAME' => 'cacti.test', 'SERVER_PORT' => '80', 'HTTP_REFERER' => $argv[1]];

if (isset($argv[2])) {
	$_SESSION['acp_return'] = $argv[2];
}

$GLOBALS['probe_headers'] = [];

register_shutdown_function(static function () : void {
	print json_encode($GLOBALS['probe_headers']);
});

\cacti_fixture_source_block(
	$root . '/auth_changepassword.php',
	__NAMESPACE__,
	'~(\$return = validate_redirect_url\(\$_SERVER\[\'HTTP_REFERER\'\].*?\n\tcacti_(?:header|redirect)\(\$return\);\s*exit;\n\})~s',
	['config' => $config]
);
