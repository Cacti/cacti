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
 * JSON schema for a field type.
 *
 * @param RestApiField $field Field definition.
 *
 * @return array<string,mixed>
 */
function rest_api_openapi_field_schema(array $field) : array {
	$schema = match ($field['type']) {
		'int'      => ['type' => ['integer', 'null']],
		'float'    => ['type' => ['number', 'null']],
		'bool'     => ['type' => ['boolean', 'null']],
		'datetime' => ['type' => ['string', 'null'], 'format' => 'date-time'],
		default    => ['type' => ['string', 'null']],
	};

	if ($field['description'] !== '') {
		$schema['description'] = $field['description'];
	}

	if (!empty($field['enum'])) {
		$schema['enum'] = array_merge($field['enum'], [null]);
	}

	return $schema;
}

/**
 * Plain schema type used for query parameters.
 *
 * @param string $type Field type.
 *
 * @return array<string,mixed>
 */
function rest_api_openapi_param_schema(string $type) : array {
	return match ($type) {
		'int'      => ['type' => 'integer'],
		'float'    => ['type' => 'number'],
		'bool'     => ['type' => 'boolean'],
		'datetime' => ['type' => 'string', 'format' => 'date-time'],
		default    => ['type' => 'string'],
	};
}

/**
 * Description of the AIP-160 comparators a field accepts.
 *
 * @param string       $name  Field name.
 * @param RestApiField $field Field definition.
 *
 * @return string
 */
function rest_api_openapi_ops_text(string $name, array $field) : string {
	return '`' . rest_api_json_name($name) . '` (' . $field['type'] . '): ' . implode(' ', rest_api_filter_symbols($field['ops'], $field['type']));
}

/**
 * Query parameters for a List method (AIP-132).
 *
 * @param RestApiResource            $res    Resource.
 * @param array<string,RestApiField> $fields Visible fields.
 *
 * @return array<int,array<string,mixed>>
 */
function rest_api_openapi_list_params(array $res, array $fields) : array {
	$sortable   = [];
	$filterable = [];
	$searchable = [];

	foreach ($fields as $name => $field) {
		if (!empty($field['sort'])) {
			$sortable[] = rest_api_json_name($name);
		}

		if (cacti_sizeof($field['ops'])) {
			$filterable[] = rest_api_openapi_ops_text($name, $field);
		}

		if (!empty($field['search'])) {
			$searchable[] = rest_api_json_name($name);
		}
	}

	$sizes  = rest_api_page_size_limits();
	$params = [rest_api_openapi_read_mask_param($res, $fields)];

	if (cacti_sizeof($filterable)) {
		$example = rest_api_json_name((string) array_key_first(array_filter($fields, function (array $field): bool {
			return cacti_sizeof($field['ops']) > 0;
		})));

		$params[] = [
			'name'        => 'filter',
			'in'          => 'query',
			'description' => 'AIP-160 filter. Combine restrictions with AND, OR (binds tighter than AND), NOT or a leading -, and parentheses. ' .
				'Comparators: = != < <= > >=, : for a case insensitive substring of a string field, field:* for a non-empty value, field = null and field != null for a missing value. ' .
				'String values may use * as a wildcard with =. Quote values with spaces or colons, such as dates: lastUpdated >= "2026-12-01T08:00:00Z". ' .
				'Fields may be written in camelCase or snake_case. ' .
				(cacti_sizeof($searchable) ? 'A bare word or quoted string without a field matches any of: ' . implode(', ', $searchable) . '. ' : '') .
				"Filterable fields:\n\n- " . implode("\n- ", $filterable),
			'schema'      => ['type' => 'string', 'maxLength' => REST_API_FILTER_MAX_LENGTH],
			'example'     => $example . ' = 1',
		];
	}

	$params[] = [
		'name'        => 'orderBy',
		'in'          => 'query',
		'description' => 'AIP-132 order: comma separated fields, each optionally followed by desc. Also accepted as order_by. Sortable: ' . implode(', ', $sortable) . '. Default: ' . rest_api_openapi_order_text($res['default_sort']),
		'schema'      => ['type' => 'string'],
		'example'     => ($sortable[0] ?? 'id') . ' desc',
	];

	$params[] = [
		'name'        => 'pageSize',
		'in'          => 'query',
		'description' => 'Rows per page. 0 or absent uses the default; larger values are reduced to the maximum. Also accepted as page_size.',
		'schema'      => ['type' => 'integer', 'minimum' => 0, 'maximum' => REST_API_OFFSET_CEILING, 'default' => $sizes['default'], 'x-maximum-effective' => $sizes['max']],
	];

	$params[] = [
		'name'        => 'pageToken',
		'in'          => 'query',
		'description' => 'nextPageToken from the previous response. Send the same filter, orderBy and readMask with it. Tokens are signed; an altered token is refused. Also accepted as page_token.',
		'schema'      => ['type' => 'string'],
	];

	$params[] = [
		'name'        => 'skip',
		'in'          => 'query',
		'description' => 'AIP-158: rows to skip, counted from the pageToken position (or the start). skip=200&pageSize=200 returns rows 201 to 400.',
		'schema'      => ['type' => 'integer', 'minimum' => 0, 'maximum' => REST_API_OFFSET_CEILING, 'default' => 0],
	];

	return $params;
}

