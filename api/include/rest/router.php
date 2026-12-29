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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Request state shared with the shutdown handler for usage accounting.
 *
 * @return RestApiRequestState
 */
function &rest_api_request_state() : array {
	static $state = [
		'key_id'     => 0,
		'user_id'    => 0,
		'label'      => '(invalid path)',
		'ip'         => '',
		'start'      => 0.0,
		'request_id' => '',
		'committed'  => false,
		'changed'    => false,
		'scopes'     => '',
		'user'       => [],
		'key'        => [],
		'headers'    => [],
	];

	return $state;
}

/**
 * Extract the bearer token from the request.
 *
 * @return string
 */
function rest_api_bearer_token() : string {
	$header = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');

	if ($header === '' && function_exists('getallheaders')) {
		foreach (getallheaders() as $name => $value) {
			if (strcasecmp($name, 'Authorization') === 0) {
				$header = $value;

				break;
			}
		}
	}

	if (preg_match('/^Bearer\s+(\S+)$/i', trim((string) $header), $matches)) {
		return $matches[1];
	}

	return '';
}

/**
 * Origins allowed to call the API from a web page (CORS), from the
 * rest_api_cors_origins setting: origins such as https://grafana.example.com,
 * one per line, or * for any origin. Malformed entries are ignored.
 *
 * @param string $setting Setting value.
 *
 * @return array<string>
 */
function rest_api_cors_origins(string $setting) : array {
	$out = [];

	foreach (preg_split('/[\s,]+/', trim($setting)) ?: [] as $origin) {
		$origin = rtrim(strtolower($origin), '/');

		if ($origin === '*' || preg_match('#^https?://[a-z0-9.-]+(:\d{1,5})?$#', $origin)) {
			$out[] = $origin;
		}
	}

	return array_values(array_unique($out));
}

/**
 * CORS response headers for a request. Keys are sent as a bearer header,
 * never a cookie, so credentials are not allowed and * is safe to offer.
 *
 * @param string $origin    Origin request header.
 * @param string $setting   rest_api_cors_origins setting.
 * @param bool   $preflight True for an OPTIONS preflight request.
 *
 * @return array<string,string> Empty when the origin is not allowed.
 */
function rest_api_cors_headers(string $origin, string $setting, bool $preflight) : array {
	$allowed = rest_api_cors_origins($setting);
	$origin  = trim($origin);
	$any     = in_array('*', $allowed, true);

	if ($origin === '' || (!$any && !in_array(rtrim(strtolower($origin), '/'), $allowed, true))) {
		return [];
	}

	$headers = [
		'Access-Control-Allow-Origin'   => $any ? '*' : $origin,
		'Access-Control-Expose-Headers' => 'ETag, Idempotent-Replayed, Retry-After, RateLimit-Limit, RateLimit-Remaining, RateLimit-Reset, RateLimit-Policy, Content-Disposition',
	];

	if ($preflight) {
		$headers['Access-Control-Allow-Methods'] = 'GET, HEAD, POST, PATCH, DELETE, OPTIONS';
		$headers['Access-Control-Allow-Headers'] = 'Authorization, Content-Type, If-Match, If-None-Match, Idempotency-Key';
		$headers['Access-Control-Max-Age']       = '600';
	}

	return $headers;
}

/**
 * The error for a failed key authentication.
 *
 * @param string $reason Failure reason from rest_api_key_authenticate().
 *
 * @return Rest_Api_Error
 */
function rest_api_auth_error(string $reason) : Rest_Api_Error {
	[$code, $message] = match ($reason) {
		'expired'       => ['API_KEY_EXPIRED', 'The API key has expired'],
		'revoked'       => ['API_KEY_REVOKED', 'The API key has been revoked'],
		'cidr'          => ['API_KEY_ADDRESS_DENIED', 'The API key may not be used from this address'],
		'user_disabled' => ['ACCOUNT_DISABLED', 'The account that owns this key is disabled or locked'],
		'blocked'       => ['ACCOUNT_BLOCKED', 'API access for this account is blocked by the administrator'],
		'no_realm'      => ['API_REALM_MISSING', 'The account that owns this key does not have API Access'],
		default         => ['API_KEY_INVALID', 'Invalid API key'],
	};

	return new Rest_Api_Error(401, $code, $message, [], ['WWW-Authenticate' => 'Bearer realm="Cacti", error="invalid_token"']);
}

