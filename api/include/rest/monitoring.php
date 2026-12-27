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

const REST_API_INSIGHTS = [
	'events'                  => 'cacti-get-timeline',
	'devices/{id}:diagnose'   => 'cacti-diagnose-device',
	'pollers/{id}/statistics' => 'cacti-get-poller-health',
	'graphs/{id}:compare'     => 'cacti-compare-graph-data',
	'graphs/{id}:forecast'    => 'cacti-forecast-capacity',
	'changes'                 => 'cacti-get-changes',
	'interfaces'              => 'cacti-get-top-interfaces',
	'maintenanceWindows'      => 'cacti-list-maintenance',
	'diagnostics/coverage'    => 'cacti-find-monitoring-gaps',
	'topology'                => 'cacti-get-topology',
];

/**
 * Cross-collection analyses require an unrestricted key. Ask the enabled
 * provider for this user's exposed tools, never for arbitrary plugin actions.
 *
 * @param int    $user_id Caller.
 * @param string $scopes  Key scopes.
 *
 * @return array<string,array<string,mixed>>
 */
function rest_api_insights(int $user_id, string $scopes) : array {
	if ($scopes !== '*' || !defined('CACTI_PATH_PLUGINS') || !api_plugin_is_enabled('mcp')) {
		return [];
	}

	$file = CACTI_PATH_PLUGINS . '/mcp/lib/rest_insights.php';

	if (!is_file($file)) {
		return [];
	}

	require_once(CACTI_PATH_PLUGINS . '/mcp/lib/rest_insights.php');

	/** @var string $provider Optional plugin callable. */
	$provider = 'mcp_rest_insights';

	return is_callable($provider) ? $provider($user_id) : [];
}

/**
 * Convert HTTP query strings to the types declared by the tool. Its registry
 * checks ranges, required arguments, exposure and row permissions.
 *
 * @param RestApiRoute        $route Route.
 * @param array<string,mixed> $tool  Visible tool.
 * @param array<string,mixed> $query Query parameters.
 *
 * @return array<string,mixed>
 */
function rest_api_insight_run(array $route, array $tool, array $query) : array {
	$args   = [];
	$schema = (array) ($tool['inputSchema'] ?? []);
	$fields = (array) ($schema['properties'] ?? []);

	if (str_contains($route['child'], '{id}')) {
		$args['name'] = explode('/', $route['child'])[0] . '/' . $route['id'];
	}

	unset($query['pretty']);

	foreach ($query as $key => $value) {
		$name = rest_api_json_name($key);

		if ($name === 'name' || !isset($fields[$name]) || !is_string($value)) {
			throw new Rest_Api_Error(400, 'UNKNOWN_PARAMETER', 'Unknown or invalid parameter', field: $name);
		}

		$field       = (array) $fields[$name];
		$args[$name] = match ($field['type'] ?? '') {
			'integer' => preg_match('/^[0-9]+$/D', $value) ? (int) $value : $value,
			'number'  => is_numeric($value) && is_finite((float) $value) ? (float) $value : $value,
			default   => $value,
		};
	}

	if (!is_callable($tool['run'] ?? null)) {
		throw new Rest_Api_Error(503, 'PROVIDER_UNAVAILABLE', 'Monitoring provider unavailable');
	}

	$out = (array) $tool['run']((object) $args);

	if (!isset($out['result'])) {
		throw new Rest_Api_Error(rest_api_int($out['status'] ?? 500), rest_api_str($out['reason'] ?? 'QUERY_FAILED'), 'The monitoring request could not be completed');
	}

	return (array) $out['result'];
}

/**
 * Prometheus text format. Use bounded labels and the same device visibility
 * as the inventory API. An empty installation has zeroes, a failed query does not.
 *
 * @param int $user_id Caller.
 *
 * @return string
 */