/**
 * An order_by value with JSON field names, for documentation.
 *
 * @param string $order_by Order, such as "status_text desc, description".
 *
 * @return string
 */
function rest_api_openapi_order_text(string $order_by) : string {
	return (string) preg_replace_callback('/[a-z][A-Za-z0-9_]*/', function (array $m): string {
		return in_array($m[0], ['asc', 'desc'], true) ? $m[0] : rest_api_json_name($m[0]);
	}, $order_by);
}

/**
 * The AIP-157 read_mask parameter.
 *
 * @param RestApiResource            $res    Resource.
 * @param array<string,RestApiField> $fields Visible fields.
 *
 * @return array<string,mixed>
 */
function rest_api_openapi_read_mask_param(array $res, array $fields) : array {
	$names = array_keys($fields);

	return [
		'name'        => 'readMask',
		'in'          => 'query',
		'description' => 'AIP-157 field mask: comma separated fields to return, or * for all. name and id are always returned. Also accepted as read_mask. List default: ' . implode(',', rest_api_json_names(array_intersect($res['default_fields'], $names))) . '; Get default: all.',
		'schema'      => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_merge(['*'], rest_api_json_names($names))]],
		'style'       => 'form',
		'explode'     => false,
	];
}

/** * Time window parameters shared by the graph :render and :export methods.
 *
 * @param array<string,mixed> $id_param The path id parameter.
 *
 * @return array<int,array<string,mixed>>
 */
function rest_api_openapi_time_params(array $id_param) : array {
	$spans = [];

	foreach (rest_api_timespans() as $span) {
		$spans[] = $span['slug'];
	}

	return [
		$id_param,
		['name' => 'timespan', 'in' => 'query', 'description' => 'A Cacti time span, as on the graph page time selector: name or id (see /timespans). Anchored at the last poller run like the graph pages unless anchor=now. Default: your Cacti default time span. Cannot be combined with start/end.', 'schema' => ['type' => 'string', 'enum' => $spans]],
		['name' => 'anchor', 'in' => 'query', 'description' => 'Reference time for timespan: poller (last poller run, like Cacti) or now.', 'schema' => ['type' => 'string', 'enum' => ['poller', 'now'], 'default' => 'poller']],
		['name' => 'start', 'in' => 'query', 'description' => 'Start: unix time, relative (-1d, -6h, -30m, -2w) or a date (2026-12-01, 2026-12-01T08:00:00Z).', 'schema' => ['type' => 'string']],
		['name' => 'end', 'in' => 'query', 'description' => 'End: unix time, now, relative or a date. Default now.', 'schema' => ['type' => 'string']],
		['name' => 'rraId', 'in' => 'query', 'description' => 'Optional RRA (consolidation) id. Also accepted as rra_id.', 'schema' => ['type' => 'integer']],
	];
}

/**
 * Build the OpenAPI 3.1 document for a user.
 *
 * @param int    $user_id User id.
 * @param string $scopes  Key scopes ('*' for the documentation page).
 *
 * @return array<string,mixed>
 */
