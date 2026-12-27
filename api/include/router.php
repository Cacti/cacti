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

/*
 * The API routes, kept apart from the entry point so they can be exercised
 * without a web server.  Everything below /v1 goes through
 * rest_api_middleware(), which refuses a request without a valid API key.
 */

use Cacti\Http\Request;
use Cacti\Http\Response;
use Cacti\Http\Router;

require_once(__DIR__ . '/rest/loader.php');

/**
 * Validates that all provided parameters are within the allowed parameter list.
 *
 * @param array<string, mixed> $params         The parameters to validate (key-value pairs)
 * @param list<string>         $allowed_params Array of allowed parameter names
 */
function validate_parameters(array $params, array $allowed_params) : ?string {
	foreach ($params as $key => $value) {
		if (!in_array($key, $allowed_params, true)) {
			return 'ERROR: Invalid parameter passed: "' . htmlspecialchars((string) $key) . '"';
		}
	}

	return null;
}

/**
 * Whether the api_enabled setting turns the API on.  Only the exact value 'on' does.
 */
function api_enabled(mixed $setting) : bool {
	return $setting === 'on';
}

/**
 * The path of an API request below the entry point: /v1/devices for
 * /cacti/api/public/index.php/v1/devices.  Servers without PATH_INFO support
 * can send ?route=/v1/devices.
 *
 * @param array<string, mixed> $server $_SERVER
 * @param array<string, mixed> $query  $_GET
 */
function api_request_path(array $server, array $query) : string {
	$info = $server['PATH_INFO'] ?? '';

	if (!is_string($info) || $info === '') {
		$info = $query['route'] ?? '';
	}

	if (is_string($info) && $info !== '') {
		// PATH_INFO is decoded already and the router decodes the path once
		return implode('/', array_map('rawurlencode', explode('/', $info)));
	}

	$uri    = (string) (parse_url((string) ($server['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
	$script = (string) ($server['SCRIPT_NAME'] ?? '');

	foreach ([$script, rtrim(dirname($script), '/')] as $prefix) {
		if ($prefix !== '' && $prefix !== '.' && str_starts_with($uri, $prefix . '/')) {
			return substr($uri, strlen($prefix));
		}

		if ($prefix !== '' && $uri === $prefix) {
			return '/';
		}
	}

	return $uri;
}

/**
 * Build the router with every API route.
 *
 * @param ?Closure $authenticate Middleware for every versioned route; null for API key authentication.
 * @param ?Closure $administer   Middleware for the routes that return whole tables; null to require an API administrator.
 */
function api_router(?Closure $authenticate = null, ?Closure $administer = null) : Router {
	$authenticate ??= rest_api_middleware(...);
	$administer ??= rest_api_admin_middleware(...);

	$app = new Router();

	$app->get('/', function (Request $request) : Response {
		return Response::text('Welcome to the Cacti API!');
	});

	// V1 API Routes Group
	$app->group('/v1', function (Router $group) use ($authenticate, $administer) : void {
		$group->use($authenticate);

		// Info endpoints
		$group->group('/info', function (Router $infoGroup) use ($administer) : void {
			$infoGroup->use($administer);

			$infoGroup->get('/hosts', function (Request $request) : Response {
				global $allowed_hosts_filter, $client_ip;

				$params = $request->allQuery();
				$verror = validate_parameters($params, $allowed_hosts_filter);

				if ($verror !== null) {
					cacti_log($verror . ' By HOST: ' . $client_ip, false, 'API');

					return Response::json($verror, 400);
				}

				return Response::json(get_hosts($params));
			});

			$infoGroup->get('/host_templates', function (Request $request) : Response {
				global $allowed_host_templates_filter, $client_ip;

				$params = $request->allQuery();
				$verror = validate_parameters($params, $allowed_host_templates_filter);

				if ($verror !== null) {
					cacti_log($verror . ' By HOST: ' . $client_ip, false, 'API');

					return Response::json($verror, 400);
				}

				return Response::json(get_host_templates($params['template_id'] ?? 0));
			});

			$infoGroup->get('/graph_list', function (Request $request) : Response {
				$host_id = $request->query('host_id', 0);

				return Response::json(get_graph_list($host_id));
			});

			$infoGroup->get('/automation_networks', function (Request $request) : Response {
				global $allowed_automation_networks_filter, $client_ip;

				$params = $request->allQuery();
				$verror = validate_parameters($params, $allowed_automation_networks_filter);

				if ($verror !== null) {
					cacti_log($verror . ' By HOST: ' . $client_ip, false, 'API');

					return Response::json($verror, 400);
				}

				return Response::json(get_automation_networks($params));
			});
		});

		// Status endpoints
		$group->group('/status', function (Router $statusGroup) use ($administer) : void {
			$statusGroup->use($administer);

			$statusGroup->get('/poller_status', function (Request $request) : Response {
				$poller_id = $request->query('poller_id', 0);

				return Response::json(get_poller_status($poller_id));
			});

			$statusGroup->get('/cacti_status', fn () : Response => Response::json(get_cacti_status()));
			$statusGroup->get('/cacti_db_status', fn () : Response => Response::json(get_cacti_db_status()));
			$statusGroup->get('/boost_status', fn () : Response => Response::json(get_boost_status()));
			$statusGroup->get('/dsstats', fn () : Response => Response::json(get_dsstats_status()));

			$statusGroup->get('/api_db_ping', function () : Response {
				$ping_result = db_fetch_row('SELECT 1 from version');

				if (!$ping_result) {
					return Response::json(['error' => 'Database connection failed'], 500);
				}

				return Response::json(['status' => 'Database connection test successful']);
			});

			$statusGroup->get('/automation', fn () : Response => Response::json(get_automation_status()));
		});

		// Plugin endpoints
		$group->group('/plugin', function (Router $pluginGroup) use ($administer) : void {
			$pluginGroup->use($administer);

			$pluginGroup->group('/thold', function (Router $tholdGroup) : void {
				$tholdGroup->get('/thresholds', function (Request $request) : Response {
					global $allowed_thold_filter, $client_ip;

					$params = $request->allQuery();
					$verror = validate_parameters($params, $allowed_thold_filter);

					if ($verror !== null) {
						cacti_log($verror . ' By HOST: ' . $client_ip, false, 'API');

						return Response::json($verror, 400);
					}

					return Response::json(get_thresholds($params));
				});

				$tholdGroup->get('/status', fn () : Response => Response::json(get_threshold_status()));
			});
		});

		// Every resource: devices, graphs, trees and so on; the resource registry resolves the path
		$group->any('/', rest_api_handle(...));
		$group->any('/{path:.*}', rest_api_handle(...));
	});

	return $app;
}

/**
 * Answer $request, or refuse it when the API is not enabled.
 *
 * 404 rather than 403: a refusal that confirms the endpoint exists is a worse
 * answer than one that does not.  No body and no content type either, and the
 * router is not consulted, so a known route, an unknown one and a wrong method
 * all get the same answer.
 */
function api_respond(Router $router, Request $request, bool $enabled, bool $developerMode) : Response {
	if (!$enabled) {
		return Response::empty(404);
	}

	return $router->dispatch($request, $developerMode);
}
