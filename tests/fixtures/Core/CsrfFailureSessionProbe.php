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
 * Runs the unchanged csrf_error_callback() of include/csrf.php with a real
 * file-backed PHP session and reports, after the callback ends the request,
 * whether the session id changed and whether the old session is still stored.
 */

namespace CactiCsrfFailureSessionProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/include/csrf.php', 'csrf_error_callback', __NAMESPACE__);

function raise_message($name) {
}

function ob_end_clean() {
	return true;
}

function header($header) {
}

function csrf_log($function, $message) {
}

function validate_redirect_url($url, $default = 'index.php') {
	return $default;
}

$directory = sys_get_temp_dir() . '/cacti-csrf-probe-' . getmypid();
mkdir($directory, 0700);

ini_set('session.save_handler', 'files');
ini_set('session.save_path', $directory);
ini_set('session.use_cookies', '0');
ini_set('session.use_strict_mode', '0');

session_start();
$_SESSION['sess_user_id'] = 1;
session_write_close();

$old = session_id();
session_start();

$_SERVER['REQUEST_URI'] = '/cacti/index.php';

register_shutdown_function(static function () use ($directory, $old) : void {
	$new = session_id();
	session_write_close();

	print json_encode([
		'id_changed'     => $new !== $old,
		'old_id_stored'  => is_file($directory . '/sess_' . $old),
	]);

	array_map('unlink', glob($directory . '/sess_*'));
	rmdir($directory);
});

csrf_error_callback();
