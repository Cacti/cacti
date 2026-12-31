<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 */

use Cacti\Http\Request;
use Cacti\Http\Router;

require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require dirname(__DIR__, 3) . '/include/vendor/autoload.php';

/*
 * Sends requests through the real authentication middleware and the real
 * routes.  The database and Cacti's own checks are stand-ins, so this runs in
 * its own process and prints one JSON verdict.
 */
$GLOBALS['read']     = [];
$GLOBALS['settings'] = ['rest_api_require_https' => ''];
$GLOBALS['key']      = [];
$GLOBALS['user']     = ['id' => 7, 'username' => 'probe', 'full_name' => '', 'email_address' => '', 'enabled' => 'on', 'locked' => ''];
$GLOBALS['realms']   = [30];

function read_config_option(string $name, bool $force = false) : mixed {
	return $GLOBALS['settings'][$name] ?? '';
}

function get_client_addr() : string {
	return '198.51.100.7';
}

function cacti_is_https() : bool {
	return false;
}

function cacti_log(string $message, bool $output = false, string $facility = '') : void {
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function cacti_secret_key() : string {
	return str_repeat('k', 32);
}

function is_realm_allowed(int $realm, int $user_id) : bool {
	return in_array($realm, $GLOBALS['realms'], true);
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	if (str_contains($sql, 'FROM rest_api_keys')) {
		return $params === [$GLOBALS['key']['prefix'] ?? null] ? $GLOBALS['key'] : [];
	}

	return str_contains($sql, 'FROM user_auth') ? $GLOBALS['user'] : [];
}

function db_fetch_cell_prepared(string $sql, array $params = []) : string {
	return '';
}

// the database clock, which key expiry is compared with
function db_fetch_cell(string $sql) : string {
	return $sql === 'SELECT NOW()' ? date('Y-m-d H:i:s') : '';
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	return true;
}

function db_affected_rows() : int {
	return 1;
}

function get_hosts(array $params = []) : array {
	$GLOBALS['read'][] = __FUNCTION__;

	return [];
}

require dirname(__DIR__, 3) . '/api/include/arrays.php';
require dirname(__DIR__, 3) . '/api/include/router.php';

$send = static function (string $method, string $path, string $token = '') : array {
	$GLOBALS['read']               = [];
	$_SERVER['REQUEST_METHOD']     = $method;
	$_SERVER['HTTP_AUTHORIZATION'] = $token === '' ? '' : 'Bearer ' . $token;

	$response = api_respond(api_router(), Request::create($method, $path), true, false);
	$body     = json_decode($response->body(), true);

	return ['status' => $response->status(), 'reason' => $body['error']['details'][0]['reason'] ?? '', 'read' => $GLOBALS['read']];
};

$result = ['anonymous' => [], 'refused' => [], 'whole tables' => []];

// every route the router knows, so one added later is covered as well
foreach ((new ReflectionProperty(Router::class, 'routes'))->getValue(api_router()) as $route) {
	if (!str_starts_with($route['pattern'], '/v1')) {
		continue;
	}

	$path = str_replace('{path:.*}', 'devices', $route['pattern']);

	foreach ($route['method'] === '*' ? ['GET', 'POST', 'PATCH', 'DELETE'] : [$route['method']] as $method) {
		$result['anonymous'][$method . ' ' . $path] = $send($method, $path);
	}
}

$new   = rest_api_key_generate();
$valid = ['id' => 3, 'user_id' => 7, 'prefix' => $new['prefix'], 'secret_hash' => rest_api_key_hash($new['secret']), 'scopes' => '*', 'allowed_cidrs' => '', 'expires' => null, 'grace_until' => null, 'revoked' => '', 'last_used' => null, 'last_ip' => ''];
$path  = '/v1/info/hosts';
$other = rest_api_key_generate();

$GLOBALS['key'] = $valid;

$result['refused']['malformed']    = $send('GET', $path, 'nonsense');
$result['refused']['unknown']      = $send('GET', $path, $other['token']);
$result['refused']['wrong secret'] = $send('GET', $path, 'cacti_' . $new['prefix'] . '_' . $other['secret']);
$result['refused']['query string'] = $send('GET', $path . '?key=' . $new['token'] . '&access_token=' . $new['token']);

foreach ([
	'revoked' => ['revoked' => 'on'],
	'expired' => ['expires' => '2001-01-01 00:00:00'],
	'network' => ['allowed_cidrs' => '203.0.113.0/24'],
] as $case => $change) {
	$GLOBALS['key']           = $change + $valid;
	$result['refused'][$case] = $send('GET', $path, $new['token']);
}

$GLOBALS['key'] = $valid;

$GLOBALS['user']['enabled']     = '';
$result['refused']['disabled']  = $send('GET', $path, $new['token']);
$GLOBALS['user']['enabled']     = 'on';

$GLOBALS['settings']['rest_api_require_https'] = 'on';
$result['refused']['plain http']               = $send('GET', $path, $new['token']);
$GLOBALS['settings']['rest_api_require_https'] = '';

$result['whole tables']['user'] = $send('GET', $path, $new['token']);

// permissions are looked up once per account and request, so each case is another account
$GLOBALS['user']['id']             = 8;
$GLOBALS['realms']                 = [];
$result['refused']['no realm']     = $send('GET', $path, $new['token']);
$GLOBALS['user']['id']             = 9;
$GLOBALS['realms']                 = [30, 31];
$GLOBALS['key']                    = ['scopes' => 'devices'] + $valid;
$result['whole tables']['limited admin'] = $send('GET', $path, $new['token']);
$GLOBALS['key']                    = $valid;
$result['whole tables']['admin']   = $send('GET', $path, $new['token']);

print json_encode($result, JSON_THROW_ON_ERROR);
