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
 * Query parameters accepted on List requests (AIP-132, AIP-157, AIP-158,
 * AIP-160).
 *
 * @return array<string>
 */
function rest_api_list_params() : array {
	return ['filter', 'order_by', 'page_size', 'page_token', 'skip', 'read_mask', 'pretty'];
}

/**
 * Query parameters accepted on Get requests (AIP-131, AIP-157).
 *
 * @return array<string>
 */
function rest_api_get_params() : array {
	return ['read_mask', 'pretty'];
}

/**
 * Convert and validate one filter value for a field type.
 *
 * @param string $type  Field type.
 * @param string $op    Operator.
 * @param string $value Value text from the filter.
 * @param string $field Field name for error messages.
 *
 * @return int|float|string
 *
 * @throws Rest_Api_Error
 */
function rest_api_cast_filter_value(string $type, string $op, string $value, string $field) : mixed {
	$value = trim($value);

	if (strlen($value) > 255) {
		throw rest_api_filter_error('INVALID_VALUE', 'the value for ' . $field . ' is too long', ['field' => $field]);
	}

	if ($op === 'like') {
		return str_replace(['\\', '%', '_', '*'], ['\\\\', '\\%', '\\_', '%'], $value);
	}

	switch ($type) {
		case 'int':
			if (!preg_match('/^-?\d{1,18}$/', $value)) {
				throw rest_api_filter_error('INVALID_VALUE', $field . ' must be compared with an integer', ['field' => $field]);
			}

			return (int) $value;
		case 'float':
			if (!is_numeric($value)) {
				throw rest_api_filter_error('INVALID_VALUE', $field . ' must be compared with a number', ['field' => $field]);
			}

			return (float) $value;
		case 'bool':
			$bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

			if ($bool === null) {
				throw rest_api_filter_error('INVALID_VALUE', $field . ' must be compared with true or false', ['field' => $field]);
			}

			return $bool ? 1 : 0;
		case 'datetime':
			$ts = ctype_digit($value) ? (int) $value : strtotime($value);

			if ($ts === false) {
				throw rest_api_filter_error('INVALID_VALUE', $field . ' must be compared with a date/time (RFC 3339 in quotes, or unix time)', ['field' => $field]);
			}

			return date('Y-m-d H:i:s', $ts);
		default:
			return $value;
	}
}

/**
 * Parse an AIP-132 order_by value: "field [asc|desc], ...".
 *
 * @param string                     $order_by Raw value.
 * @param array<string,RestApiField> $fields   Visible fields.
 *
 * @return array<int,array{0:string,1:string}>
 *
 * @throws Rest_Api_Error
 */
function rest_api_parse_order_by(string $order_by, array $fields) : array {
	$out   = [];
	$items = array_filter(array_map('trim', explode(',', $order_by)), 'rest_api_is_nonempty_string');

	if (count($items) > 10) {
		throw new Rest_Api_Error(400, 'INVALID_ORDER_BY', 'orderBy accepts at most 10 fields', [], [], 'order_by');
	}

	foreach ($items as $item) {
		$parts = preg_split('/\s+/', $item) ?: [];
		$name  = rest_api_field_key($parts[0], $fields) ?? $parts[0];
		$dir   = strtolower($parts[1] ?? 'asc');

		if (count($parts) > 2 || !in_array($dir, ['asc', 'desc'], true)) {
			throw new Rest_Api_Error(400, 'INVALID_ORDER_BY', 'orderBy entries are "field" or "field desc", got "' . substr($item, 0, 64) . '"', [], [], 'order_by');
		}

		if (!isset($fields[$name]) || empty($fields[$name]['sort'])) {
			throw new Rest_Api_Error(400, 'INVALID_ORDER_BY', 'Cannot order by "' . substr($parts[0], 0, 64) . '"', ['field' => substr($parts[0], 0, 64)], [], 'order_by');
		}

		$out[] = [$name, strtoupper($dir)];
	}

	return $out;
}

/**
 * Key that signs page tokens.
 *
 * @return string Raw key bytes.
 */
function rest_api_page_token_key() : string {
	return rest_api_secret('page tokens');
}

/**
 * Base64url without padding.
 *
 * @param string $data Bytes.
 *
 * @return string
 */
