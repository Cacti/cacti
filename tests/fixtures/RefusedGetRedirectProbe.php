<?php
/*
 * Runs the real csrf_require_post() and its refused-GET redirect from
 * include/csrf.php in its own process, because both end the request with
 * exit.  The functions are loaded into a namespace so header() can be
 * recorded; the CLI SAPI does not keep sent headers for headers_list().
 *
 * argv[1] repository root, argv[2] JSON {"server": {...}, "get": {...}}.
 * Prints {"status", "reached", "headers"} on shutdown.
 */

namespace RefusedGetProbe;

$root     = $argv[1];
$scenario = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
$source   = file_get_contents($root . '/include/csrf.php');
$code     = '';

foreach (array('csrf_refused_get_redirect_target', 'csrf_redirect_refused_get', 'csrf_require_post') as $name) {
	if (!preg_match('/^function ' . $name . '\(.*?^\}/ms', $source, $match)) {
		throw new \RuntimeException('Missing ' . $name . '() in include/csrf.php');
	}

	$code .= $match[0] . "\n";
}

$GLOBALS['probe_headers'] = array();
$GLOBALS['probe_reached'] = false;

function header($header, $replace = true, $code = 0) {
	$GLOBALS['probe_headers'][] = $header;

	if ($code > 0) {
		\http_response_code($code);
	}
}

eval('namespace RefusedGetProbe; ' . $code);

/* csrf_require_post() looks the helper up by its global name. */
eval('function csrf_redirect_refused_get() { \RefusedGetProbe\csrf_redirect_refused_get(); }');

$_SERVER = $scenario['server'];
$_GET    = isset($scenario['get']) ? $scenario['get'] : array();

\http_response_code(200);

register_shutdown_function(static function () {
	print json_encode(array(
		'status'  => \http_response_code(),
		'reached' => $GLOBALS['probe_reached'],
		'headers' => $GLOBALS['probe_headers'],
	));
});

csrf_require_post();

$GLOBALS['probe_reached'] = true;
