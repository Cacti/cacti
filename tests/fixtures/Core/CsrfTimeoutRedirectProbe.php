<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Fails the CSRF check of a POST to a POST-only action in its own process, so
 * csrf_error_callback() runs for real, exit() included, and prints the
 * redirect it sends. The browser follows that redirect with a GET, so it must
 * not name the POST-only action. argv[1] is the request URI.
 */

require_once dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';

$root = dirname(__DIR__, 3);

define('CACTI_PATH_INCLUDE', $root . '/include');
define('CACTI_PATH_LIBRARY', $root . '/lib');
define('CACTI_PATH_URL', '/cacti/');
// csrf_guard() short-circuits without a token manager, so every token fails.
define('CACTI_WEB', false);
define('CACTI_CSRF_SECRET', '');
define('POLLER_VERBOSITY_DEBUG', 5);

require_once CACTI_PATH_INCLUDE . '/vendor/autoload.php';

function __(string $text, mixed ...$args) : string {
	return $args ? vsprintf($text, $args) : $text;
}

function cacti_log(string $string, bool $output = false, string $environ = 'CMDPHP', int $level = 0) : bool {
	fwrite(STDERR, $string . "\n");

	return true;
}

function raise_message(string $message_id) : void {
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

// lib/html_utility.php is not loaded; the request URI here is already local.
function validate_redirect_url(string $url = '', string $default = 'index.php') : string {
	return $url === '' ? $default : $url;
}

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI']    = $argv[1] ?? '';
$_POST                     = ['__csrf_magic' => 'not-a-real-token'];

session_start();
ob_start();

require_once CACTI_PATH_INCLUDE . '/csrf.php';

csrf_check();

fwrite(STDERR, "csrf_check() returned\n");