function rest_api_metrics(int $user_id) : string {
	$errors_sql = db_column_exists('host', 'current_errors') ? 'SUM(current_errors)' : 'NULL';
	$rows       = db_fetch_assoc_prepared("SELECT status, COUNT(*) AS devices, $errors_sql AS errors
		FROM host WHERE disabled <> 'on' AND id IN (" . rest_api_acl_device_sql($user_id) . ') GROUP BY status', []);

	if ($rows === false) {
		throw new Rest_Api_Error(500, 'QUERY_FAILED', 'Could not read device metrics');
	}

	$counts = [];
	$errors = 0;

	foreach (rest_api_rows($rows) as $row) {
		$counts[rest_api_int($row['status'])] = rest_api_int($row['devices']);
		$errors += rest_api_int($row['errors']);
	}

	$text = "# HELP cacti_devices Enabled devices by current state.\n# TYPE cacti_devices gauge\n";

	foreach (['unknown', 'down', 'recovering', 'up', 'error'] as $id => $state) {
		$text .= 'cacti_devices{state="' . $state . '"} ' . ($counts[$id] ?? 0) . "\n";
	}

	if ($errors_sql === 'NULL') {
		return $text;
	}

	return $text . "# HELP cacti_poll_errors Current device polling errors.\n# TYPE cacti_poll_errors gauge\ncacti_poll_errors $errors\n";
}

/**
 * Scan forward in id order. Only report removals of names supplied by
 * the caller in the scanned range. Losing visibility looks like deletion.
 * A full client page bounds the scan even when many rows disappeared.
 *
 * @param RestApiResource     $res     Inventory collection.
 * @param int                 $user_id Caller.
 * @param array<string,mixed> $body    Prior configuration fingerprints.
 *
 * @return array<string,mixed>
 */
function rest_api_inventory_sync(array $res, int $user_id, array $body) : array {
	$body  = rest_api_normalize_params($body);
	$after = $body['after_id'] ?? 0;
	$known = $body['known'] ?? [];

	if (array_diff(array_keys($body), ['after_id', 'known']) || !is_int($after) || $after < 0 || !is_array($known) || count($known) > 100) {
		throw new Rest_Api_Error(400, 'INVALID_BODY', 'Send a nonnegative afterId and at most 100 known id and fingerprint pairs');
	}

	foreach ($known as $id => $fingerprint) {
		if (!is_int($id) || $id <= $after || !is_string($fingerprint) || !preg_match('/^[a-f0-9]{32}$/D', $fingerprint)) {
			throw new Rest_Api_Error(400, 'INVALID_BODY', 'Each known id must follow afterId and have a valid fingerprint');
		}
	}

	$forced = [['id', 'gt', [$after]]];
	$end    = null;

	if (count($known) === 100) {
		$end      = max(array_keys($known));
		$forced[] = ['id', 'lte', [$end]];
	}

	$write   = rest_api_write_definition($res);
	$ignore  = $write['etag_ignore'] ?? [];
	$fields  = array_diff(array_keys(rest_api_resource_fields($res, $user_id)), $ignore);
	$result  = rest_api_run_query($res, $user_id, ['read_mask' => implode(',', $fields), 'order_by' => 'id', 'page_size' => '100'], $forced);
	$changes = [];
	$rows    = rest_api_rows($result['data']);

	// A full page may be followed by another page even if the count changed.
	if ($rows && count($rows) === $result['query']['page_size']) {
		$end = rest_api_int($rows[count($rows) - 1]['id']);
	}

	foreach ($rows as $row) {
		$id          = rest_api_int($row['id']);
		$fingerprint = rest_api_etag($row);

		if (($known[$id] ?? '') !== $fingerprint) {
			$changes[] = ['resource' => $row, 'fingerprint' => $fingerprint];
		}

		unset($known[$id]);
	}

	$removed = [];

	foreach (array_keys($known) as $id) {
		if ($end === null || $id <= $end) {
			$removed[] = $res['path'] . '/' . $id;
		}
	}

	return ['changes' => $changes, 'removed' => $removed, 'next_id' => $end];
}

/**
 * Preview normalized input after the normal field, mask and etag checks.
 * Never echo a write-only value or a field outside the caller's read realm.
 *
 * @param RestApiResource     $res     Collection.
 * @param RestApiWrite        $write   Write definition.
 * @param int                 $user_id Caller.
 * @param array<string,mixed> $values  Proposed values.
 * @param array<string,mixed> $current Current values for an update.
 *
 * @return array<string,mixed>
 */
function rest_api_preview(array $res, array $write, int $user_id, array $values, array $current = []) : array {
	if ($res['path'] === 'devices') {
		// The read projection omits credentials. A partial edit still has to
		// satisfy the selected protocols using the stored passphrases.
		$stored = isset($current['id']) ? rest_api_row(db_fetch_row_prepared('SELECT snmp_version, snmp_auth_protocol, snmp_password,
			snmp_priv_protocol, snmp_priv_passphrase, host_template_id, site_id, poller_id FROM host WHERE id = ?', [$current['id']])) : [];
		$device = $values + $stored + rest_api_device_defaults();
		rest_api_device_references($device);

		if (rest_api_int($device['snmp_version']) === 3) {
			foreach (['snmp_password' => 'snmp_auth_protocol', 'snmp_priv_passphrase' => 'snmp_priv_protocol'] as $field => $protocol) {
				$value = (string) preg_replace('/[\x00-\x1f\x7f]/', '', rest_api_str($device[$field]));

				if ($device[$protocol] !== '[None]' && ($field === 'snmp_password' || $value !== '') && strlen($value) < 8) {
					throw new Rest_Api_Error(400, 'INVALID_VALUE', 'SNMPv3 passphrases must contain at least eight bytes', field: rest_api_json_name($field));
				}
			}
		}
	}

	$fields  = rest_api_resource_fields($res, $user_id);
	$changes = [];

	foreach ($values as $field => $value) {
		if (!empty($write['fields'][$field]['input_only']) || !isset($fields[$field])) {
			$changes[] = ['field' => rest_api_json_name($field), 'redacted' => true];
		} elseif (!array_key_exists($field, $current) || $value !== $current[$field]) {
			$changes[] = ['field' => rest_api_json_name($field), 'before' => $current[$field] ?? null, 'after' => $value];
		}
	}

	return ['validate_only' => true, 'changes' => $changes];
}