function rest_api_openapi_spec(int $user_id, string $scopes = '*') : array {
	$spec = [
		'openapi' => '3.1.0',
		'info'    => [
			'title'       => 'Cacti REST API',
			'version'     => CACTI_VERSION,
			'description' => "Cacti API following Google's API Improvement Proposals (AIP) in the gRPC HTTP/JSON transcoding style. Reads are GET; changes are POST (Create and custom methods such as :reindex), PATCH (Update) and DELETE, for accounts holding REST API Edit and the Cacti permission for the object. Changes take a retry key (Idempotency-Key, AIP-155) and an etag guard (If-Match or the etag member, AIP-154); long-running ones return an Operation (AIP-151).\n\n" .
				"Authenticate with `Authorization: Bearer <key>`. Create keys under Profile > API Keys.\n\n" .
				'List methods accept `filter` (AIP-160), `orderBy`, `pageSize`, `pageToken`, `skip` and `readMask`, and return the rows with `nextPageToken` and `totalSize`. ' .
				'Get methods return the resource itself, with its resource name in `name` (for example `devices/12`). A child can also be read through its parent, such as `devices/12/graphs/40` or `devices/12/graphs/40:render`; its `name` stays the canonical `graphs/40`. ' .
				'Errors are `google.rpc.Status` objects under `error`, with an `ErrorInfo` detail whose `reason` is stable. ' .
				'JSON members use lowerCamelCase JSON names, as the proto3 JSON mapping does; query parameters and the fields in `filter`, `orderBy` and `readMask` may also be written in snake_case. ' .
				'A protobuf description of the same API is at `/restapi.proto`. ' .
				'Web pages on other sites may call the API when the administrator lists them under Allowed Web Origins (CORS). ' .
				'Only the endpoints and fields your account may see are listed here.',
			'license'     => ['name' => 'GPL-2.0-or-later', 'identifier' => 'GPL-2.0-or-later'],
		],
		'servers'    => [['url' => rest_api_base_url()]],
		'security'   => [['bearerAuth' => []]],
		'tags'       => [],
		'paths'      => [],
		'components' => [
			'securitySchemes' => [
				'bearerAuth' => [
					'type'         => 'http',
					'scheme'       => 'bearer',
					'bearerFormat' => 'cacti_<prefix>_<secret>',
					'description'  => 'A Cacti API key from Profile > API Keys.',
				],
			],
			'schemas' => [
				'Status' => [
					'type'        => 'object',
					'description' => 'google.rpc.Status (AIP-193).',
					'properties'  => [
						'error' => [
							'type'       => 'object',
							'required'   => ['code', 'message', 'status', 'details'],
							'properties' => [
								'code'    => ['type' => 'integer', 'description' => 'HTTP status code.'],
								'message' => ['type' => 'string', 'description' => 'Developer facing message in English.'],
								'status'  => ['type' => 'string', 'description' => 'Canonical google.rpc.Code name.', 'enum' => ['INVALID_ARGUMENT', 'UNAUTHENTICATED', 'PERMISSION_DENIED', 'NOT_FOUND', 'UNIMPLEMENTED', 'RESOURCE_EXHAUSTED', 'INTERNAL', 'UNAVAILABLE', 'ALREADY_EXISTS', 'ABORTED', 'FAILED_PRECONDITION', 'CANCELLED', 'DEADLINE_EXCEEDED', 'UNKNOWN']],
								'details' => [
									'type'        => 'array',
									'description' => 'Always starts with a google.rpc.ErrorInfo. google.rpc.BadRequest names the request field at fault, google.rpc.ResourceInfo names a resource that was not found, and google.rpc.RetryInfo says when to retry.',
									'items'       => [
										'type'       => 'object',
										'required'   => ['@type'],
										'properties' => [
											'@type'           => ['type' => 'string', 'enum' => ['type.googleapis.com/google.rpc.ErrorInfo', 'type.googleapis.com/google.rpc.BadRequest', 'type.googleapis.com/google.rpc.ResourceInfo', 'type.googleapis.com/google.rpc.RetryInfo']],
											'reason'          => ['type' => 'string', 'description' => 'ErrorInfo: stable UPPER_SNAKE_CASE reason, such as UNKNOWN_FIELD or RATE_LIMIT_EXCEEDED.'],
											'domain'          => ['type' => 'string', 'const' => REST_API_ERROR_DOMAIN],
											'metadata'        => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
											'fieldViolations' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['field' => ['type' => 'string'], 'description' => ['type' => 'string'], 'reason' => ['type' => 'string']]]],
											'resourceType'    => ['type' => 'string', 'description' => 'ResourceInfo: the google.api.resource type in restapi.proto, such as restapi.cacti.net/Device.'],
											'resourceName'    => ['type' => 'string', 'description' => 'ResourceInfo: the resource name, such as devices/12.'],
											'retryDelay'      => ['type' => 'string', 'description' => 'RetryInfo: a duration such as 30s.'],
										],
									],
								],
							],
						],
					],
				],
				'ExportColumn' => [
					'type'       => 'object',
					'properties' => [
						'name'                  => ['type' => 'string', 'description' => 'Column id used in columns= and in rows (col1, col2, ...).'],
						'legend'                => ['type' => 'string', 'description' => 'Legend text, the CSV column header.'],
						'itemType'              => ['type' => 'string', 'description' => 'Graph item type (AREA, AREA:STACK, LINE1, ...).'],
						'stacked'               => ['type' => 'boolean'],
						'dataSource'            => ['type' => 'string', 'description' => 'RRD data source name.'],
						'consolidationFunction' => ['type' => 'string'],
						'cdef'                  => ['type' => ['string', 'null']],
						'graphItemId'           => ['type' => 'integer'],
					],
				],
				'GraphExport' => [
					'type'       => 'object',
					'properties' => [
						'title'         => ['type' => 'string'],
						'verticalLabel' => ['type' => 'string'],
						'startDate'     => ['type' => 'string', 'description' => 'Y-m-d H:i:s in the server time zone, as in the CSV.'],
						'endDate'       => ['type' => 'string'],
						'start'         => ['type' => 'integer'],
						'end'           => ['type' => 'integer'],
						'step'          => ['type' => 'integer'],
						'totalRows'     => ['type' => 'integer'],
						'expectedRows'  => ['type' => 'integer'],
						'missingRows'   => ['type' => 'integer'],
						'graphId'       => ['type' => 'integer'],
						'hostId'        => ['type' => 'integer'],
						'timezone'      => ['type' => 'string'],
						'timespan'      => ['type' => ['object', 'null'], 'description' => 'The Cacti time span used, null for an explicit start/end.'],
						'nthPercentile' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['value' => ['type' => 'string'], 'format' => ['type' => 'string']]]],
						'summation'     => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['value' => ['type' => 'string'], 'format' => ['type' => 'string']]]],
						'columns'       => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/ExportColumn']],
						'rows'          => ['type' => 'array', 'items' => ['type' => 'object', 'description' => 'date, timestamp and one member per selected column (number or null).']],
					],
				],
			],
			'responses' => [
				'Error' => [
					'description' => 'Error',
					'content'     => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Status']]],
				],
				'TooManyRequests' => [
					'description' => 'Rate limit exceeded (RESOURCE_EXHAUSTED). See RetryInfo, Retry-After and the RateLimit-* headers.',
					'content'     => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Status']]],
				],
			],
		],
	];

	$errors = [
		'400' => ['$ref' => '#/components/responses/Error'],
		'401' => ['$ref' => '#/components/responses/Error'],
		'404' => ['$ref' => '#/components/responses/Error'],
		'429' => ['$ref' => '#/components/responses/TooManyRequests'],
	];

	$spec['tags'][] = ['name' => 'Meta', 'description' => 'API information about the caller and the API itself.'];

	$meta_paths = [
		'/me'            => 'The authenticated user, key and rate limits.',
		'/version'       => 'Cacti, plugin and API versions.',
		'/health'        => 'API and poller health.',
		'/resources'     => 'Every collection and its fields (types, comparators, order).',
		'/openapi.json'  => 'This document.',
		'/restapi.proto' => 'A protobuf (proto3) description of the collections you may see, with google.api.http bindings.',
		'/timespans'     => 'Cacti time spans usable as timespan= on graph :export and :render, with their current start and end.',
	];

	foreach ($meta_paths as $path => $summary) {
		$type = $path === '/restapi.proto' ? 'text/plain' : 'application/json';

		$spec['paths'][$path] = [
			'get' => [
				'tags'      => ['Meta'],
				'summary'   => $summary,
				'responses' => ['200' => ['description' => 'OK', 'content' => [$type => ['schema' => ['type' => $type === 'text/plain' ? 'string' : 'object']]]]] + $errors,
			],
		];
	}

	$resources = rest_api_user_resources($user_id, $scopes);
	$tags      = [];

	foreach ($resources as $res) {
		$fields = rest_api_resource_fields($res, $user_id);
		$schema = $res['schema'];
		$tag    = $res['plugin'] === '' ? $res['title'] : ($res['tag'] ?? '');

		if (!isset($tags[$tag])) {
			$tags[$tag] = ['name' => $tag];

			if ($res['plugin'] !== '') {
				$tags[$tag]['description']    = !empty($res['_builtin']) ? 'Data of the ' . $res['plugin'] . ' plugin (built-in support).' : 'Provided by the ' . $res['plugin'] . ' plugin.';
				$tags[$tag]['x-cacti-plugin'] = $res['plugin'];
			}
		}

		$props = [];

		if ($res['item']) {
			$props['name'] = ['type' => 'string', 'readOnly' => true, 'description' => 'Resource name (AIP-122), such as ' . $res['path'] . '/12.'];
		}

		foreach ($fields as $name => $field) {
			$props[rest_api_json_name($name)] = rest_api_openapi_field_schema($field);
		}

		$write = rest_api_write_definition($res);

		if ($write !== null && empty($res['row_format'])) {
			$props['etag'] = ['type' => 'string', 'readOnly' => true, 'description' => 'AIP-154 etag of a Get or a change. Send it back in the body (409 when stale) or as If-Match (412 when stale) to make sure nothing changed in between.'];
		}

		$spec['components']['schemas'][$schema] = empty($res['row_format']) ? [
			'type'                 => 'object',
			'description'          => $res['description'],
			'properties'           => $props,
			'additionalProperties' => false,
		] : rest_api_openapi_operation_schema();

		// members only a Create answers with, such as a new key's secret, get a closed schema of their own
		if ($write !== null && cacti_sizeof($write['create_extra'] ?? [])) {
			foreach ($write['create_extra'] ?? [] as $extra_name => $extra) {
				$props[rest_api_json_name($extra_name)] = ['type' => $extra['type'], 'readOnly' => true, 'description' => $extra['description']];
			}

			$spec['components']['schemas'][$schema . 'Created'] = [
				'type'                 => 'object',
				'description'          => $res['description'] . ' As answered to a Create.',
				'properties'           => $props,
				'additionalProperties' => false,
			];
		}

		$spec['components']['schemas'][$schema . 'List'] = [
			'type'       => 'object',
			'properties' => [
				rest_api_json_name(rest_api_collection_key($res)) => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/' . $schema]],
				'nextPageToken'                                   => ['type' => 'string', 'description' => 'Token for the next page; empty on the last page.'],
				'totalSize'                                       => ['type' => 'integer', 'description' => 'Rows matching the filter across all pages.'],
			],
		];

		$list = [
			'get' => [
				'tags'        => [$tag],
				'summary'     => 'List ' . $res['title'],
				'description' => $res['description'],
				'operationId' => 'list' . str_replace('.', '', $schema),
				'parameters'  => rest_api_openapi_list_params($res, $fields),
				'responses'   => ['200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $schema . 'List']]]]] + $errors,
			],
		];

		if ($res['plugin'] !== '') {
			$list['get']['x-cacti-plugin'] = $res['plugin'];
		}

		$spec['paths']['/' . $res['path']] = $list;

		if (!$res['item']) {
			continue;
		}

		$id_param = ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => empty($res['id_pattern']) ? ['type' => 'integer'] : ['type' => 'string', 'pattern' => trim((string) $res['id_pattern'], '/')]];

		$spec['paths']['/' . $res['path'] . '/{id}'] = [
			'get' => [
				'tags'        => [$tag],
				'summary'     => 'Get one ' . $res['title'],
				'operationId' => 'get' . str_replace('.', '', $schema),
				'parameters'  => [$id_param, rest_api_openapi_read_mask_param($res, $fields)],
				'responses'   => ['200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $schema]]]]] + $errors,
			],
		];

		if ($write !== null && rest_api_can_describe_writes($write, $user_id)) {
			rest_api_openapi_add_writes($spec['paths'], $res, $write, $tag, $id_param, $errors);
		}

		rest_api_openapi_add_batches($spec['paths'], $res, $write !== null && rest_api_can_describe_writes($write, $user_id) ? $write : null, $tag, $fields, $errors);

		foreach ($res['children'] as $child => $rel) {
			$child_res = rest_api_resource($rel['resource'], $res['plugin']);

			if ($child_res === null || !isset($resources[$child_res['path']])) {
				continue;
			}

			$child_fields = rest_api_resource_fields($child_res, $user_id);

			$spec['paths']['/' . $res['path'] . '/{id}/' . $child] = [
				'get' => [
					'tags'        => [$tag],
					'summary'     => $child_res['title'] . ' of one ' . $res['title'],
					'operationId' => 'list' . str_replace('.', '', $schema) . ucfirst($child),
					'parameters'  => array_merge([$id_param], rest_api_openapi_list_params($child_res, $child_fields)),
					'responses'   => ['200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $child_res['schema'] . 'List']]]]] + $errors,
				],
			];

			$child_write = rest_api_write_definition($child_res);

			if (isset($child_write['create']) && rest_api_can_describe_writes($child_write, $user_id)) {
				$spec['paths']['/' . $res['path'] . '/{id}/' . $child]['post'] = rest_api_openapi_create_operation($child_res, $child_write, $tag, 'create' . str_replace('.', '', $child_res['schema']) . 'In' . str_replace('.', '', $schema), [$id_param], $errors, $rel['field']);
			}

			if ($child_res['item']) {
				$spec['paths']['/' . $res['path'] . '/{id}/' . $child . '/{childId}'] = [
					'get' => [
						'tags'        => [$tag],
						'summary'     => 'Get one of the ' . $child_res['title'] . ' of one ' . $res['title'],
						'description' => 'The same resource as /' . $child_res['path'] . '/{id}, found only when it belongs to this ' . $res['title'] . '. Custom methods work the same way, such as /devices/{id}/graphs/{childId}:render.',
						'operationId' => 'get' . str_replace('.', '', $schema) . ucfirst($child),
						'parameters'  => [$id_param, ['name' => 'childId', 'in' => 'path', 'required' => true, 'schema' => empty($child_res['id_pattern']) ? ['type' => 'integer'] : ['type' => 'string']], rest_api_openapi_read_mask_param($child_res, $child_fields)],
						'responses'   => ['200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $child_res['schema']]]]]] + $errors,
					],
				];
			}
		}

		if ($res['path'] === 'graphs') {
			$time_params = rest_api_openapi_time_params($id_param);

			$spec['paths']['/graphs/{id}:render'] = [
				'get' => [
					'tags'        => [$tag],
					'summary'     => 'Rendered graph image (custom method)',
					'operationId' => 'renderGraph',
					'parameters'  => array_merge($time_params, [
						['name' => 'format', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['png', 'svg'], 'default' => 'png']],
						['name' => 'width', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 50, 'maximum' => 3000]],
						['name' => 'height', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 30, 'maximum' => 3000]],
						['name' => 'legend', 'in' => 'query', 'schema' => ['type' => 'boolean', 'default' => true]],
					]),
					'responses'   => [
						'200' => ['description' => 'Image', 'content' => ['image/png' => ['schema' => ['type' => 'string', 'format' => 'binary']], 'image/svg+xml' => ['schema' => ['type' => 'string']]]],
					] + $errors,
				],
			];

			$spec['paths']['/graphs/{id}:export'] = [
				'get' => [
					'tags'        => [$tag],
					'summary'     => 'Graph data export, the same content as Cacti\'s graph export (custom method)',
					'description' => "Exports the data behind the graph for a time range or a Cacti time span. The summary members match the CSV from Cacti's graph export (Title, Vertical Label, Start/End Date, Step, Total/Expected/Missing Rows, Graph ID, Host ID, Nth Percentile, Summation). Columns are named col1, col2, ... in graph item order; list them with /graphs/{id}:listColumns or, for every graph of a template, /graphTemplates/{id}:listColumns. Unknown values (NaN) are null.",
					'operationId' => 'exportGraph',
					'parameters'  => array_merge($time_params, [
						['name' => 'columns', 'in' => 'query', 'description' => 'Comma separated export columns to return, for example col1,col3. Default: all.', 'schema' => ['type' => 'string'], 'example' => 'col1,col2'],
						['name' => 'format', 'in' => 'query', 'description' => 'json, or csv for the same layout as Cacti\'s graph export.', 'schema' => ['type' => 'string', 'enum' => ['json', 'csv'], 'default' => 'json']],
					]),
					'responses'   => [
						'200' => ['description' => 'Export', 'content' => [
							'application/json' => ['schema' => ['$ref' => '#/components/schemas/GraphExport']],
							'text/csv'         => ['schema' => ['type' => 'string']],
						]],
					] + $errors,
				],
			];

			$spec['paths']['/graphs/{id}:listColumns'] = [
				'get' => [
					'tags'        => [$tag],
					'summary'     => 'Export columns of one graph (custom method)',
					'operationId' => 'listGraphColumns',
					'parameters'  => [$id_param],
					'responses'   => ['200' => ['description' => 'Columns', 'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => [
						'graph'   => ['type' => 'string', 'description' => 'Resource name of the graph, such as graphs/12.'],
						'columns' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/ExportColumn']],
					]]]]]] + $errors,
				],
			];
		}

		if ($res['path'] === 'graphTemplates') {
			$spec['paths']['/graphTemplates/{id}:listColumns'] = [
				'get' => [
					'tags'        => [$tag],
					'summary'     => 'Export columns every graph of this template returns from /graphs/{id}:export (custom method)',
					'operationId' => 'listGraphTemplateColumns',
					'parameters'  => [$id_param],
					'responses'   => ['200' => ['description' => 'Columns', 'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => [
						'graphTemplate' => ['type' => 'string', 'description' => 'Resource name of the template, such as graphTemplates/7.'],
						'note'          => ['type' => 'string'],
						'columns'       => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/ExportColumn']],
					]]]]]] + $errors,
				],
			];
		}
	}

	$spec['components']['schemas']['OperationMetadata'] = [
		'type'       => 'object',
		'properties' => [
			'@type'           => ['type' => 'string', 'const' => 'type.googleapis.com/cacti.restapi.v1.OperationMetadata'],
			'verb'            => ['type' => 'string', 'description' => 'What is done, such as device.reindex.'],
			'target'          => ['type' => 'string', 'description' => 'Resource name acted on.'],
			'state'           => ['type' => 'string', 'enum' => ['queued', 'running', 'succeeded', 'failed', 'cancelled']],
			'progressPercent' => ['type' => 'integer'],
			'cancelRequested' => ['type' => 'boolean'],
			'createTime'      => ['type' => ['string', 'null'], 'format' => 'date-time'],
			'startTime'       => ['type' => ['string', 'null'], 'format' => 'date-time'],
			'endTime'         => ['type' => ['string', 'null'], 'format' => 'date-time'],
		],
	];

	$spec['components']['schemas']['Operation'] = rest_api_openapi_operation_schema();
	$spec['components']['schemas']['Empty']     = ['type' => 'object', 'description' => 'google.protobuf.Empty', 'additionalProperties' => false];

	$spec['tags'] = array_merge($spec['tags'], array_values($tags));

	foreach (['devices', 'sites'] as $collection) {
		$path = '/' . $collection;

		if (!isset($spec['paths'][$path]['get'])) {
			continue;
		}

		$spec['paths'][$path . ':sync']['post'] = [
			'summary'     => 'Compare up to 100 known configuration fingerprints in ascending id order',
			'operationId' => 'sync' . ucfirst($collection),
			'requestBody' => ['content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => [
				'afterId' => ['type' => 'integer', 'minimum' => 0],
				'known'   => ['type' => 'object', 'maxProperties' => 100, 'additionalProperties' => ['type' => 'string', 'pattern' => '^[a-f0-9]{32}$']],
			]]]]],
			'responses' => ['200' => ['description' => 'Changed resources and fingerprints, removed names and nextId. Resume until nextId is null.']] + $errors,
		];

		foreach ([$path => 'post', $path . '/{id}' => 'patch'] as $target => $method) {
			if (isset($spec['paths'][$target][$method])) {
				/** @var array{parameters:array<int,mixed>,responses:array<int,array{content:array<string,array{schema:mixed}>}>} $operation */
				$operation                 = $spec['paths'][$target][$method];
				$operation['parameters'][] = [
					'name'        => 'validateOnly', 'in' => 'query', 'schema' => ['type' => 'boolean'],
					'description' => 'Validate input and return field changes without saving. Write-only fields are redacted.',
				];
				$original                                                               = $operation['responses']['200']['content']['application/json']['schema'];
				$operation['responses']['200']['content']['application/json']['schema'] = ['anyOf' => [$original, [
					'type' => 'object', 'required' => ['validateOnly', 'changes'], 'properties' => [
						'validateOnly' => ['const' => true], 'changes' => ['type' => 'array', 'items' => ['type' => 'object']],
					],
				]]];
				$spec['paths'][$target][$method] = $operation;
			}
		}
	}

	if ($scopes === '*' && rest_api_user_is_admin($user_id) && rest_api_user_has_realm($user_id, 'host.php')) {
		$spec['paths']['/metrics']['get'] = [
			'summary'   => 'Prometheus device and polling gauges', 'operationId' => 'getMetrics',
			'responses' => ['200' => ['description' => 'Metrics', 'content' => ['text/plain' => ['schema' => ['type' => 'string']]]]] + $errors,
		];
	}

	$tools = rest_api_insights($user_id, $scopes);

	foreach (REST_API_INSIGHTS as $path => $id) {
		if (!isset($tools[$id])) {
			continue;
		}

		$tool   = $tools[$id];
		$input  = (array) $tool['inputSchema'];
		$params = [];

		foreach ((array) $input['properties'] as $name => $schema) {
			$params[] = $name === 'name'
				? ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer', 'minimum' => 1]]
				: ['name' => $name, 'in' => 'query', 'required' => in_array($name, (array) $input['required'], true), 'schema' => $schema];
		}

		$spec['paths']['/' . $path]['get'] = [
			'summary'    => $tool['label'], 'description' => $tool['description'], 'operationId' => rest_api_json_name($id),
			'parameters' => $params,
			'responses'  => ['200' => ['description' => 'Monitoring result', 'content' => ['application/json' => ['schema' => $tool['outputSchema']]]]] + $errors,
		];
	}

	return $spec;
}