/**
 * Resolve the request path into a route. A custom method (AIP-136) follows
 * the resource name after a colon: /graphs/12:render.
 *
 * @param array<int,string> $segments Path segments after /v1.
 * @param string            $http     HTTP method; HEAD is routed as GET.
 *
 * @return RestApiRoute
 *
 * @throws Rest_Api_Error
 */
function rest_api_route(array $segments, string $http = 'GET') : array {
	$route = ['type' => 'index', 'res' => null, 'id' => 0, 'child' => '', 'cost' => 1, 'label' => '/'];
	$read  = ($http === 'GET' || $http === 'HEAD');

	if (!cacti_sizeof($segments)) {
		if (!$read) {
			throw rest_api_method_error($http, 'GET');
		}

		return $route;
	}

	$path     = implode('/', $segments);
	$template = preg_replace('#^([a-z]+)/([1-9][0-9]{0,9})(?=[:/])#', '$1/{id}', $path);

	if ($path === 'metrics' || ($template !== null && isset(REST_API_INSIGHTS[$template]) && !str_contains($path, '{'))) {
		if (!$read) {
			throw rest_api_method_error($http, 'GET');
		}

		$route['type']  = $path === 'metrics' ? 'metrics' : 'insight';
		$route['child'] = (string) $template;
		$route['label'] = '/' . $template;
		$route['cost']  = 10;
		$route['id']    = (int) ($segments[1] ?? 0);

		return $route;
	}

	$method = '';
	$last   = count($segments) - 1;
	$colon  = strpos($segments[$last], ':');

	if ($colon !== false) {
		$method           = substr($segments[$last], $colon + 1);
		$segments[$last]  = substr($segments[$last], 0, $colon);
	}

	$first = $segments[0];

	$meta = ['me' => 'me', 'version' => 'version', 'health' => 'health', 'openapi.json' => 'openapi', 'restapi.proto' => 'proto', 'timespans' => 'timespans'];

	if ($method === '' && isset($meta[$first]) && count($segments) === 1) {
		if (!$read) {
			throw rest_api_method_error($http, 'GET');
		}

		return array_merge($route, ['type' => $meta[$first], 'label' => '/' . $first]);
	}

	if ($method === '' && $first === 'resources') {
		if (!$read) {
			throw rest_api_method_error($http, 'GET');
		}

		$name = implode('/', array_slice($segments, 1));

		return array_merge($route, ['type' => $name === '' ? 'resources' : 'resource-one', 'child' => $name, 'label' => '/resources']);
	}

	$plugin = '';

	// plugins and plugins/{plugin} are the Plugins collection; deeper paths
	// are the collections a plugin publishes: plugins/{plugin}/{collection}
	if ($first === 'plugins' && count($segments) >= 3) {
		$plugin = $segments[1];
		$name   = $segments[2];
		$rest   = array_slice($segments, 3);
	} else {
		$name = $first;
		$rest = array_slice($segments, 1);
	}

	$res = rest_api_resource($name, $plugin);

	if ($res === null) {
		throw new Rest_Api_Error(404, 'UNKNOWN_COLLECTION', 'Unknown collection. See /v1/resources for the list.');
	}

	$route['res']   = $res;
	$route['cost']  = $res['cost'];
	$route['label'] = '/' . $res['path'];

	if (!$rest && $method === 'sync' && in_array($res['path'], ['devices', 'sites'], true)) {
		if ($http !== 'POST') {
			throw rest_api_method_error($http, 'POST');
		}

		$route['type'] = 'sync';
		$route['label'] .= ':sync';
		$route['cost'] = 5;

		return $route;
	}

	if (!cacti_sizeof($rest)) {
		if ($method !== '') {
			return rest_api_route_batch($route, $method, $http);
		}

		if ($read) {
			$route['type'] = 'list';

			return $route;
		}

		return rest_api_route_create($route, $http);
	}

	$route['id'] = rest_api_route_id($res, $rest[0]);

	if (count($rest) === 1) {
		return rest_api_route_item($route, $method, $http);
	}

	if (isset($res['children'][$rest[1]])) {
		$child     = $rest[1];
		$rel       = $res['children'][$child];
		$child_res = rest_api_resource($rel['resource'], $res['plugin']);

		if (count($rest) === 2 && $method === '') {
			$route['type']  = 'child';
			$route['child'] = $child;
			$route['label'] = '/' . $res['path'] . '/{id}/' . $child;

			if ($child_res !== null) {
				$route['cost'] = $child_res['cost'];
			}

			if ($read) {
				return $route;
			}

			// a child created under its parent: POST trees/1/items; Create refuses a child that cannot be created
			$route['parent'] = ['res' => $res, 'id' => $route['id'], 'field' => $rel['field'], 'child' => $child];
			$route['res']    = $child_res;
			$route['id']     = 0;

			return rest_api_route_create($route, $http);
		}

		// a child addressed through its parent: devices/1/graphs/12
		if (count($rest) === 3 && $child_res !== null) {
			$route['parent'] = ['res' => $res, 'id' => $route['id'], 'field' => $rel['field'], 'child' => $child];
			$route['res']    = $child_res;
			$route['cost']   = $child_res['cost'];
			$route['id']     = rest_api_route_id($child_res, $rest[2]);
			$route['label']  = '/' . $res['path'] . '/{id}/' . $child . '/{id}';

			return rest_api_route_item($route, $method, $http);
		}
	}

	if ($method !== '') {
		throw rest_api_unknown_method($method);
	}

	throw new Rest_Api_Error(404, 'UNKNOWN_PATH', 'Unknown path');
}

