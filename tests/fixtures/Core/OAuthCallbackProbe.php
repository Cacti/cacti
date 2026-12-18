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
 * Runs the unchanged oauth2.php for one request of a signed-in administrator,
 * with the real provider classes and a mocked HTTP client, and prints what the
 * page sent, logged and kept in the session.
 *
 * The scenario is a JSON object, or the name of one of the scenarios below,
 * which the coverage runner uses. Keys: request, state (the state kept in the
 * session), provider, config, reply ([HTTP status, body] of the token
 * endpoint), throw (the message of an error raised in its place), construct
 * (the message of an error raised while the provider is created), authorize
 * (the same while it builds the authorization URL).
 */

namespace CactiOAuthCallbackProbe;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use League\OAuth2\Client\Provider\AbstractProvider;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 3);

require $root . '/include/vendor/autoload.php';
require $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/SourceSlice.php';
require $root . '/lib/CactiOAuth.php';

$callback = ['code' => 'the-code', 'state' => 'the-state'];
$named    = [
	'start'     => ['request' => []],
	'accepted'  => ['request' => $callback, 'reply' => [200, '{"access_token":"a","refresh_token":"fresh","expires_in":3600}']],
	'rejected'  => ['request' => $callback, 'reply' => [400, '{"error":"invalid_grant","error_description":"Malformed auth code."}']],
	'declined'  => ['request' => ['error' => 'access_denied', 'state' => 'the-state']],
	'forged'    => ['request' => ['code' => 'the-code', 'state' => 'other']],
	'construct' => ['request' => [], 'construct' => 'no settings'],
	'authorize' => ['request' => [], 'authorize' => 'no settings'],
	'unknown'   => ['request' => [], 'provider' => 'none'],
];
$argument = $argv[1] ?? 'start';
$scenario = $named[$argument] ?? json_decode($argument, true, 16, JSON_THROW_ON_ERROR);

\define('CACTI_PATH_LIBRARY', $root . '/lib');

$request  = $scenario['request'];
$log      = [];
$warnings = [];
$location = '';
$_SESSION = ['oauth2state' => $scenario['state'] ?? 'the-state'];

set_error_handler(static function (int $level, string $message) : bool {
	if ($level === E_WARNING) {
		$GLOBALS['warnings'][] = $message;
	}

	return true;
});

// The page reaches the provider through this class, which only replaces the
// HTTP client of the provider that the real one returns.
class CactiOAuth extends \CactiOAuth {
	public static function getProvider(string $providerName, array $params) : ?AbstractProvider {
		$scenario = $GLOBALS['scenario'];

		if (isset($scenario['construct'])) {
			throw new \InvalidArgumentException($scenario['construct']);
		}

		$reply = isset($scenario['throw']) ? new \RuntimeException($scenario['throw']) : new Response(...[$scenario['reply'][0] ?? 500, [], $scenario['reply'][1] ?? '']);

		if (isset($scenario['authorize'])) {
			return new class($params) extends \League\OAuth2\Client\Provider\Google {
				public function getAuthorizationUrl(array $options = []) : string {
					throw new \RuntimeException($GLOBALS['scenario']['authorize']);
				}
			};
		}

		return parent::getProvider($providerName, $params)?->setHttpClient(new Client(['handler' => new MockHandler([$reply]), 'http_errors' => false]));
	}
}

function read_config_option(string $name) : ?string {
	return [
		'settings_how'                  => '3',
		'settings_oauth2_client_id'     => 'the-client',
		'settings_oauth2_client_secret' => array_key_exists('secret', $GLOBALS['scenario']) ? $GLOBALS['scenario']['secret'] : 'the secret/+',
		'settings_oauth2_redirect_uri'  => 'https://cacti.example.org/oauth2.php',
		'settings_oauth2_tenant_id'     => 'tenant',
		'settings_oauth2_provider'      => $GLOBALS['scenario']['provider'] ?? 'google',
	][$name];
}

function cacti_log(string $message, bool $output = false, string $environ = '') : void {
	$GLOBALS['log'][] = $message;
}

function __(string $text) : string {
	return $text;
}

function htmle(string $value) : string {
	return htmlspecialchars($value, ENT_QUOTES);
}

function isrv(string $name) : bool {
	return isset($GLOBALS['request'][$name]);
}

function grv(string $name) : mixed {
	return $GLOBALS['request'][$name] ?? '';
}

function gnrv(string $name) : mixed {
	return grv($name);
}

function srv(string $name, mixed $value) : void {
	$GLOBALS['request'][$name] = $value;
}

function isempty_request_var(string $name) : bool {
	return empty($GLOBALS['request'][$name]);
}

function header(string $header) : void {
	$GLOBALS['location'] = $header;
}

\cacti_fixture_source_function($root . '/lib/auth.php', 'auth_log_value', '');

ob_start();

// the page exits on most paths, so the verdict is printed at shutdown
register_shutdown_function(static function () : void {
	$body  = (string) ob_get_clean();
	$error = error_get_last();

	print json_encode([
		'fatal'    => $error !== null && $error['type'] === E_ERROR ? strtok($error['message'], "\n") : null,
		'body'     => $body,
		'location' => $GLOBALS['location'],
		'state'    => $_SESSION['oauth2state'] ?? null,
		'log'      => $GLOBALS['log'],
		'warnings' => $GLOBALS['warnings'],
	], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
});

$source = str_replace(["require('./include/auth.php');"], '', (string) file_get_contents($root . '/oauth2.php'), $count);

if ($count !== 1) {
	throw new \RuntimeException('Expected auth bootstrap missing');
}

$temporary = tempnam(sys_get_temp_dir(), 'cacti-oauth-page-');
file_put_contents($temporary, preg_replace('/^<\?php/', '<?php namespace ' . __NAMESPACE__ . '; use Throwable;', $source, 1));
$cacti_fixture_source_map[$temporary] = realpath($root . '/oauth2.php');

register_shutdown_function(static fn () : bool => unlink($temporary));

require $temporary;