/**
 * Column reference for every resource the user can see, used by
 * /v1/resources and the Column Reference help page.
 *
 * @param int    $user_id User id.
 * @param string $scopes  Key scopes.
 *
 * @return array<int,RestApiColumnRef>
 */
function rest_api_column_reference(int $user_id, string $scopes = '*') : array {
	$out = [];

	foreach (rest_api_user_resources($user_id, $scopes) as $res) {
		$fields = [];

		foreach (rest_api_resource_fields($res, $user_id) as $name => $field) {
			$fields[] = [
				'name'        => rest_api_json_name($name),
				'type'        => $field['type'],
				'description' => $field['description'],
				'default'     => in_array($name, $res['default_fields'], true),
				'filters'     => rest_api_filter_symbols($field['ops'], $field['type']),
				'sortable'    => (bool) $field['sort'],
				'searchable'  => (bool) $field['search'],
				'enum'        => $field['enum'] ?? null,
				'link'        => $field['link'] ?? null,
			];
		}

		$out[] = [
			'name'         => $res['name'],
			'path'         => '/' . $res['path'],
			'title'        => $res['title'],
			'plugin'       => $res['plugin'] === '' ? null : $res['plugin'],
			'builtin'      => !empty($res['_builtin']),
			'item'         => (bool) $res['item'],
			'description'  => $res['description'],
			'scope'        => $res['scope'],
			'cost'         => $res['cost'],
			'default_sort' => rest_api_openapi_order_text($res['default_sort']),
			'children'     => array_keys($res['children']),
			'fields'       => $fields,
		];
	}

	return $out;
}

