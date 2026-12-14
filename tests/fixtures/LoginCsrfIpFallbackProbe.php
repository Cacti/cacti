<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 */

/* Issue a login token to a client without cookies, then check it as a
 * cookie-less POST that arrives in a new session, using the settings that
 * csrf_startup() applies to web requests. */
$repo   = $argv[1];
$config = array(
	'base_path'    => $repo,
	'include_path' => $repo . '/include',
	'is_web'       => true,
	'url_path'     => '/cacti/',
);

function read_config_option($name, $force = false) {
	return $name === 'csrf_secret' ? str_repeat('a1', 32) : '';
}

function cacti_log() {
}

$_SERVER['REMOTE_ADDR'] = '192.0.2.10';
$_COOKIE                = array();

session_id('loginformsession');
require_once($repo . '/include/csrf.php');
$token = csrf_get_tokens();

session_id('loginpostsession');
$valid = csrf_check_tokens($token);

while (ob_get_level()) {
	ob_end_clean();
}

print($valid ? 'valid' : 'invalid') . PHP_EOL;
