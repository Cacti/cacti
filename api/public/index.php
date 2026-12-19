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
use Cacti\Http\Response;
use Cacti\Http\Router;

include __DIR__ . '/../include/db_functions.php';
include __DIR__ . '/../include/arrays.php';
include __DIR__ . '/../../include/global.php';

/* Nothing below authenticates or authorises anything: no route consults a
 * realm, a session or a token, so every endpoint answers whoever reaches it.
 * ADR 0001 describes what this needs and is not built yet. Until it is, refuse
 * to serve unless an operator has deliberately turned the scaffold on.
 *
 * 404 rather than 403: a refusal that confirms the endpoint exists is a worse
 * answer than one that does not. No body and no content type either, or the
 * refusal still says an API is here. */
if (read_config_option('api_enabled') !== 'on') {
	http_response_code(404);

	exit;
}

$client_ip          = get_client_addr();
$api_developer_mode = (read_config_option('api_developer_mode') === 'on');

$app = new Router();

$app->get('/', function (Request $request) : Response {
	return Response::text('Welcome to the Cacti API!');
});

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

// V1 API Routes Group
$app->group('/v1', function (Router $group) : void {
	// Info endpoints
	$group->group('/info', function (Router $infoGroup) : void {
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
	$group->group('/status', function (Router $statusGroup) : void {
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
	$group->group('/plugin', function (Router $pluginGroup) : void {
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
});

$app->run($api_developer_mode);