/**
 * The google.longrunning.Operation schema.
 *
 * @return array<string,mixed>
 */
function rest_api_openapi_operation_schema() : array {
	return [
		'type'        => 'object',
		'description' => 'google.longrunning.Operation (AIP-151). Poll GET /operations/{id} until done is true; then either error (google.rpc.Status, numeric code) or response (the resource, with @type) is set.',
		'required'    => ['name', 'metadata', 'done'],
		'properties'  => [
			'name'     => ['type' => 'string', 'description' => 'Operation name, such as operations/7.'],
			'metadata' => ['$ref' => '#/components/schemas/OperationMetadata'],
			'done'     => ['type' => 'boolean'],
			'error'    => ['type' => 'object', 'properties' => ['code' => ['type' => 'integer'], 'message' => ['type' => 'string'], 'details' => ['type' => 'array', 'items' => ['type' => 'object']]]],
			'response' => ['type' => 'object', 'description' => 'The resource the operation produced, with an @type member.'],
		],
	];
}

/**
 * Request body schema of a Create or an Update, from the write definition.
 *
 * @param RestApiWrite $write  Write definition.
 * @param bool         $create Create.
 * @param string       $parent Field set by the path, left out of the body.
 *
 * @return array<string,mixed>
 */
function rest_api_openapi_write_schema(array $write, bool $create, string $parent = '') : array {
	$props    = [];
	$required = [];

	foreach (rest_api_write_fields($write, $create) as $name => $field) {
		if ($name === $parent) {
			continue;
		}

		$schema = rest_api_openapi_param_schema($field['type']);

		foreach (['description' => 'description', 'enum' => 'enum', 'max' => 'maxLength', 'min' => 'minimum', 'max_value' => 'maximum', 'default' => 'default'] as $from => $to) {
			if (isset($field[$from]) && !($from === 'max' && $field['type'] !== 'string')) {
				$schema[$to] = $field[$from];
			}
		}

		if (!empty($field['input_only'])) {
			$schema['writeOnly'] = true;
		}

		$props[rest_api_json_name($name)] = $schema;

		if ($create && !empty($field['required'])) {
			$required[] = rest_api_json_name($name);
		}
	}

	if (!$create) {
		$props['etag'] = ['type' => 'string', 'description' => 'The etag read with the object; the change is refused with 409 ABORTED if the object changed since.'];
	}

	$out = ['type' => 'object', 'properties' => $props];

	if (cacti_sizeof($required)) {
		$out['required'] = $required;
	}

	return $out;
}