/**
 * The id of an item path segment: a positive integer, or text matching the
 * resource's id_pattern (plugins/thold).
 *
 * @param RestApiResource $res     Resource.
 * @param string          $segment Path segment.
 *
 * @return int|string
 *
 * @throws Rest_Api_Error
 */
function rest_api_route_id(array $res, string $segment) : int|string {
	$pattern = (string) ($res['id_pattern'] ?? '');

	if (!$res['item'] || ($pattern !== '' && !preg_match($pattern, $segment)) || ($pattern === '' && (!ctype_digit($segment) || strlen($segment) > 10))) {
		throw rest_api_item_error($res);
	}

	return $pattern === '' ? (int) $segment : $segment;
}

/**
 * Finish the route of an item: Get, Update (PATCH), Delete, or one of its
 * custom methods (GET for reads such as :render, POST for changes such as
 * :reindex).
 *
 * @param RestApiItemRoute $route  Route with res and id set.
 * @param string           $method Custom method after the colon, '' for none.
 * @param string           $http   HTTP method.
 *
 * @return RestApiItemRoute
 *
 * @throws Rest_Api_Error
 */
function rest_api_route_item(array $route, string $method, string $http = 'GET') : array {
	$res   = $route['res'];
	$read  = ($http === 'GET' || $http === 'HEAD');
	$write = rest_api_write_definition($res);
	$base  = isset($route['parent']) ? $route['label'] : '/' . $res['path'] . '/{id}';

	if ($method === '') {
		$allowed = array_merge(['GET'], isset($write['update']) ? ['PATCH'] : [], isset($write['delete']) ? ['DELETE'] : []);

		if ($read) {
			$route['type'] = 'item';

			return $route;
		}

		if (!in_array($http, $allowed, true)) {
			throw rest_api_method_error($http, implode(', ', $allowed));
		}

		$route['type']  = $http === 'PATCH' ? 'update' : 'delete';
		$route['cost']  = 5;
		$route['label'] = $http . ' ' . $base;

		return $route;
	}

	$methods = [
		'graphs'         => ['render' => ['graph-render', 10], 'export' => ['graph-export', 5], 'listColumns' => ['graph-columns', 1]],
		'graphTemplates' => ['listColumns' => ['template-columns', 1]],
	];

	if ($res['plugin'] === '' && isset($methods[$res['path']][$method])) {
		if (!$read) {
			throw rest_api_method_error($http, 'GET');
		}

		[$route['type'], $route['cost']] = $methods[$res['path']][$method];

		$route['label'] = $base . ':' . $method;

		return $route;
	}

	if (isset($write['methods'][$method])) {
		if ($http !== 'POST') {
			throw rest_api_method_error($http, 'POST');
		}

		$route['type']   = 'write-method';
		$route['method'] = $method;
		$route['cost']   = isset($write['methods'][$method]['operation']) ? 10 : 5;
		$route['label']  = 'POST ' . $base . ':' . $method;

		return $route;
	}

	throw rest_api_unknown_method($method);
}

/**
 * Route a Create: POST to a collection, or to a child collection under its
 * parent (the parent field is then set from the path).
 *
 * @param RestApiRoute $route Route with res set.
 * @param string       $http  HTTP method.
 *
 * @return RestApiRoute
 *
 * @throws Rest_Api_Error
 */
