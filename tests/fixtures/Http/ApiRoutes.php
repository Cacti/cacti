<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

declare(strict_types = 1);

use Cacti\Http\Request;
use Cacti\Http\Response;
use Cacti\Http\Router;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require dirname(__DIR__, 3) . '/include/vendor/autoload.php';

/*
 * The API routes call the data layer and the logger through global functions,
 * and Request reads the server globals, so this runs in its own process with
 * stand-ins for them.  It prints one JSON verdict for the parent to assert on.
 */
$GLOBALS['calls'] = [];
$GLOBALS['ping']  = ['1' => 1];
$GLOBALS['addr']  = '203.0.113.9';

function cacti_log(string $message, bool $output = false, string $facility = '') : void {
	$GLOBALS['calls'][] = ['log', $message, $facility];
}

function get_client_addr() : string {
	return $GLOBALS['addr'];
}

function db_fetch_row(string $sql) : mixed {
	return $GLOBALS['ping'];
}

function api_probe_record(string $name, mixed $argument = null) : array {
	$GLOBALS['calls'][] = [$name, $argument];

	return [$name];
}

function get_hosts(array $params = []) : array {
	return api_probe_record(__FUNCTION__, $params);
}

function get_host_templates(mixed $template_id = 0) : array {
	return api_probe_record(__FUNCTION__, $template_id);
}

function get_graph_list(mixed $host_id = 0) : array {
	return api_probe_record(__FUNCTION__, $host_id);
}

function get_poller_status(mixed $poller_id = 0) : array {
	return api_probe_record(__FUNCTION__, $poller_id);
}

function get_automation_networks(array $params = []) : array {
	return api_probe_record(__FUNCTION__, $params);
}

function get_thresholds(array $params = []) : array {
	return api_probe_record(__FUNCTION__, $params);
}

function get_cacti_status() : array {
	return api_probe_record(__FUNCTION__);
}

function get_cacti_db_status() : array {
	return api_probe_record(__FUNCTION__);
}

function get_boost_status() : array {
	return api_probe_record(__FUNCTION__);
}

function get_dsstats_status() : array {
	return api_probe_record(__FUNCTION__);
}

function get_automation_status() : array {
	return api_probe_record(__FUNCTION__);
}

function get_threshold_status() : array {
	return api_probe_record(__FUNCTION__);
}

require dirname(__DIR__, 3) . '/api/include/arrays.php';
require dirname(__DIR__, 3) . '/api/include/router.php';

$client_ip = '198.51.100.7';
$open      = static fn (Request $request, Closure $next) : Response => $next($request);
$router    = api_router($open, $open);

$get = static function (string $uri) use ($router) : array {
	$GLOBALS['calls'] = [];
	$response         = api_respond($router, Request::create('GET', $uri), true, false);

	return ['status' => $response->status(), 'body' => $response->body(), 'calls' => $GLOBALS['calls']];
};

$result = ['routes' => [], 'clientIp' => []];

foreach ([
	'welcome'              => '/',
	'hosts'                => '/v1/info/hosts?host_id=4',
	'hosts rejected'       => '/v1/info/hosts?bogus=1',
	'templates'            => '/v1/info/host_templates?template_id=3',
	'templates rejected'   => '/v1/info/host_templates?bogus=1',
	'graphs'               => '/v1/info/graph_list?host_id=5',
	'networks'             => '/v1/info/automation_networks?network_id=2',
	'networks rejected'    => '/v1/info/automation_networks?bogus=1',
	'poller'               => '/v1/status/poller_status?poller_id=1',
	'cacti'                => '/v1/status/cacti_status',
	'db'                   => '/v1/status/cacti_db_status',
	'boost'                => '/v1/status/boost_status',
	'dsstats'              => '/v1/status/dsstats',
	'ping'                 => '/v1/status/api_db_ping',
	'automation'           => '/v1/status/automation',
	'thresholds'           => '/v1/plugin/thold/thresholds?host_id=6',
	'thresholds rejected'  => '/v1/plugin/thold/thresholds?bogus=1',
	'threshold status'     => '/v1/plugin/thold/status',
] as $name => $uri) {
	$result['routes'][$name] = $get($uri);
}

// a failed ping is reported as a server error, not as success
$GLOBALS['ping']                 = false;
$result['routes']['ping failed'] = $get('/v1/status/api_db_ping');

// the client address comes from Cacti when it can say, and from the request otherwise
$request                      = Request::create('GET', '/', [], [], [], ['REMOTE_ADDR' => '192.0.2.1']);
$result['clientIp']['cacti']  = $request->clientIp();
$GLOBALS['addr']              = '';
$result['clientIp']['server'] = $request->clientIp();
$result['clientIp']['none']   = Request::create('GET', '/')->clientIp();

// the request as the web server hands it over
$_SERVER = [
	'REQUEST_METHOD'     => 'get',
	'REQUEST_URI'        => '/v1/info/hosts?host_id=4',
	'HTTP_X_API_KEY'     => 'k',
	'CONTENT_TYPE'       => 'application/json',
	'CONTENT_LENGTH'     => '0',
	'HTTP_NESTED'        => ['ignored'],
	'REMOTE_ADDR'        => '192.0.2.2',
];
$_GET    = ['host_id' => '4'];
$_POST   = [];
$globals = Request::fromGlobals();

$result['fromGlobals'] = [
	'method'  => $globals->method(),
	'path'    => $globals->path(),
	'query'   => $globals->allQuery(),
	'headers' => $globals->headers(),
	'body'    => $globals->body(),
];

// run() answers the request from the globals and sends the response
$_SERVER['REQUEST_URI'] = '/';
ob_start();
$router->run(false);
$result['run'] = ob_get_clean();

// send() sets the status line and prints the body
ob_start();
Response::json(['ok' => true], 202, ['X-Trace' => 'abc'])->send();
$result['send'] = ['body' => ob_get_clean(), 'status' => http_response_code()];

print json_encode($result, JSON_THROW_ON_ERROR);
