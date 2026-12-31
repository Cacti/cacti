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

/*
 * Request handlers.  The router's middleware authenticates the caller; each
 * handler returns the Response for one kind of route.
 */

use Cacti\Http\Request;
use Cacti\Http\Response;

/**
 * A JSON response with ETag support.
 *
 * @param int                  $status      HTTP status.
 * @param mixed                $data        Body data.
 * @param array<string,string> $headers     Extra headers.
 * @param string               $type        Content type.
 * @param bool                 $json_names  Write member names as JSON names; false for documents with their own names (openapi.json).
 * @param bool                 $conditional Answer a matching If-None-Match with 304; false when the ETag does not change with every member of the body.
 *
 * @return Response
 */
function rest_api_send(int $status, mixed $data, array $headers = [], string $type = 'application/json', bool $json_names = true, bool $conditional = true) : Response {
	$body = rest_api_response_body($data, $json_names);
	$etag = $headers['ETag'] ?? '"' . hash('sha256', $body) . '"';

	unset($headers['ETag']);

	// a change made with a retry key keeps its answer for the retries
	$state = rest_api_request_state();

	if ($state['request_id'] !== '') {
		rest_api_request_finish($state['key_id'], $state['request_id'], $status, $body, $state['committed']);
	}

	$headers['Cache-Control'] = 'private, no-cache';
	$headers['Vary']          = 'Authorization, Origin';

	if ($status === 200) {
		$headers['ETag'] = $etag;

		$match = rest_api_str($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');

		if ($conditional && $match !== '' && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true) && in_array($etag, array_map('trim', explode(',', $match)), true)) {
			return Response::empty(304, $headers);
		}
	}

	$headers['Content-Type'] = $type . '; charset=utf-8';

	return rest_api_body_response($body, $status, $headers);
}

/**
 * Raw bytes (images, CSV) as a response.
 *
 * @param string               $content Body.
 * @param string               $type    Content type.
 * @param array<string,string> $headers Extra headers.
 *
 * @return Response
 */
function rest_api_send_raw(string $content, string $type, array $headers = []) : Response {
	$headers['Content-Type']  = $type;
	$headers['Cache-Control'] = 'private, max-age=60';

	return rest_api_body_response($content, 200, $headers);
}

/**
 * A response with its length; HEAD gets the length and no body.
 *
 * @param string               $body    Body.
 * @param int                  $status  HTTP status.
 * @param array<string,string> $headers Headers.
 *
 * @return Response
 */