function rest_api_route_create(array $route, string $http) : array {
	$write = $route['res'] !== null ? rest_api_write_definition($route['res']) : null;

	if ($http !== 'POST' || !isset($write['create'])) {
		throw rest_api_method_error($http, isset($write['create']) ? 'GET, POST' : 'GET');
	}

	$route['type']  = 'create';
	$route['cost']  = 5;
	$route['label'] = 'POST ' . (isset($route['parent']) ? '/' . $route['parent']['res']['path'] . '/{id}/' . $route['parent']['child'] : '/' . $route['res']['path']);

	return $route;
}

/**
 * The concrete path a change acts on, with every id filled in:
 * trees/3/items for a Create under a parent, devices/1/graphs/12 for a
 * child through its parent, devices/12:poll for a custom method. Unlike
 * the route label, which replaces ids with {id} for statistics, it tells
 * two requests to different objects apart.
 *
 * @param RestApiRoute $route Route.
 *
 * @return string
 */
function rest_api_route_target(array $route) : string {
	if (isset($route['parent'])) {
		$path = $route['parent']['res']['path'] . '/' . $route['parent']['id'] . '/' . $route['parent']['child'];
	} else {
		$path = $route['res'] !== null ? $route['res']['path'] : trim($route['label'], '/');
	}

	if ((string) $route['id'] !== '' && (string) $route['id'] !== '0') {
		$path .= '/' . $route['id'];
	}

	return $path . (isset($route['method']) ? ':' . $route['method'] : '');
}

/**
 * The error for an HTTP method the path does not support. Like
 * grpc-gateway: 405 with UNIMPLEMENTED, and the methods it does support.
 *
 * @param string $http    Method used.
 * @param string $allowed Methods the path supports.
 *
 * @return Rest_Api_Error
 */
function rest_api_method_error(string $http, string $allowed) : Rest_Api_Error {
	$allow = implode(', ', array_unique(array_merge(explode(', ', $allowed), in_array('GET', explode(', ', $allowed), true) ? ['HEAD'] : [], ['OPTIONS'])));

	return new Rest_Api_Error(405, 'METHOD_NOT_ALLOWED', $http . ' is not supported here; this path allows ' . $allowed, ['method' => substr($http, 0, 16), 'allowed' => $allowed], ['Allow' => $allow]);
}

/**
 * Check that a child addressed through its parent (devices/1/graphs/12)
 * is visible and really belongs to that parent; NOT_FOUND otherwise, with
 * the nested name the caller used.
 *
 * @param RestApiChildRoute $route   Route with a parent.
 * @param int               $user_id Caller.
 *
 * @return void
 *
 * @throws Rest_Api_Error
 */
function rest_api_require_child(array $route, int $user_id) : void {
	$parent = $route['parent'];
	$name   = $parent['res']['path'] . '/' . $parent['id'] . '/' . $parent['child'] . '/' . $route['id'];

	rest_api_run_query($parent['res'], $user_id, ['read_mask' => 'id'], [['id', 'eq', [$parent['id']]]], true);

	try {
		rest_api_run_query($route['res'], $user_id, ['read_mask' => 'id'], [['id', 'eq', [$route['id']]], [$parent['field'], 'eq', [$parent['id']]]], true);
	} catch (Rest_Api_Error $e) {
		throw $e->reason === 'RESOURCE_NOT_FOUND' ? rest_api_not_found($route['res'], $name) : $e;
	}
}

/**
 * The error for a path below a collection that is not a valid item: the
 * collection has no Get method, or the id is not a positive integer.
 *
 * @param RestApiResource $res Resource.
 *
 * @return Rest_Api_Error
 */
function rest_api_item_error(array $res) : Rest_Api_Error {
	if (!$res['item']) {
		return new Rest_Api_Error(404, 'NO_ITEM_ENDPOINT', $res['title'] . ' has no Get method; filter the collection instead, for example ?filter=hostId=12');
	}

	if (!empty($res['id_pattern'])) {
		return new Rest_Api_Error(400, 'INVALID_RESOURCE_ID', 'Invalid ' . $res['title'] . ' id; list ' . $res['path'] . ' for the valid ids', [], [], 'name');
	}

	return new Rest_Api_Error(400, 'INVALID_RESOURCE_ID', 'Resource ids are positive integers, as in ' . $res['path'] . '/12', [], [], 'name');
}