/**
 * The retry key parameters (AIP-155), header and query forms.
 *
 * @return array<int,array<string,mixed>>
 */
function rest_api_openapi_retry_params() : array {
	return [
		['name' => 'Idempotency-Key', 'in' => 'header', 'description' => 'Retry key (AIP-155): repeating a request with the same key returns the first answer (header Idempotent-Replayed: true) instead of making the change again. 8 to 128 characters; a UUID is ideal. Kept for a day.', 'schema' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 128]],
		['name' => 'requestId', 'in' => 'query', 'description' => 'The retry key as a query parameter, when a header cannot be set.', 'schema' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 128]],
	];
}

/**
 * The POST operation that creates an object of a collection.
 *
 * @param RestApiResource                       $res         Resource.
 * @param RestApiWrite                          $write       Write definition.
 * @param string                                $tag         Tag.
 * @param string                                $operation   operationId.
 * @param array<int,array<string,mixed>>        $path_params Path parameters.
 * @param array<int|string,array<string,mixed>> $errors      Common error responses, by HTTP status.
 * @param string                                $parent      Field set by the path.
 *
 * @return array<string,mixed>
 */
function rest_api_openapi_create_operation(array $res, array $write, string $tag, string $operation, array $path_params, array $errors, string $parent = '') : array {
	$schema   = $res['schema'];
	$response = ['$ref' => '#/components/schemas/' . $schema . (cacti_sizeof($write['create_extra'] ?? []) ? 'Created' : '')];

	return [
		'tags'        => [$tag],
		'summary'     => 'Create ' . $res['title'] . ($parent !== '' ? ' under this parent' : ''),
		'description' => 'AIP-133 Create. Needs REST API Edit and the Cacti permission for ' . $res['title'] . '. Fields may be written in camelCase or snake_case.',
		'operationId' => $operation,
		'parameters'  => array_merge($path_params, rest_api_openapi_retry_params()),
		'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => rest_api_openapi_write_schema($write, true, $parent)]]],
		'responses'   => ['200' => ['description' => 'The new object', 'content' => ['application/json' => ['schema' => $response]]]] + rest_api_openapi_write_errors($errors),
	];
}

