<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

declare(strict_types = 1);

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require dirname(__DIR__, 3) . '/include/vendor/autoload.php';

/*
 * api/public/index.php is the web entry point: it boots Cacti, reads two
 * settings and answers.  Cacti's own bootstrap needs a database, so the copy
 * run here has that one include removed and the others anchored to the real
 * tree; the lines keep their numbers and the hits count for the real file.
 * The API setting is off, so the request must get the empty 404.
 */
$source = dirname(__DIR__, 3) . '/api/public/index.php';
$code   = (string) file_get_contents($source);

$GLOBALS['settings'] = ['api_enabled' => '', 'api_developer_mode' => 'on'];
$GLOBALS['calls']    = [];

function get_client_addr() : string {
	return '198.51.100.7';
}

function read_config_option(string $name) : mixed {
	$GLOBALS['calls'][] = $name;

	return $GLOBALS['settings'][$name] ?? null;
}

$code = preg_replace('/^include __DIR__ \. \'\/\.\.\/\.\.\/include\/global\.php\';$/m', '', $code, -1, $removed);
$code = str_replace('__DIR__', var_export(dirname($source), true), $code);

if ($removed !== 1) {
	throw new RuntimeException('api/public/index.php no longer includes include/global.php on a line of its own');
}

$temporary = tempnam(sys_get_temp_dir(), 'cacti-api-index-');
file_put_contents($temporary, $code);
$GLOBALS['cacti_fixture_source_map'][realpath($temporary)] = realpath($source);

$_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/cacti/api/public/index.php/v1/status/cacti_status', 'SCRIPT_NAME' => '/cacti/api/public/index.php'];
$_GET    = ['route' => '/v1/status/cacti_status', 'verbose' => '1'];
$_POST   = [];

ob_start();

try {
	include $temporary;
} finally {
	$body = ob_get_clean();
	unlink($temporary);
}

print json_encode([
	'body'     => $body,
	'status'   => http_response_code(),
	'settings' => $GLOBALS['calls'],
	'path'     => $request->path(),
	'query'    => $request->allQuery(),
	'marker'   => defined('CACTI_API_REQUEST') && CACTI_API_REQUEST === true,
	'cookies'  => ini_get('session.use_cookies'),
	'session'  => $_SESSION,
], JSON_THROW_ON_ERROR);