/**
 * The error for a custom method the resource does not have.
 *
 * @param string $method Method name after the colon.
 *
 * @return Rest_Api_Error
 */
function rest_api_unknown_method(string $method) : Rest_Api_Error {
	return new Rest_Api_Error(404, 'UNKNOWN_METHOD', 'Unknown custom method ":' . substr($method, 0, 64) . '". Graphs support :render, :export and :listColumns, and graph templates :listColumns. The API description lists the methods and batches of each collection.');
}

/**
 * Parse a time parameter: unix time, now, relative (-1d, -6h, -30m, -2w, -90s),
 * or an ISO 8601 date/time (2026-12-01, 2026-12-01T08:00:00Z).
 *
 * @param mixed  $value   Raw value.
 * @param int    $default Default unix time.
 * @param int    $now     Current unix time.
 * @param string $field   Parameter name, for the error.
 *
 * @return int
 *
 * @throws Rest_Api_Error
 */
function rest_api_parse_time(mixed $value, int $default, int $now, string $field = 'start') : int {
	if ($value === null || $value === '') {
		return $default;
	}

	if (!is_scalar($value)) {
		throw new Rest_Api_Error(400, 'INVALID_TIME', 'Times must be unix time, now, relative like -1d, or a date', field: $field);
	}

	$value = strtolower(trim((string) $value));

	if ($value === 'now') {
		return $now;
	}

	if (preg_match('/^\d{9,11}$/', $value)) {
		return (int) $value;
	}

	if (preg_match('/^-(\d{1,6})([smhdw])$/', $value, $m)) {
		$mult = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400, 'w' => 604800];

		return $now - (int) $m[1] * $mult[$m[2]];
	}

	if (preg_match('/^\d{4}-\d{2}-\d{2}([ t]\d{2}:\d{2}(:\d{2})?)?(z|[+-]\d{2}:?\d{2})?$/', $value)) {
		$ts = strtotime(strtoupper($value));

		if ($ts !== false) {
			return $ts;
		}
	}

	throw new Rest_Api_Error(400, 'INVALID_TIME', 'Times must be unix time, now, relative like -1d, or a date like 2026-12-01 or 2026-12-01T08:00:00Z', field: $field);
}

/**
 * Validate the parameters shared by the image and data endpoints and work
 * out the time window: start/end, or a Cacti time span (timespan=last_day),
 * or the user's default time span.
 *
 * @param array<string,mixed> $params  Query parameters.
 * @param int                 $user_id Caller.
 * @param array<string>       $extra   Additional allowed parameter names.
 *
 * @return array{0:int,1:int,2:int|null,3:array<string,mixed>|null}
 *
 * @throws Rest_Api_Error
 */
function rest_api_graph_window(array $params, int $user_id, array $extra) : array {
	$allowed = array_merge(['start', 'end', 'timespan', 'anchor', 'rra_id', 'pretty'], $extra);

	foreach (array_keys($params) as $param) {
		if (!in_array($param, $allowed, true)) {
			throw new Rest_Api_Error(400, 'UNKNOWN_PARAMETER', 'Unknown query parameter "' . $param . '". Allowed: ' . implode(', ', $allowed), ['allowed' => $allowed], field: (string) $param);
		}
	}

	[$start, $end, $span] = rest_api_export_window($params, $user_id);

	$rra_id = null;

	if (isset($params['rra_id']) && $params['rra_id'] !== '') {
		if (!ctype_digit(rest_api_str($params['rra_id']))) {
			throw new Rest_Api_Error(400, 'INVALID_RRA_ID', 'rra_id must be an integer', field: 'rra_id');
		}

		$rra_id = rest_api_int($params['rra_id']);
	}

	return [$start, $end, $rra_id, $span];
}

/**
 * Ensure the caller may see a graph; 404 otherwise.
 *
 * @param int $graph_id Graph id.
 * @param int $user_id  Caller.
 *
 * @return void
 *
 * @throws Rest_Api_Error
 */
function rest_api_require_graph(int $graph_id, int $user_id) : void {
	$ok = db_fetch_cell_prepared('SELECT gl.id
		FROM graph_local AS gl
		WHERE gl.id = ?
		AND gl.id IN (' . rest_api_acl_graph_sql($user_id) . ')',
		[$graph_id]);

	if (empty($ok)) {
		throw rest_api_not_found(['title' => 'Graph', 'schema' => 'Graph'], 'graphs/' . $graph_id);
	}
}