/**
 * Error responses of a change.
 *
 * @param array<int|string,array<string,mixed>> $errors Common error responses, by HTTP status.
 *
 * @return array<int|string,array<string,mixed>>
 */
function rest_api_openapi_write_errors(array $errors) : array {
	return $errors + [
		'403' => ['description' => 'PERMISSION_DENIED: writes disabled, or REST API Edit or the Cacti permission missing', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Status']]]],
		'409' => ['description' => 'ABORTED or ALREADY_EXISTS: stale etag, retry key reused or still running, or the object exists', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Status']]]],
	];
}

/**
 * Add Create, Update, Delete and the custom methods of a collection.
 *
 * @param array<string,array<string,mixed>>     $paths    Paths of the OpenAPI document.
 * @param RestApiResource                       $res      Resource.
 * @param RestApiWrite                          $write    Write definition.
 * @param string                                $tag      Tag.
 * @param array<string,mixed>                   $id_param Path id parameter.
 * @param array<int|string,array<string,mixed>> $errors   Common error responses, by HTTP status.
 *
 * @return void
 */
function rest_api_openapi_add_writes(array &$paths, array $res, array $write, string $tag, array $id_param, array $errors) : void {
	$schema = $res['schema'];
	$name   = str_replace('.', '', $schema);
	$path   = '/' . $res['path'];
	$ok     = ['200' => ['description' => 'The object after the change', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $schema]]]]];
	$guard  = ['name' => 'If-Match', 'in' => 'header', 'description' => 'The etag (or ETag header) read with the object; 412 FAILED_PRECONDITION if it changed since.', 'schema' => ['type' => 'string']];

	if (isset($write['create'])) {
		$paths[$path]['post'] = rest_api_openapi_create_operation($res, $write, $tag, 'create' . $name, [], $errors);
	}

	if (isset($write['update'])) {
		$fields = rest_api_write_fields($write, false);

		$paths[$path . '/{id}']['patch'] = [
			'tags'        => [$tag],
			'summary'     => 'Update one ' . $res['title'],
			'description' => 'AIP-134 Update. Without updateMask, the fields in the body change; with it, exactly the masked fields change (a masked field missing from the body is reset). Output only members, such as name and id, are ignored.',
			'operationId' => 'update' . $name,
			'parameters'  => array_merge([$id_param, ['name' => 'updateMask', 'in' => 'query', 'description' => 'AIP-134 field mask: comma separated fields to change, or *. Also accepted as update_mask.', 'schema' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_merge(['*'], rest_api_json_names(array_keys($fields)))]], 'style' => 'form', 'explode' => false], $guard], rest_api_openapi_retry_params()),
			'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => rest_api_openapi_write_schema($write, false)]]],
			'responses'   => $ok + rest_api_openapi_write_errors($errors) + ['412' => ['description' => 'FAILED_PRECONDITION: If-Match does not match', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Status']]]]],
		];
	}

	if (isset($write['delete'])) {
		$params = [$id_param, ['name' => 'etag', 'in' => 'query', 'description' => 'The etag read with the object (AIP-154).', 'schema' => ['type' => 'string']], $guard];

		foreach ($write['delete_params'] ?? [] as $param) {
			$params[] = ['name' => rest_api_json_name($param), 'in' => 'query', 'schema' => ['type' => 'boolean', 'default' => false], 'description' => $param === 'force' ? 'AIP-135: also delete the graphs and data sources of the device; without it a device that has graphs is refused (FAILED_PRECONDITION).' : 'Keep the data sources of the graph.'];
		}

		$paths[$path . '/{id}']['delete'] = [
			'tags'        => [$tag],
			'summary'     => 'Delete one ' . $res['title'],
			'description' => $res['path'] === 'keys' ? 'Revokes the key.' : 'AIP-135 Delete.',
			'operationId' => 'delete' . $name,
			'parameters'  => array_merge($params, rest_api_openapi_retry_params()),
			'responses'   => ['200' => ['description' => 'Deleted', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Empty']]]]] + rest_api_openapi_write_errors($errors),
		];
	}

	foreach ($write['methods'] ?? [] as $method => $def) {
		$response = isset($def['operation']) ? 'Operation' : (!empty($def['empty']) ? 'Empty' : $schema);

		$paths[$path . '/{id}:' . $method]['post'] = [
			'tags'        => [$tag],
			'summary'     => $def['description'] ?? $method,
			'operationId' => $method . $name,
			'parameters'  => array_merge([$id_param], rest_api_openapi_retry_params()),
			'responses'   => ['200' => ['description' => isset($def['operation']) ? 'The operation; poll it until done' : 'OK', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $response]]]]] + rest_api_openapi_write_errors($errors),
		];
	}
}