function rest_api_base64url(string $data) : string {
	return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

/**
 * Encode an opaque page token (AIP-158): the row offset and a hash of the
 * request it belongs to, signed with HMAC-SHA256 so a client can neither
 * forge an offset nor replay the token against a different query.
 *
 * @param int    $offset  Row offset of the next page.
 * @param string $binding Collection, filter, order_by and read_mask of the request.
 *
 * @return string
 *
 * @throws Rest_Api_Error
 */
function rest_api_page_token_encode(int $offset, string $binding) : string {
	$payload = (string) json_encode(['o' => $offset, 'b' => substr(hash('sha256', $binding), 0, 16)]);

	return rest_api_base64url($payload) . '.' . rest_api_base64url(hash_hmac('sha256', $payload, rest_api_page_token_key(), true));
}

/**
 * Verify and decode a page token from rest_api_page_token_encode().
 *
 * @param mixed  $token   Raw token.
 * @param string $binding Collection, filter, order_by and read_mask of this request.
 *
 * @return int Row offset.
 *
 * @throws Rest_Api_Error
 */
function rest_api_page_token_decode(mixed $token, string $binding) : int {
	$invalid = new Rest_Api_Error(400, 'INVALID_PAGE_TOKEN', 'pageToken is not a token returned by this collection', [], [], 'page_token');

	if (!is_string($token) || strlen($token) > 256 || !preg_match('/^([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]{43})$/', $token, $parts)) {
		throw $invalid;
	}

	$payload = (string) base64_decode(strtr($parts[1], '-_', '+/'), true);

	if (!hash_equals(rest_api_base64url(hash_hmac('sha256', $payload, rest_api_page_token_key(), true)), $parts[2])) {
		throw $invalid;
	}

	$data = json_decode($payload, true);

	if (!is_array($data) || !is_int($data['o'] ?? null) || $data['o'] < 0 || $data['o'] > REST_API_OFFSET_CEILING) {
		throw $invalid;
	}

	if (($data['b'] ?? '') !== substr(hash('sha256', $binding), 0, 16)) {
		throw new Rest_Api_Error(400, 'PAGE_TOKEN_MISMATCH', 'pageToken was issued for a different filter, orderBy or readMask; repeat them unchanged when paging', [], [], 'page_token');
	}

	return $data['o'];
}

/**
 * Parse an AIP-157 read_mask.
 *
 * @param mixed                      $mask   Raw value.
 * @param array<string,RestApiField> $fields Visible fields.
 *
 * @return array<string>
 *
 * @throws Rest_Api_Error
 */
function rest_api_parse_read_mask(mixed $mask, array $fields) : array {
	if (!is_string($mask)) {
		throw new Rest_Api_Error(400, 'INVALID_READ_MASK', 'readMask must be a comma separated list of fields', [], [], 'read_mask');
	}

	$wanted = array_filter(array_map('trim', explode(',', $mask)), 'rest_api_is_nonempty_string');

	if (in_array('*', $wanted, true)) {
		return array_keys($fields);
	}

	$out = [];

	foreach ($wanted as $name) {
		if ($name === 'name') {
			continue;
		}

		$key = rest_api_field_key($name, $fields);

		if ($key === null) {
			$valid = rest_api_json_names(array_keys($fields));

			throw new Rest_Api_Error(400, 'UNKNOWN_FIELD', 'Unknown field "' . substr($name, 0, 64) . '" in readMask. Valid fields: ' . implode(', ', $valid), ['valid_fields' => $valid], [], 'read_mask');
		}

		$out[] = $key;
	}

	return array_values(array_unique($out));
}

/**
 * Parse and validate request parameters against a resource.
 *
 * @param array<string,RestApiField> $fields     Fields visible to the caller.
 * @param RestApiResource            $res        Resource.
 * @param array<string,mixed>        $params     Query parameters ($_GET).
 * @param bool                       $single     Get request.
 * @param string                     $collection Collection path the page token is bound to.
 *
 * @return RestApiQuery
 *
 * @throws Rest_Api_Error
 */
function rest_api_parse_query(array $fields, array $res, array $params, bool $single = false, string $collection = '') : array {
	$allowed = $single ? rest_api_get_params() : rest_api_list_params();

	foreach (array_keys($params) as $param) {
		if (!in_array($param, $allowed, true)) {
			$names = rest_api_json_names($allowed);

			throw new Rest_Api_Error(400, 'UNKNOWN_PARAMETER', 'Unknown query parameter "' . substr(rest_api_json_name((string) $param), 0, 64) . '". Allowed: ' . implode(', ', $names), ['allowed' => $names], [], (string) $param);
		}
	}

	$out = [
		'fields'    => [],
		'filter'    => null,
		'sort'      => [],
		'page_size' => 1,
		'offset'    => 0,
		'binding'   => '',
	];

	if (isset($params['read_mask']) && $params['read_mask'] !== '') {
		$out['fields'] = rest_api_parse_read_mask($params['read_mask'], $fields);
	} elseif ($single) {
		$out['fields'] = array_keys($fields);
	} else {
		$out['fields'] = array_values(array_filter($res['default_fields'], function (string $name) use ($fields): bool {
			return isset($fields[$name]);
		}));
	}

	if (!in_array('id', $out['fields'], true) && isset($fields['id'])) {
		array_unshift($out['fields'], 'id');
	}

	if ($single) {
		return $out;
	}

	$filter = $params['filter'] ?? '';

	if (!is_string($filter)) {
		throw rest_api_filter_error('INVALID_FILTER', 'use a single filter string, as in filter=status = 3 AND description:core');
	}

	$out['filter'] = rest_api_filter_parse($filter, $fields);

	$order_by = $params['order_by'] ?? '';

	if (!is_string($order_by)) {
		throw new Rest_Api_Error(400, 'INVALID_ORDER_BY', 'orderBy must be a string such as "availability desc, description"', [], [], 'order_by');
	}

	$out['sort'] = rest_api_parse_order_by(trim($order_by) !== '' ? $order_by : $res['default_sort'], $fields);

	// AIP-158: a missing or zero page_size uses the default and a larger one is coerced to the maximum
	$limits = rest_api_page_size_limits();
	$size   = rest_api_bounded_int(($params['page_size'] ?? '') === '' ? '0' : $params['page_size'], 0, REST_API_OFFSET_CEILING);

	if ($size === null) {
		throw new Rest_Api_Error(400, 'INVALID_PAGE_SIZE', 'pageSize must be a whole number of 0 or more', [], [], 'page_size');
	}

	$out['page_size'] = $size === 0 ? $limits['default'] : min($size, $limits['max']);

	$skip = rest_api_bounded_int(($params['skip'] ?? '') === '' ? '0' : $params['skip'], 0, REST_API_OFFSET_CEILING);

	if ($skip === null) {
		throw new Rest_Api_Error(400, 'INVALID_SKIP', 'skip must be a whole number between 0 and ' . REST_API_OFFSET_CEILING, [], [], 'skip');
	}

	$out['binding'] = $collection . "\n" . trim($filter) . "\n" . trim($order_by) . "\n" . implode(',', $out['fields']);
	$token          = $params['page_token'] ?? '';
	$offset         = ($token === '' ? 0 : rest_api_page_token_decode($token, $out['binding'])) + $skip;

	if ($offset > REST_API_OFFSET_CEILING) {
		throw new Rest_Api_Error(400, 'INVALID_SKIP', 'skip goes past row ' . REST_API_OFFSET_CEILING, [], [], 'skip');
	}

	$out['offset'] = $offset;

	return $out;
}

/**
 * Build the WHERE clause and parameters for a SQL backed resource.
 *
 * @param RestApiResource            $res     Resource.
 * @param array<string,RestApiField> $fields  Visible fields.
 * @param RestApiQuery               $query   Parsed query.
 * @param int                        $user_id Caller.
 *
 * @return array{0:string,1:array<int,mixed>}
 */
function rest_api_build_where(array $res, array $fields, array $query, int $user_id) : array {
	$clauses = [];
	$params  = [];

	if ($res['where'] !== '') {
		$clauses[] = '(' . $res['where'] . ')';
	}

	foreach (rest_api_acl_where($res['acl'], $user_id) as $clause) {
		$clauses[] = $clause;
	}

	if (!empty($res['acl_callback'])) {
		$extra = call_user_func($res['acl_callback'], $user_id);

		$clauses[] = (is_string($extra) && $extra !== '') ? '(' . $extra . ')' : '1 = 0';
	}

	if ($query['filter'] !== null) {
		$clauses[] = rest_api_filter_sql($query['filter'], $fields, $params);
	}

	return [cacti_sizeof($clauses) ? 'WHERE ' . implode("\n\t\tAND ", $clauses) : '', $params];
}
/**
 * Cast a database row to the declared field types.
 *
 * @param array<mixed>               $row    Row.
 * @param array<string,RestApiField> $fields Field definitions.
 * @param array<string>              $want   Fields to keep.
 *
 * @return array<string,mixed>
 */
function rest_api_format_row(array $row, array $fields, array $want) : array {
	$out = [];

	foreach ($want as $name) {
		$value = $row[$name] ?? (isset($fields[$name]['source']) ? ($row[$fields[$name]['source']] ?? null) : null);

		if ($value === null) {
			$out[$name] = null;

			continue;
		}

		switch ($fields[$name]['type']) {
			case 'int':
				$out[$name] = is_numeric($value) ? (int) $value : null;

				break;
			case 'float':
				$out[$name] = is_numeric($value) ? (float) $value : null;

				break;
			case 'bool':
				$out[$name] = is_bool($value) ? $value : (rest_api_str($value) === '1' || $value === 'on' || $value === 1);

				break;
			case 'datetime':
				if ($value === '' || strpos(rest_api_str($value), '0000-00-00') === 0) {
					$out[$name] = null;
				} else {
					$ts         = is_numeric($value) ? (int) $value : strtotime(rest_api_str($value));
					$out[$name] = $ts === false ? null : date('c', $ts);
				}

				break;
			default:
				$out[$name] = rest_api_str($value);
		}
	}

	return $out;
}

/**
 * Add the AIP-122 resource name, such as devices/12, to a formatted row.
 *
 * @param array<string,mixed> $row Formatted row (must include id).
 * @param RestApiResource     $res Resource.
 *
 * @return array<string,mixed>
 */
function rest_api_add_name(array $row, array $res) : array {
	if (!isset($row['id']) || $res['item'] === false) {
		return $row;
	}

	return ['name' => $res['path'] . '/' . rest_api_str($row['id'])] + $row;
}

/**
 * Apply the filter, order and page in PHP. Used for plugin handler
 * resources whose rows do not come from a single SQL query.
 *
 * @param array<int,array<string,mixed>> $rows   Formatted rows.
 * @param array<string,RestApiField>     $fields Visible fields.
 * @param RestApiQuery                   $query  Parsed query.
 *
 * @return array{0:array<int,array<string,mixed>>,1:int}
 */
function rest_api_filter_rows(array $rows, array $fields, array $query) : array {
	if ($query['filter'] !== null) {
		$rows = array_values(array_filter($rows, function (array $row) use ($fields, $query): bool {
			return rest_api_filter_match($query['filter'], $row, $fields);
		}));
	}

	if (cacti_sizeof($query['sort'])) {
		usort($rows, function (array $a, array $b) use ($query): int {
			foreach ($query['sort'] as [$name, $dir]) {
				$cmp = ($a[$name] ?? null) <=> ($b[$name] ?? null);

				if ($cmp !== 0) {
					return $dir === 'DESC' ? -$cmp : $cmp;
				}
			}

			return 0;
		});
	}

	return [array_slice($rows, $query['offset'], $query['page_size']), count($rows)];
}

/**
 * Add conditions every row must meet, such as the parent id of a nested
 * collection or the id of a Get, to a parsed query.
 *
 * @param RestApiFilterNode|null                                 $filter Parsed filter.
 * @param array<int,array{0:string,1:string,2:array<int,mixed>}> $forced Conditions [field, 'eq', [value]].
 *
 * @return RestApiFilterNode|null
 */
function rest_api_filter_with(?array $filter, array $forced) : ?array {
	$nodes = [];

	foreach ($forced as [$field, $op, $values]) {
		$nodes[] = ['op' => 'cmp', 'field' => $field, 'cmp' => $op, 'value' => $values[0]];
	}

	if ($filter !== null) {
		$nodes[] = $filter;
	}

	return cacti_sizeof($nodes) ? rest_api_filter_join('and', $nodes) : null;
}

/**
 * Run a List or Get query for a resource.
 *
 * @param RestApiResource                                        $res        Resource.
 * @param int                                                    $user_id    Caller.
 * @param array<string,mixed>                                    $params     Query parameters.
 * @param array<int,array{0:string,1:string,2:array<int,mixed>}> $forced     Extra conditions [field, 'eq', [value]] (parent id, item id).
 * @param bool                                                   $single     Return one item.
 * @param string                                                 $collection Collection path the page token is bound to.
 *
 * @return array{data:mixed,total:int,next_page_token:string,query:RestApiQuery}
 *
 * @throws Rest_Api_Error
 */
function rest_api_run_query(array $res, int $user_id, array $params, array $forced = [], bool $single = false, string $collection = '') : array {
	$fields = rest_api_resource_fields($res, $user_id);
	$query  = rest_api_parse_query($fields, $res, $params, $single, $collection);
	$hints  = rest_api_filter_hints($query['filter']);

	foreach ($forced as $filter) {
		if (!isset($fields[$filter[0]]) && !isset($res['fields'][$filter[0]])) {
			throw new Rest_Api_Error(500, 'RESOURCE_MISCONFIGURED', 'Unknown relation field ' . $filter[0]);
		}

		if (!isset($fields[$filter[0]])) {
			$fields[$filter[0]] = rest_api_normalize_resource(['name' => 'x', 'fields' => [$filter[0] => $res['fields'][$filter[0]]]])['fields'][$filter[0]];
		}
	}

	$query['filter'] = rest_api_filter_with($query['filter'], $forced);

	if ($single) {
		$query['page_size'] = 1;
	}

	// a resource with its own response shape (operations) always reads every field
	if (!empty($res['row_format'])) {
		$query['fields'] = array_keys($fields);
	}

	if (!empty($res['handler'])) {
		$context = new Rest_Api_Context($user_id, $res, array_merge($forced, $hints['filters']), $hints['search']);
		rest_api_context_alias();
		$rows    = call_user_func($res['handler'], $context);
		$rows    = is_array($rows) ? $rows : [];

		$formatted = [];

		foreach ($rows as $row) {
			if (is_array($row)) {
				$formatted[] = rest_api_format_row($row, $fields, array_keys($fields));
			}
		}

		[$rows, $total] = rest_api_filter_rows($formatted, $fields, $query);

		$data = [];

		foreach ($rows as $row) {
			$data[] = rest_api_add_name(array_intersect_key($row, array_flip($query['fields'])), $res);
		}
	} else {
		[$where, $sql_params] = rest_api_build_where($res, $fields, $query, $user_id);

		$select = [];

		foreach ($query['fields'] as $name) {
			$select[] = ($fields[$name]['sql'] ?? '') . ' AS `' . $name . '`';
		}

		$order = [];

		foreach ($query['sort'] as [$name, $dir]) {
			$order[] = '(' . ($fields[$name]['sql'] ?? '') . ') ' . $dir;
		}

		$id      = $res['id'] ?? '';
		$order[] = $id . ' ASC';

		foreach ((array) ($res['key'] ?? []) as $ref) {
			if ($ref !== $id) {
				$order[] = $ref . ' ASC';
			}
		}

		// Cacti's PHPDoc types $db_conn as bool|resource, but a connection is a PDO object.
		$cnn = rest_api_resource_connection($res);

		$result = db_fetch_assoc_prepared('SELECT ' . implode(', ', $select) . '
			FROM ' . ($res['from'] ?? '') . '
			' . $where . '
			ORDER BY ' . implode(', ', $order) . '
			LIMIT ' . (int) $query['offset'] . ', ' . (int) $query['page_size'],
			$sql_params, true, $cnn); // @phpstan-ignore argument.type

		if ($result === false) {
			throw new Rest_Api_Error(500, 'QUERY_FAILED', 'The query could not be completed. See the Cacti log for details.');
		}

		$rows = rest_api_rows($result);

		if ($single) {
			$total = cacti_sizeof($rows);
		} else {
			$total = rest_api_int(db_fetch_cell_prepared('SELECT COUNT(*)
				FROM ' . ($res['from'] ?? '') . '
				' . $where,
				$sql_params, '', true, $cnn)); // @phpstan-ignore argument.type
		}

		$data = [];

		foreach ($rows as $row) {
			$data[] = rest_api_add_name(rest_api_format_row($row, $fields, $query['fields']), $res);
		}
	}

	if (!empty($res['row_format']) && is_callable($res['row_format'])) {
		$data = array_map($res['row_format'], $data);
	}

	if ($single) {
		if (!cacti_sizeof($data)) {
			throw rest_api_not_found($res, $res['path'] . '/' . rest_api_str($forced[0][2][0] ?? ''));
		}

		return ['data' => $data[0], 'total' => 1, 'next_page_token' => '', 'query' => $query];
	}

	$next = $query['offset'] + $query['page_size'];

	return [
		'data'            => $data,
		'total'           => $total,
		'next_page_token' => $next < $total && $next <= REST_API_OFFSET_CEILING ? rest_api_page_token_encode($next, $query['binding']) : '',
		'query'           => $query,
	];
}

/**
 * Protobuf name of the repeated field holding the rows of a List response:
 * the collection name in snake_case, as AIP-132 names it (devices,
 * graph_templates). It is sent as its JSON name (graphTemplates).
 *
 * @param RestApiResource $res Resource.
 *
 * @return string
 */
function rest_api_collection_key(array $res) : string {
	return rest_api_snake_name(str_replace('-', '_', $res['name']));
}

/**
 * AIP-132 List response body.
 *
 * @param RestApiResource                                    $res    Resource listed.
 * @param array{data:mixed,total:int,next_page_token:string} $result Result of rest_api_run_query().
 *
 * @return array<string,mixed>
 */
function rest_api_list_response(array $res, array $result) : array {
	return [
		rest_api_collection_key($res) => $result['data'],
		'next_page_token'             => $result['next_page_token'],
		'total_size'                  => $result['total'],
	];
}