function rest_api_body_response(string $body, int $status, array $headers) : Response {
	$headers['Content-Length'] = (string) strlen($body);

	return new Response(($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD' ? '' : $body, $status, $headers);
}

/**
 * Remote collectors cannot render graphs locally unless RRDtool storage
 * is centralised.
 *
 * @return void
 *
 * @throws Rest_Api_Error
 */
function rest_api_require_local_rrd() : void {
	global $config;

	if ($config['poller_id'] > 1 && read_config_option('storage_location') == '') {
		throw new Rest_Api_Error(501, 'RENDERING_UNAVAILABLE', 'Graph rendering is only available on the main Cacti server');
	}

	include_once(CACTI_PATH_LIBRARY . '/rrd.php');
}

/**
 * Render a graph image: GET /graphs/{id}:render.
 *
 * @param RestApiRoute $route   Route.
 * @param int          $user_id Caller.
 *
 * @return Response
 *
 * @throws Rest_Api_Error
 */
function rest_api_graph_image(array $route, int $user_id) : Response {
	$query = rest_api_query_params();
	rest_api_require_local_rrd();
	rest_api_require_graph((int) $route['id'], $user_id);

	[$start, $end, $rra_id] = rest_api_graph_window($query, $user_id, ['format', 'width', 'height', 'legend']);

	$format = strtolower(rest_api_str($query['format'] ?? 'png'));

	if (!in_array($format, ['png', 'svg'], true)) {
		throw new Rest_Api_Error(400, 'INVALID_FORMAT', 'format must be png or svg', field: 'format');
	}

	$data = [
		'graph_start'  => $start,
		'graph_end'    => $end,
		'image_format' => $format === 'svg' ? 'svg+xml' : 'png',
	];

	foreach (['width' => [50, 3000], 'height' => [30, 3000]] as $param => [$min, $max]) {
		if (isset($query[$param]) && $query[$param] !== '') {
			if (!ctype_digit(rest_api_str($query[$param])) || rest_api_int($query[$param]) < $min || rest_api_int($query[$param]) > $max) {
				throw new Rest_Api_Error(400, 'VALUE_OUT_OF_RANGE', $param . ' must be between ' . $min . ' and ' . $max, ['min' => $min, 'max' => $max], field: $param);
			}

			$data['graph_' . $param] = rest_api_int($query[$param]);
		}
	}

	if (isset($query['legend']) && filter_var($query['legend'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === false) {
		$data['graph_nolegend'] = true;
	}

	$meta   = [];
	$output = rrdtool_function_graph((int) $route['id'], $rra_id, $data, '', $meta, $user_id);

	if (!is_string($output) || $output === '') {
		throw new Rest_Api_Error(500, 'RENDER_FAILED', 'RRDtool did not return an image. See the Cacti log for details.');
	}

	// RRDtool errors come back as a PNG even when SVG was requested
	if (strncmp($output, "\x89PNG", 4) === 0) {
		$type = 'image/png';
	} elseif (preg_match('/^\s*(<\?xml|<svg)/', substr($output, 0, 256))) {
		$type = 'image/svg+xml';
	} else {
		$type = 'application/octet-stream';
	}

	return rest_api_send_raw($output, $type);
}

/**
 * The export of one graph as a document. The caller has checked that the
 * graph is visible and that this host has the RRD files.
 *
 * @param int                                                      $graph_id Graph.
 * @param int                                                      $user_id  Caller.
 * @param array{0:int,1:int,2:int|null,3:array<string,mixed>|null} $window   Time window from rest_api_graph_window().
 * @param mixed                                                    $columns  Export columns asked for, null for all.
 *
 * @return RestApiExportDoc
 *
 * @throws Rest_Api_Error
 */
function rest_api_graph_document(int $graph_id, int $user_id, array $window, mixed $columns) : array {
	[$start, $end, $rra_id, $span] = $window;

	$available = rest_api_graph_export_columns($graph_id);
	$wanted    = rest_api_export_selection($columns, $available);

	$xmeta = [];
	$xport = rrdtool_function_xport($graph_id, $rra_id ?? 0, ['graph_start' => $start, 'graph_end' => $end, 'export_csv' => true], $xmeta, $user_id);

	if (!is_array($xport) || !isset($xport['meta'])) {
		throw new Rest_Api_Error(500, 'EXPORT_FAILED', 'RRDtool did not return data. The RRD files of this graph may not exist yet; see the Cacti log.');
	}

	/** @var RestApiXport $xport */
	/** @var array<string,array<int,array<string,scalar|null>>> $xmeta */
	return rest_api_export_document($xport, $xmeta, $available, $wanted, $span);
}

/**
 * Export the data series behind a graph, as JSON or as the same CSV that
 * Cacti's graph_xport.php produces: GET /graphs/{id}:export.
 *
 * @param RestApiRoute         $route   Route.
 * @param int                  $user_id Caller.
 * @param array<string,string> $headers Rate limit headers.
 *
 * @return Response
 *
 * @throws Rest_Api_Error
 */
function rest_api_graph_data(array $route, int $user_id, array $headers) : Response {
	$query = rest_api_query_params();
	rest_api_require_local_rrd();
	rest_api_require_graph((int) $route['id'], $user_id);

	$window = rest_api_graph_window($query, $user_id, ['columns', 'format']);

	$format = strtolower(rest_api_str($query['format'] ?? 'json'));

	if (!in_array($format, ['json', 'csv'], true)) {
		throw new Rest_Api_Error(400, 'INVALID_FORMAT', 'format must be json or csv', field: 'format');
	}

	$doc = rest_api_graph_document((int) $route['id'], $user_id, $window, $query['columns'] ?? null);

	if ($format === 'csv') {
		$name = preg_replace('/[^A-Za-z0-9._ -]/', '', $doc['title']) ?: 'graph_export';

		$headers['Content-Disposition'] = 'attachment; filename="' . $name . '.csv"';

		return rest_api_send_raw(rest_api_export_csv($doc), 'text/csv; charset=utf-8', $headers);
	}

	return rest_api_send(200, $doc, $headers);
}

/**
 * Send a google.rpc.Status error response.
 *
 * @param Rest_Api_Error       $e       Error.
 * @param array<string,string> $headers Extra headers (rate limit headers).
 *
 * @return Response
 */
function rest_api_send_error(Rest_Api_Error $e, array $headers = []) : Response {
	return rest_api_send($e->status, rest_api_error_body($e), array_merge($headers, $e->headers));
}

/**
 * Close the accounting of a request.  It runs at shutdown because a core
 * function called by a change can write rows and then exit.
 *
 * @return void
 */
function rest_api_request_shutdown() : void {
	$state = rest_api_request_state();

	try {
		rest_api_request_abandoned();
	} catch (Throwable $e) {
		cacti_log('WARNING: RESTAPI could not release a retry key: ' . $e->getMessage(), false, 'RESTAPI');
	}

	try {
		rest_api_usage_record(
			(int) $state['key_id'],
			(int) $state['user_id'],
			(string) $state['label'],
			(string) $state['ip'],
			(int) http_response_code(),
			rest_api_response_bytes(),
			(int) round((microtime(true) - $state['start']) * 1000)
		);
	} catch (Throwable $e) {
		cacti_log('WARNING: RESTAPI usage accounting failed: ' . $e->getMessage(), false, 'RESTAPI');
	}
}

/**
 * Router middleware for every versioned route: no handler runs until the
 * request carries a valid API key, so a new route cannot be left open.
 *
 * @param Request                    $request Request.
 * @param callable(Request):Response $next    The rest of the route.
 *
 * @return Response
 */
function rest_api_middleware(Request $request, callable $next) : Response {
	$state          = &rest_api_request_state();
	$state['ip']    = (string) get_client_addr();
	$state['start'] = microtime(true);

	register_shutdown_function('rest_api_request_shutdown');

	// CORS headers go on every response, errors included, so a web page can read them
	$preflight = $request->isMethod('OPTIONS');
	$common    = rest_api_common_headers() + rest_api_cors_headers($request->header('Origin') ?? '', rest_api_setting('rest_api_cors_origins'), $preflight);

	if ($preflight) {
		$state['label'] = '(preflight)';

		return Response::empty(204, ['Allow' => 'GET, HEAD, POST, PATCH, DELETE, OPTIONS'] + $common);
	}

	try {
		rest_api_query_params($request->allQuery());

		if (!in_array($request->method(), ['GET', 'HEAD', 'POST', 'PATCH', 'DELETE'], true)) {
			throw new Rest_Api_Error(405, 'METHOD_NOT_ALLOWED', 'Only GET, HEAD, POST, PATCH, DELETE and OPTIONS are supported.', ['method' => substr(preg_replace('/[^A-Z]/', '', $request->method()) ?? '', 0, 16)], ['Allow' => 'GET, HEAD, POST, PATCH, DELETE, OPTIONS']);
		}

		rest_api_authenticate($request);

		$response = $next($request);
	} catch (Rest_Api_Error $e) {
		$response = rest_api_send_error($e, $state['headers']);
	} catch (Throwable $e) {
		cacti_log('ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine(), false, 'RESTAPI');

		$response = rest_api_send_error(new Rest_Api_Error(500, 'INTERNAL_ERROR', 'The request could not be completed. See the Cacti log for details.'), $state['headers']);
	}

	foreach ($common as $name => $value) {
		$response = $response->withHeader($name, $value);
	}

	rest_api_response_bytes(strlen($response->body()));

	return $response;
}

/**
 * Identify the caller from the API key and keep it in the request state.
 *
 * @param Request $request Request.
 *
 * @return void
 *
 * @throws Rest_Api_Error
 */
function rest_api_authenticate(Request $request) : void {
	$state = &rest_api_request_state();

	if (rest_api_setting('rest_api_require_https') == 'on' && !rest_api_request_is_https()) {
		throw new Rest_Api_Error(403, 'HTTPS_REQUIRED', 'The REST API only accepts HTTPS requests');
	}

	$state['label'] = '(auth)';

	if (rest_api_authfail_blocked($state['ip'])) {
		throw new Rest_Api_Error(429, 'AUTH_FAILURES_EXCEEDED', 'Too many failed authentication attempts from this address', [], ['Retry-After' => '300']);
	}

	$token = rest_api_bearer_token();

	if ($token === '') {
		throw new Rest_Api_Error(401, 'API_KEY_MISSING', 'Send an API key as: Authorization: Bearer <key>', [], ['WWW-Authenticate' => 'Bearer realm="Cacti"']);
	}

	$auth = rest_api_key_authenticate($token, $state['ip']);

	if (!is_array($auth)) {
		// only guesses count: a client that still uses an old key would block every other client at its address
		if ($auth === 'malformed' || $auth === 'invalid') {
			rest_api_authfail_record($state['ip']);
		}

		throw rest_api_auth_error($auth);
	}

	$state['key']     = $auth['key'];
	$state['user']    = $auth['user'];
	$state['key_id']  = (int) $auth['key']['id'];
	$state['user_id'] = (int) $auth['user']['id'];
	$state['scopes']  = (string) $auth['key']['scopes'];

	rest_api_key_touch($auth['key'], $state['ip'], $request->path());

	// operations return the resource they acted on only as this caller may read it now
	rest_api_operation_viewer($state['user_id'], $state['scopes']);
}

/**
 * Charge the caller's rate limit; the headers go on the response either way.
 *
 * @param float $cost Tokens the request costs.
 *
 * @return void
 *
 * @throws Rest_Api_Error
 */
function rest_api_charge(float $cost) : void {
	$state            = &rest_api_request_state();
	$rate             = rest_api_rate_check($state['user_id'], $cost);
	$state['headers'] = $rate['headers'];

	if (!$rate['allowed']) {
		throw new Rest_Api_Error(429, 'RATE_LIMIT_EXCEEDED', $rate['level'] === 'system' ? 'The API is busy; the system wide rate limit was reached' : 'Your rate limit was reached', ['limit' => $rate['level']], $rate['headers']);
	}
}

/**
 * Middleware for the info, status and plugin routes that predate API keys.
 * They return whole tables without row permissions, so they need an API
 * administrator and a key that is not limited to some collections.
 *
 * @param Request                    $request Request.
 * @param callable(Request):Response $next    The rest of the route.
 *
 * @return Response
 *
 * @throws Rest_Api_Error
 */
function rest_api_admin_middleware(Request $request, callable $next) : Response {
	$state          = &rest_api_request_state();
	$state['label'] = substr(trim($request->path(), '/'), 0, 96);

	rest_api_charge(1.0);

	if ($state['scopes'] !== '*' || !rest_api_user_is_admin($state['user_id'])) {
		throw new Rest_Api_Error(403, 'PERMISSION_DENIED', 'This path needs the REST API Administration permission and a key for every collection');
	}

	$response = $next($request);

	foreach ($state['headers'] as $name => $value) {
		$response = $response->withHeader($name, $value);
	}

	return $response;
}

/**
 * Serve one resource request for the authenticated caller.
 *
 * @param Request $request Request, with the path below the version in the path parameter.
 *
 * @return Response
 *
 * @throws Rest_Api_Error
 */
function rest_api_handle(Request $request) : Response {
	$state = &rest_api_request_state();
	$user  = $state['user'];
	$key   = $state['key'];

	if ($state['user_id'] <= 0) {
		throw new Rest_Api_Error(401, 'API_KEY_MISSING', 'Send an API key as: Authorization: Bearer <key>', [], ['WWW-Authenticate' => 'Bearer realm="Cacti"']);
	}

	rest_api_detect_request_base(rawurldecode($request->path()));

	$segments = array_values(array_filter(explode('/', $request->param('path') ?? ''), 'rest_api_is_nonempty_string'));

	$route          = rest_api_route($segments, $request->method());
	$state['label'] = $route['label'];

	$cost    = rest_api_batch_cost($route);
	$refusal = rest_api_batch_refusal($route, $state['user_id'], $cost);

	// a refused batch still costs one of its items
	rest_api_charge($refusal === null ? $cost : (float) $route['cost']);

	if ($refusal !== null) {
		throw $refusal;
	}

	if ($route['res'] !== null && (!rest_api_resource_allowed($route['res'], $state['user_id'], $state['scopes']) || (isset($route['parent']) && !rest_api_resource_allowed($route['parent']['res'], $state['user_id'], $state['scopes'])))) {
		throw new Rest_Api_Error(404, 'UNKNOWN_COLLECTION', 'Unknown collection. See /v1/resources for the list.');
	}

	if (in_array($route['type'], ['create', 'update', 'delete', 'write-method', 'batch-create', 'batch-update', 'batch-delete'], true)) {
		// a change must find the object it changes, even a device the user hides once disabled, through its parent too;
		// it checks its parent after its retry key and under its lock, so a retried Delete is replayed rather than 404
		rest_api_acl_hide_disabled(false);

		return rest_api_write_dispatch($route, $user, $key, $state['headers']);
	}

	if (isset($route['parent']) && $route['res'] !== null) {
		rest_api_require_child($route, $state['user_id']);
	}

	return rest_api_dispatch($route, $user, $key, $state['headers']);
}

/**
 * Execute a resolved route.
 *
 * @param RestApiRoute         $route   Route.
 * @param RestApiRow           $user    User row.
 * @param RestApiRow           $key     Key row.
 * @param array<string,string> $headers Rate limit headers.
 *
 * @return Response
 *
 * @throws Rest_Api_Error
 */
function rest_api_dispatch(array $route, array $user, array $key, array $headers) : Response {
	$query     = rest_api_query_params();
	$user_id   = (int) $user['id'];
	$scopes    = (string) $key['scopes'];
	$base      = rest_api_base_url();
	$route_res = $route['res'];

	switch ($route['type']) {
		case 'insight':
			$tool = rest_api_insights($user_id, $scopes)[REST_API_INSIGHTS[$route['child']]] ?? null;

			if ($tool === null) {
				throw new Rest_Api_Error(404, 'UNKNOWN_PATH', 'Monitoring operation unavailable');
			}

			if (str_starts_with($route['child'], 'graphs/')) {
				rest_api_require_local_rrd();
				rest_api_require_graph((int) $route['id'], $user_id);
			}

			return rest_api_send(200, rest_api_insight_run($route, $tool, $query), $headers, 'application/json', false);
		case 'metrics':
			if ($scopes !== '*' || !rest_api_user_is_admin($user_id) || !rest_api_user_has_realm($user_id, 'host.php')) {
				throw new Rest_Api_Error(403, 'PERMISSION_DENIED', 'Metrics require an unrestricted key, API administration and device access');
			}

			$headers['Content-Type']  = 'text/plain; version=0.0.4; charset=utf-8';
			$headers['Cache-Control'] = 'private, no-store';

			return rest_api_body_response(rest_api_metrics($user_id), 200, $headers);
		case 'sync':
			if ($route_res === null || array_diff(array_keys($query), ['pretty'])) {
				throw new Rest_Api_Error(400, 'UNKNOWN_PARAMETER', 'Send inventory cursors in the request body');
			}

			return rest_api_send(200, rest_api_inventory_sync($route_res, $user_id, rest_api_request_body()), $headers);
		case 'index':
			$list = [];

			foreach (rest_api_user_resources($user_id, $scopes) as $res) {
				$list[] = ['name' => $res['path'], 'title' => $res['title'], 'plugin' => $res['plugin'] === '' ? null : $res['plugin'], 'href' => $base . '/' . $res['path']];
			}

			return rest_api_send(200, [
				'api'           => REST_API_API_VERSION,
				'openapi'       => $base . '/openapi.json',
				'proto'         => $base . '/restapi.proto',
				'resources_doc' => $base . '/resources',
				'resources'     => $list,
			], $headers);
		case 'me':
			$user_limits   = rest_api_user_limits($user_id);
			$system_limits = rest_api_system_limits();

			return rest_api_send(200, [
				'user' => [
					'id'        => $user_id,
					'username'  => $user['username'],
					'full_name' => $user['full_name'],
				],
				'key' => [
					'id'      => (int) $key['id'],
					'name'    => $key['name'],
					'prefix'  => 'cacti_' . $key['prefix'],
					'scopes'  => $scopes === '*' ? ['*'] : explode(',', $scopes),
					'expires' => empty($key['expires']) ? null : date('c', (int) strtotime((string) $key['expires'])),
					'status'  => rest_api_key_status($key),
				],
				'rate_limits' => [
					'user'   => ['requests_per_minute' => $user_limits['rpm'], 'burst' => $user_limits['burst'], 'override' => $user_limits['override']],
					'system' => ['requests_per_minute' => $system_limits['rpm'], 'burst' => $system_limits['burst']],
				],
				'resources' => array_values(array_map(function (array $res): string {
					return $res['path'];
				}, rest_api_user_resources($user_id, $scopes))),
			], $headers);
		case 'version':
			return rest_api_send(200, [
				'api'    => REST_API_API_VERSION,
				'plugin' => CACTI_VERSION,
				'cacti'  => CACTI_VERSION,
			], $headers);
		case 'health':
			$data = [
				'status'   => 'ok',
				'time'     => date('c'),
				'database' => db_fetch_cell('SELECT 1') == 1 ? 'ok' : 'error',
			];

			if (rest_api_user_has_realm($user_id, ['pollers.php'])) {
				$last = db_fetch_cell('SELECT MAX(last_update) FROM poller');

				$data['poller'] = [
					'last_update' => (empty($last) || strpos(rest_api_str($last), '0000-00-00') === 0) ? null : date('c', (int) strtotime(rest_api_str($last))),
					'stats'       => rest_api_str(read_config_option('stats_poller')),
				];
			}

			return rest_api_send(200, $data, $headers);
		case 'openapi':
			return rest_api_send(200, rest_api_openapi_spec($user_id, $scopes), $headers, 'application/json', false);
		case 'proto':
			return rest_api_send_raw(rest_api_proto_spec($user_id, $scopes), 'text/plain; charset=utf-8');
		case 'resources':
			return rest_api_send(200, ['resources' => rest_api_column_reference($user_id, $scopes)], $headers);
		case 'resource-one':
			foreach (rest_api_column_reference($user_id, $scopes) as $entry) {
				if ($entry['path'] === '/' . $route['child'] || $entry['name'] === $route['child']) {
					return rest_api_send(200, $entry, $headers);
				}
			}

			throw new Rest_Api_Error(404, 'UNKNOWN_COLLECTION', 'Unknown collection. See /v1/resources for the list.');
		case 'list':
			if ($route_res !== null) {
				return rest_api_send(200, rest_api_list_response($route_res, rest_api_run_query($route_res, $user_id, $query, [], false, $route_res['path'])), $headers);
			}

			break;
		case 'item':
			if ($route_res !== null) {
				$data = rest_api_item_document($route_res, $route['id'], $user_id, $query);

				// a resource that can be changed carries its etag (AIP-154); without a read mask it is also the ETag header, for If-Match
				if (isset($data['etag']) && !isset($query['read_mask'])) {
					$headers['ETag'] = '"' . rest_api_str($data['etag']) . '"';
				}

				// the edit guard leaves out members that change on their own, so it cannot tell the client its copy is current
				return rest_api_send(200, $data, $headers, 'application/json', true, !isset($data['etag']) || !cacti_sizeof(rest_api_write_definition($route_res)['etag_ignore'] ?? []));
			}

			break;
		case 'batch-get':
			if ($route_res !== null) {
				return rest_api_send(200, rest_api_batch_get($route_res, $user_id, $query), $headers);
			}

			break;
		case 'batch-export':
			if ($route_res !== null) {
				return rest_api_send(200, rest_api_batch_export($route_res, $user_id, $query), $headers);
			}

			break;
		case 'child':
			if ($route_res === null) {
				break;
			}

			$rel       = $route_res['children'][$route['child']];
			$child_res = rest_api_resource($rel['resource'], $route_res['plugin']);

			if ($child_res === null || !rest_api_resource_allowed($child_res, $user_id, $scopes)) {
				throw new Rest_Api_Error(404, 'UNKNOWN_COLLECTION', 'Unknown collection. See /v1/resources for the list.');
			}

			// the parent must be visible before its children are listed
			rest_api_run_query($route_res, $user_id, ['read_mask' => 'id'], [['id', 'eq', [$route['id']]]], true);

			$parent = $route_res['path'] . '/' . $route['id'] . '/' . $route['child'];
			$result = rest_api_run_query($child_res, $user_id, $query, [[$rel['field'], 'eq', [$route['id']]]], false, $parent);

			return rest_api_send(200, rest_api_list_response($child_res, $result), $headers);
		case 'graph-render':
			return rest_api_graph_image($route, $user_id);
		case 'graph-export':
			return rest_api_graph_data($route, $user_id, $headers);
		case 'graph-columns':
			rest_api_require_graph((int) $route['id'], $user_id);

			return rest_api_send(200, [
				'graph'   => 'graphs/' . $route['id'],
				'columns' => rest_api_graph_export_columns((int) $route['id']),
			], $headers);
		case 'template-columns':
			if ($route_res === null) {
				break;
			}

			rest_api_run_query($route_res, $user_id, ['read_mask' => 'id'], [['id', 'eq', [$route['id']]]], true);

			return rest_api_send(200, [
				'graph_template' => 'graphTemplates/' . $route['id'],
				'note'           => 'Every graph created from this template exports these columns (col1, col2, ...) in this order. Legend variables such as |host_description| or |query_ifName| are filled in per graph; use /graphs/{id}:listColumns for the exact legends of one graph.',
				'columns'        => rest_api_template_export_columns((int) $route['id']),
			], $headers);
		case 'timespans':
			$list = [];

			foreach (rest_api_timespans() as $span) {
				[$start, $end] = rest_api_timespan_window($span['id'], 'poller', $user_id);

				$list[] = $span + ['start' => $start, 'end' => $end, 'start_date' => date('Y-m-d H:i:s', $start), 'end_date' => date('Y-m-d H:i:s', $end)];
			}

			return rest_api_send(200, ['timespans' => $list], $headers);
	}

	throw new Rest_Api_Error(404, 'UNKNOWN_PATH', 'Unknown path');
}

/**
 * One object as a Get returns it, with its etag when it can be changed.
 *
 * @param RestApiResource     $res     Resource.
 * @param int|string          $id      Id.
 * @param int                 $user_id Caller.
 * @param array<string,mixed> $params  Query parameters.
 *
 * @return array<string,mixed>
 *
 * @throws Rest_Api_Error
 */
function rest_api_item_document(array $res, int|string $id, int $user_id, array $params) : array {
	$data  = rest_api_run_query($res, $user_id, $params, [['id', 'eq', [$id]]], true)['data'];
	$data  = is_array($data) ? $data : [];
	$write = rest_api_write_definition($res);

	if ($write !== null && empty($res['row_format'])) {
		$full         = isset($params['read_mask']) ? rest_api_run_query($res, $user_id, [], [['id', 'eq', [$id]]], true)['data'] : $data;
		$data['etag'] = rest_api_write_etag($write, $id, is_array($full) ? $full : []);
	}

	return $data;
}

/**
 * Read and decode the request body.
 *
 * @return array<string,mixed>
 *
 * @throws Rest_Api_Error
 */
function rest_api_request_body() : array {
	$raw = file_get_contents('php://input', false, null, 0, REST_API_WRITE_MAX_BODY + 1);

	return rest_api_write_parse_body($raw === false ? '' : $raw, rest_api_str($_SERVER['CONTENT_TYPE'] ?? ($_SERVER['HTTP_CONTENT_TYPE'] ?? '')));
}

/**
 * Query parameters a change accepts besides the retry key and pretty.
 *
 * @param string       $type  Route type.
 * @param RestApiWrite $write Write definition.
 *
 * @return array<string>
 */
function rest_api_write_params(string $type, array $write) : array {
	return match ($type) {
		'update' => ['update_mask'],
		'delete' => array_merge(['etag'], $write['delete_params'] ?? []),
		default  => [],
	};
}

/**
 * The function that makes a Create, Update or Delete of a collection.
 *
 * @param RestApiWrite $write  Write definition.
 * @param string       $action create, update or delete.
 *
 * @return callable-string
 *
 * @throws Rest_Api_Error
 */
function rest_api_write_handler(array $write, string $action) : string {
	$handler = match ($action) {
		'create' => $write['create'] ?? null,
		'update' => $write['update'] ?? null,
		default  => $write['delete'] ?? null,
	};

	if ($handler === null) {
		throw new Rest_Api_Error(500, 'INTERNAL_ERROR', 'The collection has no ' . $action . ' handler');
	}

	return $handler;
}

/**
 * Make a change: Create, Update, Delete or a custom method. The caller
 * must hold REST API Edit and the Cacti permission for the object; the
 * object must be visible to them; an etag or If-Match guards against
 * changing something that changed meanwhile; a retry key makes a repeat
 * of the same request return the first answer.
 *
 * @param RestApiRoute         $route   Route.
 * @param RestApiRow           $user    User row.
 * @param RestApiRow           $key     Key row.
 * @param array<string,string> $headers Rate limit headers.
 *
 * @return Response
 *
 * @throws Rest_Api_Error
 */
function rest_api_write_dispatch(array $route, array $user, array $key, array $headers) : Response {
	$query = rest_api_query_params();
	$res   = $route['res'];

	if ($res === null) {
		throw new Rest_Api_Error(404, 'UNKNOWN_PATH', 'Unknown path');
	}

	$route['res'] = $res;

	$write   = rest_api_write_definition($res) ?? ['fields' => []];
	$user_id = (int) $user['id'];
	$key_id  = (int) $key['id'];
	$type    = $route['type'];
	$batch   = str_starts_with($type, 'batch-');
	$ctx     = ['user_id' => $user_id, 'key_id' => $key_id, 'scopes' => (string) $key['scopes'], 'allowed_cidrs' => (string) $key['allowed_cidrs'], 'expires' => $key['expires'] ?? null, 'grace_until' => $key['grace_until'] ?? null, 'username' => (string) $user['username']];

	rest_api_write_allowed($write, $user_id);

	// a change must find the object it changes, even a device the user hides once disabled
	rest_api_acl_hide_disabled(false);

	$allowed = array_merge(['request_id', 'pretty'], rest_api_write_params($type, $write));

	if (in_array($type, ['create', 'update'], true) && in_array($res['path'], ['devices', 'sites'], true)) {
		$allowed[] = 'validate_only';

		if (array_key_exists('validate_only', $query) && !in_array($query['validate_only'], ['true', 'false'], true)) {
			throw new Rest_Api_Error(400, 'INVALID_VALUE', 'validateOnly must be true or false', field: 'validateOnly');
		}
	}

	foreach (array_keys($query) as $param) {
		if (!in_array($param, $allowed, true)) {
			$names = rest_api_json_names($allowed);

			throw new Rest_Api_Error(400, 'UNKNOWN_PARAMETER', 'Unknown query parameter "' . substr(rest_api_json_name((string) $param), 0, 64) . '". Allowed: ' . implode(', ', $names), ['allowed' => $names], [], (string) $param);
		}
	}

	$body = rest_api_request_body();

	// Cacti functions record who made a change from the session
	$_SESSION['sess_user_id'] = $user_id;

	// a custom method's whole request message is its body, retry key included
	$body_request_ids = $type === 'write-method' || $batch ? rest_api_request_id_from_body($body) : [];
	$request_id       = rest_api_request_id(rest_api_str($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ''), $query['request_id'] ?? null, ...$body_request_ids);

	if (($query['validate_only'] ?? '') === 'true') {
		// A preview consumes no retry key. A later write with the same key must run.
		$preview = rest_api_write_perform($route, $write, $ctx, $body, $query, rest_api_str($_SERVER['HTTP_IF_MATCH'] ?? ''));

		return rest_api_send(200, $preview, $headers);
	}

	if ($request_id !== '') {
		$stored = rest_api_request_begin($key_id, $request_id, rest_api_request_fingerprint($type, rest_api_route_target($route), $query, $body));

		if ($stored !== null) {
			if ($stored['status'] === 200 && $batch) {
				$stored['body'] = rest_api_batch_replay_body($route, $write, $user_id, $stored['body']);
			} elseif ($stored['status'] === 200 && $type !== 'delete') {
				$stored['body'] = rest_api_write_replay_body($route, $write, $user_id, $stored['body']);
			}

			$headers['Idempotent-Replayed'] = 'true';
			$headers['Content-Type']        = 'application/json; charset=utf-8';

			return rest_api_body_response($stored['body'], $stored['status'], $headers);
		}

		$state               = &rest_api_request_state();
		$state['request_id'] = $request_id;
	}

	$data = $batch ? rest_api_batch_write($route, $write, $ctx, $body) : rest_api_write_perform($route, $write, $ctx, $body, $query, rest_api_str($_SERVER['HTTP_IF_MATCH'] ?? ''));

	if (is_array($data) && isset($data['etag'])) {
		$headers['ETag'] = '"' . rest_api_str($data['etag']) . '"';
	}

	return rest_api_send(200, $data, $headers);
}

/**
 * Make one change: check it, make it and read the object back.
 *
 * @param RestApiItemRoute    $route    Route.
 * @param RestApiWrite        $write    Write definition.
 * @param array<string,mixed> $ctx      Caller.
 * @param array<string,mixed> $body     Request body, without the retry key.
 * @param array<string,mixed> $params   Query parameters.
 * @param string              $if_match If-Match header.
 *
 * @return array<string,mixed>|stdClass The object or operation; empty for a Delete.
 *
 * @throws Rest_Api_Error
 */
function rest_api_write_perform(array $route, array $write, array $ctx, array $body, array $params, string $if_match) : array|stdClass {
	$res     = $route['res'];
	$type    = $route['type'];
	$user_id = rest_api_int($ctx['user_id']);

	$name = $res['path'] . '/' . $route['id'];

	if ($type === 'create') {
		if (isset($route['parent'])) {
			$parent = $route['parent'];

			// the parent must be visible, and the body may not name another one
			rest_api_run_query($parent['res'], $user_id, ['read_mask' => 'id'], [['id', 'eq', [$parent['id']]]], true);

			foreach (array_keys($body) as $member) {
				if (rest_api_field_key((string) $member, [$parent['field'] => true]) !== null) {
					if ($body[$member] != $parent['id']) {
						throw new Rest_Api_Error(400, 'INVALID_VALUE', rest_api_json_name($parent['field']) . ' must be ' . $parent['id'] . ', the parent in the path', [], [], rest_api_json_name($parent['field']));
					}

					unset($body[$member]);
				}
			}

			$body[$parent['field']] = (int) $parent['id'];
		}

		$values = rest_api_write_values($body, rest_api_write_fields($write, true), array_keys($res['fields']), true);

		if (($params['validate_only'] ?? '') === 'true') {
			return rest_api_preview($res, $write, $user_id, $values);
		}

		// a core function can write rows and then exit or fail, so from here a retry must not create a second object
		rest_api_request_committed();

		$created = call_user_func(rest_api_write_handler($write, 'create'), $values, $ctx);
		$id      = is_array($created) ? $created['id'] : $created;

		if (!is_int($id) && !is_string($id)) {
			throw new Rest_Api_Error(500, 'SAVE_FAILED', 'The object was not created. See the Cacti log for details.');
		}

		// the object exists now: log it even if the caller cannot read it back
		rest_api_write_log($ctx, 'create', $res['path'] . '/' . $id);

		$data         = rest_api_write_read_created($res, $user_id, $id, $values, rest_api_write_fields($write, true));
		$data['etag'] = rest_api_write_etag($write, $id, $data);

		return rest_api_request_created($data, is_array($created) ? (array) ($created['extra'] ?? []) : []);
	}

	// read, check the guards and change under one lock, so two changes from the same etag cannot both succeed
	$lock = rest_api_write_lock($name);

	// also when a Cacti function exits
	register_shutdown_function('rest_api_write_unlock', $name, $lock);

	try {
		return rest_api_write_change($route, $write, $ctx, $body, $params, $if_match);
	} finally {
		rest_api_write_unlock($name, $lock);
	}
}

/**
 * Update, delete or run a custom method on an object whose lock is held.
 *
 * @param RestApiItemRoute    $route    Route.
 * @param RestApiWrite        $write    Write definition.
 * @param array<string,mixed> $ctx      Caller.
 * @param array<string,mixed> $body     Request body, without the retry key.
 * @param array<string,mixed> $params   Query parameters.
 * @param string              $if_match If-Match header.
 *
 * @return array<string,mixed>|stdClass The object or operation; empty for a Delete.
 *
 * @throws Rest_Api_Error
 */
function rest_api_write_change(array $route, array $write, array $ctx, array $body, array $params, string $if_match) : array|stdClass {
	$res     = $route['res'];
	$id      = $route['id'];
	$type    = $route['type'];
	$name    = $res['path'] . '/' . $id;
	$user_id = rest_api_int($ctx['user_id']);

	$get = function (int|string $id) use ($res, $user_id): array {
		$data = rest_api_run_query($res, $user_id, [], [['id', 'eq', [$id]]], true)['data'];

		return is_array($data) ? $data : [];
	};

	if (isset($route['parent'])) {
		rest_api_require_child($route, $user_id);
	}

	$current = $get($id);
	$etag    = rest_api_write_etag($write, $id, $current);

	if (isset($write['authorize'])) {
		call_user_func($write['authorize'], (int) $id, $user_id);
	}

	if ($type === 'delete' && isset($params['etag']) && is_string($params['etag'])) {
		$body['etag'] = $params['etag'];
	}

	if (empty($res['row_format'])) {
		rest_api_etag_check($if_match, $body, $etag, $name);
	}

	switch ($type) {
		case 'update':
			$fields = rest_api_write_fields($write, false);

			// AIP-203: an immutable field may be sent back unchanged, never changed
			foreach ($write['fields'] as $field_name => $field) {
				if (empty($field['create_only'])) {
					continue;
				}

				foreach ($body as $member => $value) {
					if (rest_api_field_key((string) $member, [$field_name => true]) !== null && array_key_exists($field_name, $current) && $value != $current[$field_name]) {
						throw new Rest_Api_Error(400, 'IMMUTABLE_FIELD', rest_api_json_name($field_name) . ' cannot be changed after the object is created', ['field' => rest_api_json_name($field_name)], [], rest_api_json_name($field_name));
					}
				}
			}

			$values = rest_api_write_values($body, $fields, array_keys($res['fields']), false, rest_api_write_mask($params['update_mask'] ?? null, $fields, $body));

			if (($params['validate_only'] ?? '') === 'true') {
				return rest_api_preview($res, $write, $user_id, $values, $current);
			}

			if (cacti_sizeof($values)) {
				call_user_func(rest_api_write_handler($write, 'update'), $id, $values, $current, $ctx);

				rest_api_request_committed();
				rest_api_write_log($ctx, 'update', $name, array_keys($values));
			}

			$data         = $get($id);
			$data['etag'] = rest_api_write_etag($write, $id, $data);

			return $data;
		case 'delete':
			call_user_func(rest_api_write_handler($write, 'delete'), $id, $params, $current, $ctx);

			rest_api_request_committed();
			rest_api_write_log($ctx, 'delete', $name);

			// google.protobuf.Empty
			return new stdClass();
		case 'write-method':
			$method = $route['method'] ?? '';
			$def    = $write['methods'][$method] ?? [];

			if (isset($def['operation'])) {
				$arguments = ['device_id' => (int) $id];

				if (isset($def['prepare'])) {
					$extra     = call_user_func($def['prepare'], (int) $id);
					$arguments = is_array($extra) ? $arguments + $extra : $arguments;
				}

				$operation = rest_api_operation_create($user_id, rest_api_int($ctx['key_id']), $def['operation'], $name, $arguments);
				$handler   = rest_api_operation_handlers()[$def['operation']] ?? null;

				rest_api_request_committed();

				if ($handler !== null && !$handler['after_poll']) {
					rest_api_operations_kick();
				}

				rest_api_write_log($ctx, $method, $name, ['operations/' . $operation]);

				return rest_api_operation_document_for_viewer(rest_api_operation_row($operation));
			}

			if (!isset($def['handler'])) {
				throw new Rest_Api_Error(500, 'INTERNAL_ERROR', 'The method ' . $method . ' has no handler');
			}

			call_user_func($def['handler'], $id, $body, $current, $ctx);

			rest_api_request_committed();
			rest_api_write_log($ctx, $method, $name);

			if (!empty($def['empty'])) {
				return new stdClass();
			}

			$data         = $get($id);
			$data['etag'] = rest_api_write_etag($write, $id, $data);

			return $data;
	}

	throw new Rest_Api_Error(404, 'UNKNOWN_PATH', 'Unknown path');
}

/**
 * The stored answer to a change, as it may be replayed to the caller now.
 * The change is not made again, but the object it answered with is read
 * again: one the caller can no longer read is refused as a Get would be,
 * and only the members the caller may still read are replayed. A Create
 * whose object the caller cannot read now is replayed with only its id
 * and name: the answer stored for it cannot tell an object hidden from
 * the start from one the caller has since lost, and those two members
 * reveal nothing the caller did not make.
 * Operations are replayed whole once their target is readable; their
 * response is filtered whenever they are read.
 *
 * @param RestApiRoute $route   Route.
 * @param RestApiWrite $write   Write definition.
 * @param int          $user_id Caller.
 * @param string       $body    Stored response body.
 *
 * @return string
 *
 * @throws Rest_Api_Error
 */
function rest_api_write_replay_body(array $route, array $write, int $user_id, string $body) : string {
	$res = $route['res'];
	$def = $route['type'] === 'write-method' ? (($write['methods'] ?? [])[$route['method'] ?? ''] ?? []) : [];

	if ($res === null || !empty($def['empty'])) {
		return $body;
	}

	$id = $route['type'] === 'create' ? rest_api_request_replay_id($body) : $route['id'];

	try {
		$fresh = rest_api_run_query($res, $user_id, [], [['id', 'eq', [$id]]], true)['data'];
	} catch (Rest_Api_Error $e) {
		if ($route['type'] !== 'create' || $e->status !== 404) {
			throw $e;
		}

		return rest_api_request_replay_filter($body, ['id'], false);
	}

	if (isset($def['operation'])) {
		return $body;
	}

	return rest_api_request_replay_filter($body, array_keys(is_array($fresh) ? $fresh : []));
}

/**
 * Record a change in the Cacti log.
 *
 * @param array<string,mixed> $ctx    Caller.
 * @param string              $action create, update, delete or a method.
 * @param string              $name   Resource name.
 * @param array<string>       $detail Changed fields or the operation.
 *
 * @return void
 */
function rest_api_write_log(array $ctx, string $action, string $name, array $detail = []) : void {
	cacti_log('RESTAPI event=write action=' . $action . ' name=' . $name . ' user=' . rest_api_str($ctx['username'] ?? '') . ' key=' . rest_api_int($ctx['key_id'] ?? 0) . (cacti_sizeof($detail) ? ' detail=' . implode(',', $detail) : ''), false, 'RESTAPI');
}
