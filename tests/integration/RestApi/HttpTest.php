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
*/

/*
 * End to end: real HTTP requests to api.php served by a web server for this
 * Cacti. Set REST_API_E2E_BASE to the API base URL, for example
 * http://127.0.0.1:8080/cacti/api/public/index.php/v1; without it these
 * tests are skipped. A key for the admin account is created and removed.
 */

/**
 * Make a request.
 *
 * @param string                   $path    Path below the API base, or an absolute URL.
 * @param array<string,string>     $headers Request headers; Authorization is added unless given.
 * @param string                   $method  HTTP method.
 * @param array<string,mixed>|null $body    JSON body.
 *
 * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
 */
function rest_api_e2e(string $path, array $headers = [], string $method = 'GET', ?array $body = null) : array {
	if ($body !== null) {
		$headers['Content-Type'] = 'application/json';
	}

	if (!array_key_exists('Authorization', $headers)) {
		$headers['Authorization'] = 'Bearer ' . $GLOBALS['rest_api_e2e_key'];
	}

	$lines = [];

	foreach ($headers as $name => $value) {
		if ($value !== '') {
			$lines[] = $name . ': ' . $value;
		}
	}

	$context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $lines), 'ignore_errors' => true, 'timeout' => 30, 'content' => $body === null ? '' : (string) json_encode($body)]]);
	$url     = str_starts_with($path, 'http') ? $path : getenv('REST_API_E2E_BASE') . $path;
	$body    = (string) @file_get_contents($url, false, $context);
	$status  = 0;
	$out     = [];

	foreach ($http_response_header ?? [] as $line) {
		if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
			$status = (int) $m[1];
			$out    = [];
		} elseif (strpos($line, ':') !== false) {
			[$name, $value]           = explode(':', $line, 2);
			$out[strtolower($name)]   = trim($value);
		}
	}

	return ['status' => $status, 'headers' => $out, 'body' => $body, 'json' => json_decode($body, true)];
}

/**
 * The ErrorInfo reason of an error response.
 *
 * @param array{json:mixed} $response Response.
 *
 * @return string
 */
function rest_api_e2e_reason(array $response) : string {
	return (string) ($response['json']['error']['details'][0]['reason'] ?? '');
}

beforeAll(function (): void {
	if (getenv('REST_API_E2E_BASE') === false) {
		return;
	}

	$key = rest_api_key_create(1, 'e2e-' . bin2hex(random_bytes(3)), 1, '*', '', 1);

	$GLOBALS['rest_api_e2e_id']     = is_array($key) ? $key['id'] : 0;
	$GLOBALS['rest_api_e2e_key']    = is_array($key) ? $key['token'] : '';
	$GLOBALS['rest_api_e2e_cors']   = read_config_option('rest_api_cors_origins', true);
	$GLOBALS['rest_api_e2e_limits'] = db_fetch_row('SELECT * FROM rest_api_user_limits WHERE user_id = 1');

	// these tests send bursts of requests, including concurrent ones; the per user bucket is not under test
	db_execute("REPLACE INTO rest_api_user_limits
		(user_id, rpm, burst, blocked, notes, updated_by)
		VALUES (1, 60000, 10000, '', 'REST API tests', 1)");
});

afterAll(function (): void {
	if (!empty($GLOBALS['rest_api_e2e_id'])) {
		db_execute_prepared('DELETE FROM rest_api_keys WHERE id = ?', [$GLOBALS['rest_api_e2e_id']]);
		set_config_option('rest_api_cors_origins', (string) ($GLOBALS['rest_api_e2e_cors'] ?? ''));
		db_execute('DELETE FROM rest_api_user_limits WHERE user_id = 1');

		$limits = $GLOBALS['rest_api_e2e_limits'] ?? [];

		if (is_array($limits) && cacti_sizeof($limits)) {
			db_execute_prepared('INSERT INTO rest_api_user_limits
				(user_id, rpm, burst, blocked, notes, updated_by)
				VALUES (?, ?, ?, ?, ?, ?)',
				[$limits['user_id'], $limits['rpm'], $limits['burst'], $limits['blocked'], $limits['notes'], $limits['updated_by']]);
		}
	}
});

beforeEach(function (): void {
	if (getenv('REST_API_E2E_BASE') === false) {
		$this->markTestSkipped('REST_API_E2E_BASE is not set');
	}
});

describe('HTTP: authentication and read-only methods', function () {
	it('refuses a missing or unknown key with google.rpc.Status', function () {
		$missing = rest_api_e2e('/version', ['Authorization' => '']);

		expect($missing['status'])->toBe(401);
		expect($missing['json']['error']['status'])->toBe('UNAUTHENTICATED');
		expect(rest_api_e2e_reason($missing))->toBe('API_KEY_MISSING');
		expect($missing['headers']['www-authenticate'])->toContain('Bearer');

		$bad = rest_api_e2e('/me', ['Authorization' => 'Bearer cacti_00000000_' . str_repeat('A', 43)]);

		expect([$bad['status'], rest_api_e2e_reason($bad)])->toBe([401, 'API_KEY_INVALID']);
	});

	it('answers methods the API never uses with 405 UNIMPLEMENTED', function (string $method) {
		$response = rest_api_e2e('/devices', [], $method);

		expect($response['status'])->toBe(405);
		expect($response['json']['error']['status'])->toBe('UNIMPLEMENTED');
		expect($response['headers']['allow'])->toBe('GET, HEAD, POST, PATCH, DELETE, OPTIONS');
	})->with(['PUT', 'TRACE']);

	it('answers a method a path does not support with 405 and what it allows', function () {
		$response = rest_api_e2e('/pollers', [], 'POST', []);

		expect([$response['status'], rest_api_e2e_reason($response)])->toBe([405, 'METHOD_NOT_ALLOWED']);
		expect($response['headers']['allow'])->toBe('GET, HEAD, OPTIONS');
	});

	it('serves the meta endpoints', function () {
		expect(rest_api_e2e('/version')['json'])->toHaveKeys(['api', 'plugin', 'cacti']);
		expect(rest_api_e2e('/me')['json'])->toHaveKeys(['user', 'key', 'rateLimits', 'resources']);
		expect(rest_api_e2e('/openapi.json')['json']['openapi'])->toBe('3.1.0');
		expect(rest_api_e2e('/restapi.proto')['body'])->toContain('rpc ListDevices(ListDevicesRequest) returns (ListDevicesResponse)');
		expect(rest_api_e2e('/timespans')['json'])->toHaveKey('timespans');
	});
});

describe('HTTP: JSON names and parameters', function () {
	it('writes lowerCamelCase members and accepts both parameter spellings', function () {
		$camel = rest_api_e2e('/devices?pageSize=1&readMask=id,hostTemplateId');
		$snake = rest_api_e2e('/devices?page_size=1&read_mask=id,host_template_id');

		expect($camel['status'])->toBe(200);
		expect($camel['json'])->toHaveKeys(['devices', 'nextPageToken', 'totalSize']);
		expect($camel['json']['devices'][0] ?? ['name' => '', 'id' => 0, 'hostTemplateId' => 0])->toHaveKeys(['name', 'id', 'hostTemplateId']);
		expect($snake['body'])->toBe($camel['body']);

		$dup = rest_api_e2e('/devices?pageSize=1&page_size=2');

		expect([$dup['status'], rest_api_e2e_reason($dup)])->toBe([400, 'DUPLICATE_PARAMETER']);
		expect($dup['json']['error']['details'][1]['fieldViolations'][0]['field'])->toBe('pageSize');
	});

	it('refuses old conventions, bad filters and credential fields', function (string $query, string $reason) {
		$response = rest_api_e2e('/devices?' . $query);

		expect([$response['status'], rest_api_e2e_reason($response)])->toBe([400, $reason]);
	})->with([
		'old paging'        => ['offset=1&page=2', 'UNKNOWN_PARAMETER'],
		'filter syntax'     => ['filter=' . rawurlencode('status = ('), 'INVALID_FILTER'],
		'credential filter' => ['filter=' . rawurlencode('snmp_community = public'), 'UNKNOWN_FIELD'],
		'credential mask'   => ['readMask=snmp_community', 'UNKNOWN_FIELD'],
		'bad page token'    => ['pageToken=nope', 'INVALID_PAGE_TOKEN'],
	]);

	it('pages with a signed token and refuses a forged one', function () {
		$first = rest_api_e2e('/devices?pageSize=1&orderBy=id');
		$token = (string) ($first['json']['nextPageToken'] ?? '');

		if ($token === '') {
			$this->markTestSkipped('needs at least two devices');
		}

		expect(rest_api_e2e('/devices?pageSize=1&orderBy=id&pageToken=' . rawurlencode($token))['status'])->toBe(200);

		$forged = rest_api_e2e('/devices?pageSize=1&orderBy=id&pageToken=' . rawurlencode(explode('.', $token)[0] . '.' . str_repeat('A', 43)));

		expect([$forged['status'], rest_api_e2e_reason($forged)])->toBe([400, 'INVALID_PAGE_TOKEN']);
	});

	it('runs an AIP-160 filter and never returns credentials', function () {
		expect(rest_api_e2e('/devices?filter=' . rawurlencode('(status = 3 OR status = 1) AND NOT disabled = true AND site != null OR site = null'))['status'])->toBe(200);
		expect(rest_api_e2e('/devices?readMask=*')['body'])->not->toMatch('/snmp_?community|snmp_?password|passphrase/i');
	});

	it('names a missing resource with ResourceInfo and answers 304 to a matching ETag', function () {
		$missing = rest_api_e2e('/devices/999999999');

		expect($missing['status'])->toBe(404);
		expect($missing['json']['error']['details'][1])->toMatchArray(['@type' => 'type.googleapis.com/google.rpc.ResourceInfo', 'resourceName' => 'devices/999999999']);

		$first = rest_api_e2e('/version');

		expect(rest_api_e2e('/version', ['If-None-Match' => $first['headers']['etag']])['status'])->toBe(304);
	});
});

describe('HTTP: collections added for read-only parity', function () {
	it('reads a graph through its device, custom methods included', function () {
		$list  = rest_api_e2e('/graphs?pageSize=1&readMask=id,hostId&filter=' . rawurlencode('hostId > 0'));
		$graph = $list['json']['graphs'][0] ?? null;

		if ($graph === null) {
			$this->markTestSkipped('needs a graph on a device');
		}

		$nested = rest_api_e2e('/devices/' . $graph['hostId'] . '/graphs/' . $graph['id']);

		expect($nested['status'])->toBe(200);
		expect($nested['json']['name'])->toBe('graphs/' . $graph['id']);
		expect(rest_api_e2e('/devices/' . $graph['hostId'] . '/graphs/' . $graph['id'] . ':listColumns')['json']['graph'])->toBe('graphs/' . $graph['id']);

		$elsewhere = rest_api_e2e('/devices/999999999/graphs/' . $graph['id']);

		expect([$elsewhere['status'], rest_api_e2e_reason($elsewhere)])->toBe([404, 'RESOURCE_NOT_FOUND']);
	});

	it('lists plugins by directory and the caller\'s own keys without secrets', function () {
		db_execute("INSERT INTO plugin_config
			(directory, name, status, version)
			VALUES ('e2e_plugin', 'E2E Plugin', 1, '1.0')");

		$plugin = rest_api_e2e('/plugins/e2e_plugin');

		db_execute("DELETE FROM plugin_config
			WHERE directory = 'e2e_plugin'");

		expect($plugin['json'])->toMatchArray(['name' => 'plugins/e2e_plugin', 'id' => 'e2e_plugin', 'enabled' => true]);

		$keys = rest_api_e2e('/keys?readMask=*');

		expect(array_column($keys['json']['keys'], 'id'))->toContain($GLOBALS['rest_api_e2e_id']);
		expect($keys['body'])->not->toContain('secret')->not->toContain(substr($GLOBALS['rest_api_e2e_key'], 15));
	});

	it('answers CORS only for listed origins, preflight included', function () {
		set_config_option('rest_api_cors_origins', 'https://grafana.example.com');

		$allowed   = rest_api_e2e('/version', ['Origin' => 'https://grafana.example.com']);
		$other     = rest_api_e2e('/version', ['Origin' => 'https://elsewhere.example.com']);
		$preflight = rest_api_e2e('/devices', ['Authorization' => '', 'Origin' => 'https://grafana.example.com', 'Access-Control-Request-Method' => 'GET'], 'OPTIONS');

		expect($allowed['headers']['access-control-allow-origin'])->toBe('https://grafana.example.com');
		expect($allowed['headers']['vary'])->toContain('Origin');
		expect($other['headers'])->not->toHaveKey('access-control-allow-origin');
		expect($preflight['status'])->toBe(204);
		expect($preflight['headers'])->toMatchArray(['access-control-allow-methods' => 'GET, HEAD, POST, PATCH, DELETE, OPTIONS', 'access-control-allow-headers' => 'Authorization, Content-Type, If-Match, If-None-Match, Idempotency-Key']);
	});
});

describe('HTTP: changes', function () {
	it('creates, updates with guards, and deletes a site', function () {
		$created = rest_api_e2e('/sites', [], 'POST', ['displayName' => 'e2e site', 'city' => 'Toronto', 'latitude' => 43.65]);

		expect($created['status'])->toBe(200);
		expect($created['json'])->toMatchArray(['displayName' => 'e2e site', 'city' => 'Toronto', 'latitude' => 43.65]);

		$name = $created['json']['name'];
		$etag = $created['json']['etag'];

		$read = rest_api_e2e('/' . $name);

		expect($read['json']['etag'])->toBe($etag);
		expect($read['headers']['etag'])->toBe('"' . $etag . '"');

		$updated = rest_api_e2e('/' . $name, ['If-Match' => '"' . $etag . '"'], 'PATCH', ['city' => 'Ottawa']);

		expect($updated['json']['city'])->toBe('Ottawa');
		expect($updated['json']['etag'])->not->toBe($etag);

		$stale = rest_api_e2e('/' . $name, ['If-Match' => '"' . $etag . '"'], 'PATCH', ['city' => 'Quebec']);

		expect([$stale['status'], $stale['json']['error']['status']])->toBe([412, 'FAILED_PRECONDITION']);

		$stale = rest_api_e2e('/' . $name, [], 'PATCH', ['city' => 'Quebec', 'etag' => $etag]);

		expect([$stale['status'], $stale['json']['error']['status']])->toBe([409, 'ABORTED']);

		$masked = rest_api_e2e('/' . $name . '?updateMask=city,notes', [], 'PATCH', ['city' => 'Quebec', 'state' => 'ignored']);

		expect($masked['json'])->toMatchArray(['city' => 'Quebec', 'notes' => '']);

		// the ETag header of a change is the resource's etag, so it can be sent back as If-Match
		expect($created['headers']['etag'])->toBe('"' . $etag . '"');
		expect($masked['headers']['etag'])->toBe('"' . $masked['json']['etag'] . '"');
		expect(rest_api_e2e('/' . $name, ['If-Match' => $masked['headers']['etag']], 'PATCH', ['city' => 'Montreal'])['status'])->toBe(200);
		expect(rest_api_e2e('/' . $name, [], 'PATCH', ['bogus' => 1])['status'])->toBe(400);
		expect(rest_api_e2e('/' . $name, [], 'DELETE')['body'])->toBe('{}');
		expect(rest_api_e2e('/' . $name)['status'])->toBe(404);
	});

	it('replays a change made with a retry key and refuses the key for another request', function () {
		$headers = ['Idempotency-Key' => 'e2e-' . bin2hex(random_bytes(8))];
		$first   = rest_api_e2e('/sites', $headers, 'POST', ['displayName' => 'e2e retry']);
		$again   = rest_api_e2e('/sites', $headers, 'POST', ['displayName' => 'e2e retry']);

		expect($again['status'])->toBe(200);
		expect($again['json']['id'])->toBe($first['json']['id']);
		expect($again['headers']['idempotent-replayed'])->toBe('true');
		expect($first['headers'])->not->toHaveKey('idempotent-replayed');

		$reused = rest_api_e2e('/sites', $headers, 'POST', ['displayName' => 'something else']);

		expect([$reused['status'], rest_api_e2e_reason($reused)])->toBe([409, 'REQUEST_ID_REUSED']);

		rest_api_e2e('/' . $first['json']['name'], [], 'DELETE');
	});

	it('refuses a retry key reused for the same body under another parent', function () {
		$tree_a  = rest_api_e2e('/trees', [], 'POST', ['displayName' => 'e2e retry A'])['json'];
		$tree_b  = rest_api_e2e('/trees', [], 'POST', ['displayName' => 'e2e retry B'])['json'];
		$headers = ['Idempotency-Key' => 'e2e-' . bin2hex(random_bytes(8))];

		$first  = rest_api_e2e('/trees/' . $tree_a['id'] . '/items', $headers, 'POST', ['title' => 'e2e branch']);
		$second = rest_api_e2e('/trees/' . $tree_b['id'] . '/items', $headers, 'POST', ['title' => 'e2e branch']);

		expect($first['status'])->toBe(200);
		expect([$second['status'], rest_api_e2e_reason($second)])->toBe([409, 'REQUEST_ID_REUSED']);
		expect($second['headers'])->not->toHaveKey('idempotent-replayed');
		expect(rest_api_e2e('/trees/' . $tree_b['id'] . '/items')['json']['totalSize'])->toBe(0);

		rest_api_e2e('/trees/' . $tree_a['id'], [], 'DELETE');
		rest_api_e2e('/trees/' . $tree_b['id'], [], 'DELETE');
	});

	it('lets only one of several concurrent changes made from the same etag succeed', function () {
		$site  = rest_api_e2e('/sites', [], 'POST', ['displayName' => 'e2e race', 'city' => 'Start'])['json'];
		$multi = curl_multi_init();
		$calls = [];

		foreach (range(1, 6) as $n) {
			$call = curl_init(getenv('REST_API_E2E_BASE') . '/' . $site['name']);

			curl_setopt_array($call, [
				CURLOPT_CUSTOMREQUEST  => 'PATCH',
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT        => 30,
				CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $GLOBALS['rest_api_e2e_key'], 'Content-Type: application/json', 'If-Match: "' . $site['etag'] . '"'],
				CURLOPT_POSTFIELDS     => (string) json_encode(['city' => 'City ' . $n]),
			]);

			curl_multi_add_handle($multi, $call);

			$calls[$n] = $call;
		}

		do {
			$status = curl_multi_exec($multi, $running);

			if ($running) {
				curl_multi_select($multi);
			}
		} while ($running && $status === CURLM_OK);

		$codes  = [];
		$cities = [];

		foreach ($calls as $n => $call) {
			$codes[$n] = curl_getinfo($call, CURLINFO_RESPONSE_CODE);

			if ($codes[$n] === 200) {
				$cities[] = 'City ' . $n;
			}

			curl_multi_remove_handle($multi, $call);
		}

		curl_multi_close($multi);

		// exactly one change wins; every other one read the new etag under the lock and was refused
		expect(array_count_values($codes)[200] ?? 0)->toBe(1);
		expect(array_values(array_diff($codes, [200, 409, 412])))->toBe([]);
		expect(rest_api_e2e('/' . $site['name'])['json']['city'])->toBe($cities[0]);

		rest_api_e2e('/' . $site['name'], [], 'DELETE');
	});

	it('makes a change wait for one in progress, then check its guard against what that one wrote', function () {
		$site  = rest_api_e2e('/sites', [], 'POST', ['displayName' => 'e2e held', 'city' => 'Start'])['json'];
		$token = rest_api_write_lock($site['name']);
		$multi = curl_multi_init();
		$calls = [];

		foreach (range(1, 3) as $n) {
			$call = curl_init(getenv('REST_API_E2E_BASE') . '/' . $site['name']);

			curl_setopt_array($call, [
				CURLOPT_CUSTOMREQUEST  => 'PATCH',
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT        => 30,
				CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $GLOBALS['rest_api_e2e_key'], 'Content-Type: application/json', 'If-Match: "' . $site['etag'] . '"'],
				CURLOPT_POSTFIELDS     => (string) json_encode(['city' => 'Stale ' . $n]),
			]);

			curl_multi_add_handle($multi, $call);

			$calls[] = $call;
		}

		// let the requests reach the lock; they must still be waiting on it
		$until = microtime(true) + 1.5;

		do {
			curl_multi_exec($multi, $running);
			curl_multi_select($multi, 0.1);
		} while (microtime(true) < $until);

		expect($running)->toBe(3);

		// the change in progress lands, then frees the object
		db_execute_prepared("UPDATE sites SET city = 'Holder' WHERE id = ?", [$site['id']]);
		rest_api_write_unlock($site['name'], $token);

		do {
			$status = curl_multi_exec($multi, $running);

			if ($running) {
				curl_multi_select($multi);
			}
		} while ($running && $status === CURLM_OK);

		$codes = [];

		foreach ($calls as $call) {
			$codes[] = curl_getinfo($call, CURLINFO_RESPONSE_CODE);

			curl_multi_remove_handle($multi, $call);
		}

		curl_multi_close($multi);

		expect($codes)->toBe([412, 412, 412]);
		expect(rest_api_e2e('/' . $site['name'])['json']['city'])->toBe('Holder');

		rest_api_e2e('/' . $site['name'], [], 'DELETE');
	});

	it('creates a data query graph, only for an index the device has', function () {
		$query  = db_fetch_row("SELECT sqg.id, sqg.snmp_query_id, sqg.graph_template_id FROM snmp_query_graph AS sqg INNER JOIN snmp_query AS sq ON sq.id = sqg.snmp_query_id WHERE sq.name = 'SNMP - Interface Statistics' LIMIT 1");
		$device = rest_api_e2e('/devices', [], 'POST', ['description' => 'e2e data query', 'hostname' => '192.0.2.193', 'availabilityMethod' => 0, 'snmpVersion' => 2, 'snmpCommunity' => 'x'])['json'];

		db_execute_prepared("INSERT INTO host_snmp_query (host_id, snmp_query_id, sort_field, title_format, reindex_method) VALUES (?, ?, 'ifIndex', '|query_ifIndex|', 0)", [$device['id'], $query['snmp_query_id']]);

		foreach (['ifIndex' => '7', 'ifDescr' => 'eth7', 'ifName' => 'eth7', 'ifOperStatus' => 'Up'] as $field => $value) {
			db_execute_prepared("INSERT INTO host_snmp_cache (host_id, snmp_query_id, field_name, field_value, snmp_index, oid, present) VALUES (?, ?, ?, ?, '7', '', 1)", [$device['id'], $query['snmp_query_id'], $field, $value]);
		}

		$body  = ['graphTemplateId' => (int) $query['graph_template_id'], 'snmpQueryId' => (int) $query['snmp_query_id'], 'snmpQueryGraphId' => (int) $query['id'], 'snmpIndex' => '99'];
		$wrong = rest_api_e2e('/' . $device['name'] . '/graphs', [], 'POST', $body);
		$right = rest_api_e2e('/' . $device['name'] . '/graphs', [], 'POST', ['snmpIndex' => '7'] + $body);
		$items = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM poller_item WHERE host_id = ?', [$device['id']]);

		rest_api_e2e('/' . $device['name'] . '?force=true', [], 'DELETE');

		expect([$wrong['status'], rest_api_e2e_reason($wrong)])->toBe([400, 'INVALID_REFERENCE']);
		expect([$right['status'], $right['json']['snmpIndex'] ?? null])->toBe([200, '7']);
		expect($items)->toBeGreaterThan(0);
	});

	it('answers in JSON for a graph without a device', function () {
		$template = db_fetch_cell("SELECT gt.id FROM graph_templates AS gt INNER JOIN graph_templates_item AS gti ON gti.graph_template_id = gt.id AND gti.local_graph_id = 0 INNER JOIN data_template_rrd AS dtr ON dtr.id = gti.task_item_id WHERE gt.multiple = 'on' AND gt.id NOT IN (SELECT graph_template_id FROM snmp_query_graph) LIMIT 1")
			?: db_fetch_cell('SELECT gti.graph_template_id FROM graph_templates_item AS gti INNER JOIN data_template_rrd AS dtr ON dtr.id = gti.task_item_id WHERE gti.local_graph_id = 0 AND gti.graph_template_id NOT IN (SELECT graph_template_id FROM snmp_query_graph) AND gti.graph_template_id NOT IN (SELECT graph_template_id FROM graph_local WHERE host_id = 0) LIMIT 1');
		$graph = rest_api_e2e('/graphs', [], 'POST', ['graphTemplateId' => (int) $template, 'hostId' => 0]);

		expect($graph['status'])->toBe(200);
		expect($graph['json'])->toBeArray();

		rest_api_e2e('/graphs/' . $graph['json']['id'], [], 'DELETE');
	});

	it('fills the poller cache again when a device disabled by an update is enabled', function () {
		$template = db_fetch_cell('SELECT gti.graph_template_id
			FROM graph_templates_item AS gti
			INNER JOIN data_template_rrd AS dtr
			ON dtr.id = gti.task_item_id
			INNER JOIN data_template_data AS dtd
			ON dtd.data_template_id = dtr.data_template_id
			INNER JOIN data_input AS di
			ON di.id = dtd.data_input_id
			WHERE gti.local_graph_id = 0
			AND dtd.local_data_id = 0
			AND di.type_id = 2
			LIMIT 1');
		$device   = rest_api_e2e('/devices', [], 'POST', ['description' => 'e2e enable', 'hostname' => '192.0.2.194', 'availabilityMethod' => 0])['json'];
		$items    = function () use ($device): int {
			return (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM poller_item WHERE host_id = ?', [$device['id']]);
		};

		rest_api_e2e('/' . $device['name'] . '/graphs', [], 'POST', ['graphTemplateId' => (int) $template]);

		$before = $items();

		rest_api_e2e('/' . $device['name'], [], 'PATCH', ['disabled' => true]);

		$disabled = $items();
		$enabled  = rest_api_e2e('/' . $device['name'] . ':enable', [], 'POST');
		$after    = $items();

		rest_api_e2e('/' . $device['name'] . '?force=true', [], 'DELETE');

		expect([$before > 0, $disabled, $enabled['status'], $after])->toBe([true, 0, 200, $before]);
	});

	it('runs a device through its life: create, actions, operations, graphs, trees and delete', function () {
		$device = rest_api_e2e('/devices', [], 'POST', ['description' => 'e2e device', 'hostname' => '192.0.2.199', 'snmpVersion' => 2, 'snmpCommunity' => 'e2e-secret', 'availabilityMethod' => 0]);

		expect($device['status'])->toBe(200);
		expect($device['body'])->not->toContain('e2e-secret');

		$id = $device['json']['id'];

		expect(rest_api_e2e('/devices/' . $id . ':disable', [], 'POST')['json']['disabled'])->toBeTrue();
		expect(rest_api_e2e('/devices/' . $id . ':enable', [], 'POST')['json']['disabled'])->toBeFalse();

		// long-running: reindex runs on a worker, poll after the poller
		$reindex = rest_api_e2e('/devices/' . $id . ':reindex', [], 'POST');
		$poll    = rest_api_e2e('/devices/' . $id . ':poll', [], 'POST');

		expect($reindex['json'])->toMatchArray(['done' => false]);
		expect($reindex['json']['metadata'])->toMatchArray(['verb' => 'device.reindex', 'target' => 'devices/' . $id]);

		rest_api_operations_run(60, false);

		$done = rest_api_e2e('/' . $reindex['json']['name']);

		expect($done['json'])->toMatchArray(['done' => true]);
		expect($done['json']['response'])->toMatchArray(['@type' => 'type.googleapis.com/cacti.restapi.v1.Device', 'id' => $id]);
		expect(rest_api_e2e('/' . $poll['json']['name'])['json']['done'])->toBeFalse();

		// the queue runner alone does not finish a poll: no poller cycle has collected the device since the request
		rest_api_operations_run(60, true);

		expect(rest_api_e2e('/' . $poll['json']['name'])['json']['metadata']['state'])->toBe('queued');

		// a real cycle of the device's collector, started after the request, polls it; its poller_bottom finishes the operation
		$polls = (int) db_fetch_cell_prepared('SELECT total_polls FROM host WHERE id = ?', [$id]);

		sleep(2);
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($GLOBALS['config']['base_path'] . '/poller.php') . ' --force 2>&1', $output, $code);

		expect($code)->toBe(0);
		expect((int) db_fetch_cell_prepared('SELECT total_polls FROM host WHERE id = ?', [$id]))->toBeGreaterThan($polls);
		expect(rest_api_e2e('/' . $poll['json']['name'])['json']['metadata']['state'])->toBe('succeeded');
		expect(rest_api_e2e('/operations?filter=' . rawurlencode('target = "devices/' . $id . '"'))['json']['totalSize'])->toBe(2);
		expect(rest_api_e2e('/' . $poll['json']['name'], [], 'DELETE')['body'])->toBe('{}');

		// a graph from a template that is not a data query's
		$template = (int) db_fetch_cell('SELECT MIN(id) FROM graph_templates WHERE id NOT IN (SELECT graph_template_id FROM snmp_query_graph)');
		$graph    = rest_api_e2e('/devices/' . $id . '/graphs', [], 'POST', ['graphTemplateId' => $template]);

		expect($graph['status'])->toBe(200);
		expect($graph['json'])->toMatchArray(['hostId' => $id, 'graphTemplateId' => $template]);

		// a tree, a branch, the device and the graph on it
		$tree   = rest_api_e2e('/trees', [], 'POST', ['displayName' => 'e2e tree']);
		$tid    = $tree['json']['id'];
		$branch = rest_api_e2e('/trees/' . $tid . '/items', [], 'POST', ['title' => 'e2e branch']);

		expect($branch['json'])->toMatchArray(['treeId' => $tid, 'type' => 'branch', 'title' => 'e2e branch']);
		expect(rest_api_e2e('/trees/' . $tid . '/items', [], 'POST', ['parentId' => $branch['json']['id'], 'hostId' => $id])['json']['type'])->toBe('device');
		expect(rest_api_e2e('/trees/' . $tid . '/items', [], 'POST', ['parentId' => $branch['json']['id'], 'localGraphId' => $graph['json']['id']])['json']['type'])->toBe('graph');
		expect(rest_api_e2e('/trees/' . $tid . '/items', [], 'POST', ['parentId' => $branch['json']['id'], 'hostId' => $id])['status'])->toBe(409);
		expect(rest_api_e2e('/treeItems/' . $branch['json']['id'], [], 'PATCH', ['parentId' => 999])['json']['error']['details'][0]['reason'])->toBe('IMMUTABLE_FIELD');
		expect(rest_api_e2e('/treeItems/' . $branch['json']['id'], [], 'PATCH', ['title' => 'renamed'])['json']['title'])->toBe('renamed');
		expect(rest_api_e2e('/treeItems/' . $branch['json']['id'], [], 'DELETE')['status'])->toBe(200);
		expect(rest_api_e2e('/trees/' . $tid . '/items')['json']['totalSize'])->toBe(0);
		expect(rest_api_e2e('/trees/' . $tid, [], 'DELETE')['status'])->toBe(200);

		// a device with graphs needs force
		$refused = rest_api_e2e('/devices/' . $id, [], 'DELETE');

		expect([$refused['status'], $refused['json']['error']['status'], rest_api_e2e_reason($refused)])->toBe([400, 'FAILED_PRECONDITION', 'DEVICE_HAS_GRAPHS']);
		expect(rest_api_e2e('/devices/' . $id . '?force=true', [], 'DELETE')['status'])->toBe(200);
		expect(rest_api_e2e('/devices/' . $id)['status'])->toBe(404);
		expect((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM graph_local WHERE host_id = ?', [$id]))->toBe(0);
	});

	it('refuses to delete a device that has data sources but no graphs unless forced', function () {
		$id       = rest_api_e2e('/devices', [], 'POST', ['description' => 'e2e data source only', 'hostname' => '192.0.2.193', 'availabilityMethod' => 0])['json']['id'];
		$template = (int) db_fetch_cell('SELECT MIN(id) FROM graph_templates WHERE id NOT IN (SELECT graph_template_id FROM snmp_query_graph)');
		$graph    = rest_api_e2e('/devices/' . $id . '/graphs', [], 'POST', ['graphTemplateId' => $template])['json']['id'];
		$sources  = array_column(db_fetch_assoc_prepared('SELECT id FROM data_local WHERE host_id = ? ORDER BY id', [$id]), 'id');

		expect($sources)->not->toBeEmpty();
		expect(rest_api_e2e('/graphs/' . $graph . '?keepDataSources=true', [], 'DELETE')['status'])->toBe(200);
		expect(array_column(db_fetch_assoc_prepared('SELECT id FROM data_local WHERE host_id = ? ORDER BY id', [$id]), 'id'))->toBe($sources);

		$refused = rest_api_e2e('/devices/' . $id, [], 'DELETE');

		expect([$refused['status'], $refused['json']['error']['status'], rest_api_e2e_reason($refused)])->toBe([400, 'FAILED_PRECONDITION', 'DEVICE_HAS_DATA_SOURCES']);
		expect(array_column(db_fetch_assoc_prepared('SELECT id FROM data_local WHERE host_id = ? ORDER BY id', [$id]), 'id'))->toBe($sources);

		expect(rest_api_e2e('/devices/' . $id . '?force=true', [], 'DELETE')['status'])->toBe(200);
		expect((int) db_fetch_cell('SELECT COUNT(*) FROM data_local WHERE id IN (' . implode(',', $sources) . ')'))->toBe(0);
	});

	it('creates a key once with its secret, never with more scopes, and revokes it', function () {
		$created = rest_api_e2e('/keys', [], 'POST', ['displayName' => 'e2e child', 'scopes' => 'devices,keys', 'lifetimeDays' => 1]);

		expect($created['status'])->toBe(200);
		expect($created['json']['key'])->toStartWith('cacti_');

		$child = ['Authorization' => 'Bearer ' . $created['json']['key']];

		expect(rest_api_e2e('/me', $child)['json']['key']['scopes'])->toBe(['devices', 'keys']);

		$escalate = rest_api_e2e('/keys', $child, 'POST', ['displayName' => 'wider', 'scopes' => '*']);

		expect([$escalate['status'], rest_api_e2e_reason($escalate)])->toBe([403, 'SCOPE_ESCALATION']);
		expect(rest_api_e2e('/sites', $child, 'POST', ['displayName' => 'out of scope'])['status'])->toBe(404);
		expect(rest_api_e2e('/' . $created['json']['name'] . ':revoke', [], 'POST')['json']['status'])->toBe('revoked');
		expect(rest_api_e2e('/me', $child)['status'])->toBe(401);

		db_execute_prepared('DELETE FROM rest_api_keys WHERE id = ?', [$created['json']['id']]);
	});

	it('guards a change to the calling key with the etag read just before', function () {
		$name = '/keys/' . $GLOBALS['rest_api_e2e_id'];
		$read = rest_api_e2e($name);

		// reading it counted a use of the key; that is no change to the key
		$renamed = rest_api_e2e($name, ['If-Match' => $read['headers']['etag']], 'PATCH', ['displayName' => $read['json']['displayName']]);

		expect($renamed['status'])->toBe(200);
		expect($renamed['json']['etag'])->toBe($read['json']['etag']);

		// the guard leaves out the last use, so it never answers a conditional read with 304 while that moves
		db_execute_prepared('UPDATE rest_api_keys SET last_used = NOW() - INTERVAL 1 HOUR WHERE id = ?', [$GLOBALS['rest_api_e2e_id']]);

		expect(rest_api_e2e($name, ['If-None-Match' => $read['headers']['etag']])['status'])->toBe(200);
	});

	it('replays a retried change only while its object can still be read', function () {
		$device  = rest_api_e2e('/devices', [], 'POST', ['description' => 'e2e replay', 'hostname' => '192.0.2.194', 'availabilityMethod' => 0])['json'];
		$headers = ['Idempotency-Key' => 'e2e-' . bin2hex(random_bytes(8))];
		$first   = rest_api_e2e('/devices/' . $device['id'], $headers, 'PATCH', ['notes' => 'e2e replay notes']);

		expect($first['status'])->toBe(200);
		expect(rest_api_e2e('/devices/' . $device['id'], $headers, 'PATCH', ['notes' => 'e2e replay notes'])['headers']['idempotent-replayed'] ?? '')->toBe('true');

		rest_api_e2e('/devices/' . $device['id'] . '?force=true', [], 'DELETE');

		$gone = rest_api_e2e('/devices/' . $device['id'], $headers, 'PATCH', ['notes' => 'e2e replay notes']);

		expect($gone['status'])->toBe(404);
		expect($gone['body'])->not->toContain('e2e replay notes');
	});

	it('refuses a stale change after a setting the API does not show has changed', function () {
		$device = rest_api_e2e('/devices', [], 'POST', ['description' => 'e2e hidden setting', 'hostname' => '192.0.2.192', 'availabilityMethod' => 0, 'snmpVersion' => 2, 'snmpCommunity' => 'e2e-one'])['json'];
		$etag   = $device['etag'];

		$first = rest_api_e2e('/devices/' . $device['id'], ['If-Match' => '"' . $etag . '"'], 'PATCH', ['snmpCommunity' => 'e2e-two']);

		expect($first['status'])->toBe(200);
		expect($first['json']['etag'])->not->toBe($etag);
		expect($first['body'])->not->toContain('e2e-two');

		$stale = rest_api_e2e('/devices/' . $device['id'], ['If-Match' => '"' . $etag . '"'], 'PATCH', ['snmpCommunity' => 'e2e-three']);

		expect([$stale['status'], rest_api_e2e_reason($stale)])->toBe([412, 'ETAG_MISMATCH']);
		expect((string) db_fetch_cell_prepared('SELECT snmp_community FROM host WHERE id = ?', [$device['id']]))->toBe('e2e-two');
		expect(rest_api_e2e('/devices/' . $device['id'])['json']['etag'])->toBe($first['json']['etag']);

		rest_api_e2e('/devices/' . $device['id'] . '?force=true', [], 'DELETE');
	});

	it('replays a retried Delete through a parent after the object is gone', function () {
		$device   = rest_api_e2e('/devices', [], 'POST', ['description' => 'e2e nested delete', 'hostname' => '192.0.2.193', 'availabilityMethod' => 0])['json'];
		$template = (int) db_fetch_cell('SELECT MIN(id) FROM graph_templates WHERE id NOT IN (SELECT graph_template_id FROM snmp_query_graph)');
		$graph    = rest_api_e2e('/devices/' . $device['id'] . '/graphs', [], 'POST', ['graphTemplateId' => $template])['json'];
		$headers  = ['Idempotency-Key' => 'e2e-' . bin2hex(random_bytes(8))];
		$path     = '/devices/' . $device['id'] . '/graphs/' . $graph['id'];

		expect(rest_api_e2e($path, $headers, 'DELETE')['body'])->toBe('{}');

		$again = rest_api_e2e($path, $headers, 'DELETE');

		expect([$again['status'], $again['body'], $again['headers']['idempotent-replayed'] ?? ''])->toBe([200, '{}', 'true']);
		expect(rest_api_e2e($path, [], 'DELETE')['status'])->toBe(404);

		rest_api_e2e('/devices/' . $device['id'] . '?force=true', [], 'DELETE');
	});

	it('takes a custom method\'s retry key from its body', function () {
		$device  = rest_api_e2e('/devices', [], 'POST', ['description' => 'e2e body retry', 'hostname' => '192.0.2.197', 'availabilityMethod' => 0])['json'];
		$body    = ['requestId' => 'e2e-' . bin2hex(random_bytes(8))];
		$first   = rest_api_e2e('/devices/' . $device['id'] . ':reindex', [], 'POST', $body);
		$again   = rest_api_e2e('/devices/' . $device['id'] . ':reindex', [], 'POST', $body);

		expect($first['status'])->toBe(200);
		expect($again['headers']['idempotent-replayed'] ?? '')->toBe('true');
		expect($again['json']['name'])->toBe($first['json']['name']);
		expect(rest_api_e2e('/operations?filter=' . rawurlencode('target = "devices/' . $device['id'] . '"'))['json']['totalSize'])->toBe(1);

		db_execute_prepared('DELETE FROM rest_api_operations WHERE target = ?', ['devices/' . $device['id']]);
		rest_api_e2e('/devices/' . $device['id'] . '?force=true', [], 'DELETE');
	});

	it('returns an operation\'s device only as the caller may read it now', function () {
		$device  = rest_api_e2e('/devices', [], 'POST', ['description' => 'e2e op scope', 'hostname' => '192.0.2.196', 'availabilityMethod' => 0])['json'];
		$reindex = rest_api_e2e('/devices/' . $device['id'] . ':reindex', [], 'POST')['json'];

		rest_api_operations_run(60, false);

		expect(rest_api_e2e('/' . $reindex['name'])['json']['response'])->toMatchArray(['id' => $device['id'], 'hostname' => '192.0.2.196']);

		// another key of the same user that may not read devices sees the operation, not the device
		$key    = rest_api_e2e('/keys', [], 'POST', ['displayName' => 'e2e operations only', 'scopes' => 'operations', 'lifetimeDays' => 1])['json'];
		$other  = rest_api_e2e('/' . $reindex['name'], ['Authorization' => 'Bearer ' . $key['key']]);

		expect($other['status'])->toBe(200);
		expect($other['json']['response'])->toBe(['@type' => 'type.googleapis.com/cacti.restapi.v1.Device', 'name' => 'devices/' . $device['id']]);

		db_execute_prepared('DELETE FROM rest_api_keys WHERE id = ?', [$key['id']]);
		db_execute_prepared('DELETE FROM rest_api_operations WHERE target = ?', ['devices/' . $device['id']]);
		rest_api_e2e('/devices/' . $device['id'] . '?force=true', [], 'DELETE');
	});

	it('does not let a revoked key lock out its address', function () {
		$old = rest_api_e2e('/keys', [], 'POST', ['displayName' => 'e2e old', 'lifetimeDays' => 1])['json'];

		rest_api_e2e('/' . $old['name'] . ':revoke', [], 'POST');

		db_execute("DELETE FROM rest_api_buckets WHERE scope LIKE 'authfail:%'");

		expect(rest_api_e2e_reason(rest_api_e2e('/version', ['Authorization' => 'Bearer ' . $old['key']])))->toBe('API_KEY_REVOKED');
		expect((int) db_fetch_cell("SELECT COUNT(*) FROM rest_api_buckets WHERE scope LIKE 'authfail:%'"))->toBe(0);

		rest_api_e2e('/version', ['Authorization' => 'Bearer cacti_00000000_' . str_repeat('A', 43)]);

		expect((int) db_fetch_cell("SELECT COUNT(*) FROM rest_api_buckets WHERE scope LIKE 'authfail:%'"))->toBe(1);

		db_execute_prepared('DELETE FROM rest_api_keys WHERE id = ?', [$old['id']]);
	});

	it('finishes the reindex of a disabled device', function () {
		$device  = rest_api_e2e('/devices', [], 'POST', ['description' => 'e2e disabled reindex', 'hostname' => '192.0.2.189', 'availabilityMethod' => 0, 'disabled' => true])['json'];
		$reindex = rest_api_e2e('/devices/' . $device['id'] . ':reindex', [], 'POST')['json'];

		rest_api_operations_run(60, false);

		$done = rest_api_e2e('/' . $reindex['name'])['json'];

		expect($done['metadata']['state'])->toBe('succeeded');

		db_execute_prepared('DELETE FROM rest_api_operations WHERE target = ?', ['devices/' . $device['id']]);
		rest_api_e2e('/devices/' . $device['id'] . '?force=true', [], 'DELETE');
	});

	it('acts on a disabled device through its site while the user hides disabled devices', function () {
		$site   = rest_api_e2e('/sites', [], 'POST', ['displayName' => 'e2e hidden'])['json'];
		$device = rest_api_e2e('/devices', [], 'POST', ['description' => 'e2e hidden', 'hostname' => '192.0.2.195', 'availabilityMethod' => 0, 'siteId' => $site['id'], 'disabled' => true])['json'];
		$hidden = db_fetch_cell("SELECT value FROM settings_user WHERE user_id = 1 AND name = 'hide_disabled'");

		db_execute("REPLACE INTO settings_user (user_id, name, value) VALUES (1, 'hide_disabled', 'on')");

		try {
			$enabled = rest_api_e2e('/sites/' . $site['id'] . '/devices/' . $device['id'] . ':enable', [], 'POST');
		} finally {
			if ($hidden === false || $hidden === null) {
				db_execute("DELETE FROM settings_user WHERE user_id = 1 AND name = 'hide_disabled'");
			} else {
				db_execute_prepared("REPLACE INTO settings_user (user_id, name, value) VALUES (1, 'hide_disabled', ?)", [$hidden]);
			}
		}

		expect($enabled['status'])->toBe(200);
		expect($enabled['json']['disabled'])->toBeFalse();

		rest_api_e2e('/devices/' . $device['id'] . '?force=true', [], 'DELETE');
		rest_api_e2e('/sites/' . $site['id'], [], 'DELETE');
	});

	it('puts a site on a tree without a title and keeps the tree in order after changes', function () {
		$tree = rest_api_e2e('/trees', [], 'POST', ['displayName' => 'e2e order', 'sortType' => 1])['json'];
		$site = rest_api_e2e('/sites', [], 'POST', ['displayName' => 'e2e tree site'])['json'];
		$item = rest_api_e2e('/trees/' . $tree['id'] . '/items', [], 'POST', ['siteId' => $site['id']]);

		expect($item['status'])->toBe(200);
		expect($item['json'])->toMatchArray(['type' => 'site', 'title' => 'e2e tree site']);

		$b = rest_api_e2e('/trees/' . $tree['id'] . '/items', [], 'POST', ['title' => 'b'])['json'];
		$a = rest_api_e2e('/trees/' . $tree['id'] . '/items', [], 'POST', ['title' => 'a'])['json'];

		$titles = function () use ($tree): array {
			$list = rest_api_e2e('/trees/' . $tree['id'] . '/items?filter=' . rawurlencode('type = "branch"') . '&orderBy=position')['json'];

			return array_column($list['treeItems'], 'title');
		};

		// a manual order the tree keeps until it is told to sort
		db_execute_prepared('UPDATE graph_tree_items SET position = ? WHERE id = ?', [1, $b['id']]);
		db_execute_prepared('UPDATE graph_tree_items SET position = ? WHERE id = ?', [2, $a['id']]);

		expect($titles())->toBe(['b', 'a']);
		expect(rest_api_e2e('/trees/' . $tree['id'], [], 'PATCH', ['sortType' => 2])['status'])->toBe(200);
		expect($titles())->toBe(['a', 'b']);

		// renaming a branch moves it among its sorted siblings
		expect(rest_api_e2e('/treeItems/' . $a['id'], [], 'PATCH', ['title' => 'c'])['status'])->toBe(200);
		expect($titles())->toBe(['b', 'c']);

		// a branch told to order its children manually is sorted no more; back to inherit, it is
		$x = rest_api_e2e('/trees/' . $tree['id'] . '/items', [], 'POST', ['parentId' => $b['id'], 'title' => 'y'])['json'];
		$y = rest_api_e2e('/trees/' . $tree['id'] . '/items', [], 'POST', ['parentId' => $b['id'], 'title' => 'x'])['json'];

		$children = function () use ($tree, $b): array {
			$list = rest_api_e2e('/trees/' . $tree['id'] . '/items?filter=' . rawurlencode('parentId = ' . $b['id']) . '&orderBy=position')['json'];

			return array_column($list['treeItems'], 'title');
		};

		expect($children())->toBe(['x', 'y']);
		expect(rest_api_e2e('/treeItems/' . $b['id'], [], 'PATCH', ['sortChildrenType' => 1])['status'])->toBe(200);

		db_execute_prepared('UPDATE graph_tree_items SET position = ? WHERE id = ?', [1, $x['id']]);
		db_execute_prepared('UPDATE graph_tree_items SET position = ? WHERE id = ?', [2, $y['id']]);

		expect($children())->toBe(['y', 'x']);
		expect(rest_api_e2e('/treeItems/' . $b['id'], [], 'PATCH', ['sortChildrenType' => 0])['status'])->toBe(200);
		expect($children())->toBe(['x', 'y']);

		// an unpublished tree can still be changed, published again and deleted
		$hidden = rest_api_e2e('/trees/' . $tree['id'], [], 'PATCH', ['enabled' => false]);

		expect([$hidden['status'], $hidden['json']['enabled'] ?? null])->toBe([200, false]);
		expect(rest_api_e2e('/trees/' . $tree['id'] . '/items', [], 'POST', ['title' => 'while hidden'])['status'])->toBe(200);
		expect(rest_api_e2e('/trees/' . $tree['id'], [], 'PATCH', ['enabled' => true])['json']['enabled'] ?? null)->toBeTrue();
		expect(rest_api_e2e('/trees/' . $tree['id'], [], 'PATCH', ['enabled' => false])['status'])->toBe(200);

		expect(rest_api_e2e('/trees/' . $tree['id'], [], 'DELETE')['status'])->toBe(200);
		rest_api_e2e('/sites/' . $site['id'], [], 'DELETE');
	});

	it('deletes a site as Cacti does: off its trees and off its devices', function () {
		$tree   = rest_api_e2e('/trees', [], 'POST', ['displayName' => 'e2e site delete'])['json'];
		$site   = rest_api_e2e('/sites', [], 'POST', ['displayName' => 'e2e gone'])['json'];
		$item   = rest_api_e2e('/trees/' . $tree['id'] . '/items', [], 'POST', ['siteId' => $site['id']])['json'];
		$device = rest_api_e2e('/devices', [], 'POST', ['description' => 'e2e site device', 'hostname' => '192.0.2.197', 'siteId' => $site['id'], 'availabilityMethod' => 0])['json'];

		expect(rest_api_e2e('/sites/' . $site['id'], [], 'DELETE')['status'])->toBe(200);
		expect(rest_api_e2e('/treeItems/' . $item['id'])['status'])->toBe(404);
		expect(rest_api_e2e('/devices/' . $device['id'])['json']['siteId'])->toBe(0);

		rest_api_e2e('/devices/' . $device['id'] . '?force=true', [], 'DELETE');
		rest_api_e2e('/trees/' . $tree['id'], [], 'DELETE');
	});

	it('keeps a device\'s etag while the poller updates the device', function () {
		$device = rest_api_e2e('/devices', [], 'POST', ['description' => 'e2e etag', 'hostname' => '192.0.2.198', 'availabilityMethod' => 0])['json'];

		db_execute_prepared('UPDATE host
			SET status = 3, availability = 50, cur_time = cur_time + 7, total_polls = total_polls + 1, polling_time = 0.5
			WHERE id = ?',
			[$device['id']]);

		$read = rest_api_e2e('/devices/' . $device['id']);

		expect($read['json']['etag'])->toBe($device['etag']);
		expect(rest_api_e2e('/devices/' . $device['id'], ['If-Match' => '"' . $device['etag'] . '"'], 'PATCH', ['location' => 'rack 1'])['status'])->toBe(200);

		rest_api_e2e('/devices/' . $device['id'] . '?force=true', [], 'DELETE');
	});

	it('refuses changes without REST API Edit or while writes are disabled, and still serves reads', function () {
		set_config_option('rest_api_writes_enabled', '');

		$disabled = rest_api_e2e('/sites', [], 'POST', ['displayName' => 'x']);

		set_config_option('rest_api_writes_enabled', 'on');

		expect([$disabled['status'], rest_api_e2e_reason($disabled)])->toBe([403, 'API_WRITES_DISABLED']);

		$realm = rest_api_realm_id('rest_api_edit.php');

		db_execute_prepared('DELETE FROM user_auth_realm WHERE user_id = 1 AND realm_id = ?', [$realm]);

		$denied = rest_api_e2e('/sites', [], 'POST', ['displayName' => 'x']);
		$read   = rest_api_e2e('/sites');

		db_execute_prepared('INSERT INTO user_auth_realm (realm_id, user_id) VALUES (?, 1)', [$realm]);

		expect([$denied['status'], $denied['json']['error']['status'], rest_api_e2e_reason($denied)])->toBe([403, 'PERMISSION_DENIED', 'API_EDIT_REALM_MISSING']);
		expect($read['status'])->toBe(200);
	});
});

describe('HTTP: batches', function () {
	it('makes, reads, changes and deletes several objects, each with its own result', function () {
		$made = rest_api_e2e('/sites:batchCreate', [], 'POST', ['requests' => [
			['site' => ['displayName' => 'e2e batch A']],
			['site' => ['displayName' => 'e2e batch bad', 'latitude' => 'north']],
			['site' => ['displayName' => 'e2e batch B']],
		]]);

		expect($made['status'])->toBe(200);
		expect([$made['json']['successCount'], $made['json']['failureCount']])->toBe([2, 1]);
		expect(array_column($made['json']['results'], 'status'))->toBe([200, 400, 200]);
		expect($made['json']['results'][1]['error']['status'])->toBe('INVALID_ARGUMENT');

		$a = $made['json']['results'][0]['site'];
		$b = $made['json']['results'][2]['site'];

		$read = rest_api_e2e('/sites:batchGet?ids=' . $b['id'] . ',' . $a['id']);

		expect(array_column($read['json']['sites'], 'id'))->toBe([$b['id'], $a['id']]);
		expect($read['json']['sites'][1]['etag'])->toBe($a['etag']);
		expect(rest_api_e2e('/sites:batchGet?readMask=displayName&ids=' . $a['id'])['json']['sites'][0])->not->toHaveKey('timezone');
		expect(rest_api_e2e('/sites:batchGet?ids=' . $a['id'] . ',99999999')['status'])->toBe(404);

		$c = rest_api_e2e('/sites', [], 'POST', ['displayName' => 'e2e batch C'])['json'];

		$changed = rest_api_e2e('/sites:batchUpdate', [], 'POST', ['requests' => [
			['site' => ['name' => $a['name'], 'city' => 'Oslo', 'etag' => $a['etag']]],
			['site' => ['name' => $c['name'], 'city' => 'Rome', 'etag' => $a['etag']]],
			['site' => ['name' => $b['name'], 'city' => 'Lima', 'displayName' => 'not changed'], 'updateMask' => 'city'],
		]]);

		expect(array_column($changed['json']['results'], 'status'))->toBe([200, 409, 200]);
		expect($changed['json']['results'][0]['site']['city'])->toBe('Oslo');
		expect($changed['json']['results'][2]['site'])->toMatchArray(['city' => 'Lima', 'displayName' => 'e2e batch B']);

		$gone = rest_api_e2e('/sites:batchDelete', [], 'POST', ['requests' => [['name' => $a['name']], ['name' => 'sites/99999999'], ['name' => $b['name']], ['name' => $c['name']]]]);

		expect(array_column($gone['json']['results'], 'status'))->toBe([200, 404, 200, 200]);
		expect(rest_api_e2e('/sites/' . $b['id'])['status'])->toBe(404);
	});

	it('repeats its first answer for a retry instead of making the changes again', function () {
		$name  = 'e2e batch retry ' . bin2hex(random_bytes(4));
		$body  = ['requestId' => 'e2e-' . bin2hex(random_bytes(8)), 'requests' => [['site' => ['displayName' => $name]], ['site' => ['displayName' => '']]]];
		$first = rest_api_e2e('/sites:batchCreate', [], 'POST', $body);
		$again = rest_api_e2e('/sites:batchCreate', [], 'POST', $body);

		expect($first['status'])->toBe(200);
		expect($first['json']['failureCount'])->toBe(1);
		expect($again['headers']['idempotent-replayed'] ?? '')->toBe('true');
		expect($again['json'])->toBe($first['json']);
		expect((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM sites WHERE name = ?', [$name]))->toBe(1);

		rest_api_e2e('/sites/' . $first['json']['results'][0]['site']['id'], [], 'DELETE');

		// the object is gone, so its answer is cut down to what a Create may always return
		$later = rest_api_e2e('/sites:batchCreate', [], 'POST', $body);

		expect(array_keys($later['json']['results'][0]['site']))->toEqualCanonicalizing(['id', 'name']);
	});

	it('refuses a batch that names an object twice, before changing anything', function () {
		$site  = rest_api_e2e('/sites', [], 'POST', ['displayName' => 'e2e batch twice', 'city' => 'Oslo'])['json'];
		$twice = rest_api_e2e('/sites:batchUpdate', [], 'POST', ['requests' => [['site' => ['name' => $site['name'], 'city' => 'A']], ['site' => ['name' => 'sites/0' . $site['id'], 'city' => 'B']]]]);
		$gone  = rest_api_e2e('/sites:batchDelete', [], 'POST', ['requests' => [['name' => $site['name']], ['name' => $site['name']]]]);

		expect([$twice['status'], $gone['status'], rest_api_e2e_reason($gone)])->toBe([400, 400, 'DUPLICATE_ITEM']);
		expect(rest_api_e2e('/sites/' . $site['id'])['json']['city'])->toBe('Oslo');

		// nothing is left locked
		$start = microtime(true);

		expect(rest_api_e2e('/sites:batchDelete', [], 'POST', ['requests' => [['name' => $site['name']]]])['json']['successCount'])->toBe(1);
		expect(microtime(true) - $start)->toBeLessThan(4.0);
	});

	it('keeps to a rate limit smaller than the batch', function () {
		$limits = db_fetch_row('SELECT rpm, burst FROM rest_api_user_limits WHERE user_id = 1');

		db_execute('UPDATE rest_api_user_limits SET rpm = 60, burst = 10 WHERE user_id = 1');

		try {
			$item    = ['site' => ['displayName' => 'e2e batch limit', 'latitude' => 'north']];
			$refused = rest_api_e2e('/sites:batchCreate', [], 'POST', ['requests' => [$item, $item, $item]]);
		} finally {
			db_execute_prepared('UPDATE rest_api_user_limits SET rpm = ?, burst = ? WHERE user_id = 1', [$limits['rpm'], $limits['burst']]);
			db_execute("DELETE FROM rest_api_buckets WHERE scope = 'user:1'");
		}

		expect([$refused['status'], rest_api_e2e_reason($refused)])->toBe([400, 'BATCH_TOO_LARGE']);
		expect($refused['json']['error']['details'][0]['metadata']['limit'])->toBe('2');
	});

	it('does not repeat an unknown name in the answer it stores', function () {
		$secret = 'pasted' . bin2hex(random_bytes(6));
		$made   = rest_api_e2e('/sites:batchCreate', [], 'POST', ['requests' => [['site' => ['displayName' => 'e2e batch names']], ['site' => ['displayName' => 'x', $secret => 1]], [$secret => 1]]]);

		expect(array_column($made['json']['results'], 'status'))->toBe([200, 400, 400]);
		expect($made['body'])->not->toContain($secret)->toContain('displayName');

		rest_api_e2e('/' . $made['json']['results'][0]['site']['name'], [], 'DELETE');
	});

	it('exports several graphs over one window', function () {
		$ids = array_column(rest_api_e2e('/graphs?pageSize=2&orderBy=id%20desc')['json']['graphs'], 'id');
		$all = rest_api_e2e('/graphs:batchExport?start=-1h&end=now&ids=' . implode(',', $ids));

		expect($all['status'])->toBe(200);
		expect(array_column($all['json']['results'], 'graph'))->toBe(array_map(function (int $id): string {
			return 'graphs/' . $id;
		}, $ids));

		foreach ($all['json']['results'] as $i => $result) {
			$one = rest_api_e2e('/graphs/' . $ids[$i] . ':export?start=-1h&end=now');

			expect($result['status'])->toBe($one['status']);
			expect(array_keys($result['export'] ?? $result['error']))->toBe(array_keys($one['json']['error'] ?? $one['json']));
		}

		expect(rest_api_e2e('/graphs:batchExport?ids=99999999')['status'])->toBe(404);
		expect(rest_api_e2e('/graphs:batchExport?format=csv&ids=' . $ids[0])['status'])->toBe(400);
	});
});

describe('the key limit', function () {
	it('counts live keys the same way for new and renewed keys, and never revives an expired one', function () {
		$user  = 990001;
		$limit = read_config_option('rest_api_key_max_per_user', true);
		$left  = function (int $id): bool {
			return is_array(rest_api_key_rotate($id, 990001));
		};

		try {
			set_config_option('rest_api_key_max_per_user', '2');

			$a = rest_api_key_create($user, 'limit a', 30, '*', '', $user)['id'];
			$b = rest_api_key_create($user, 'limit b', 30, '*', '', $user)['id'];
			$c = rest_api_key_create($user, 'limit c', 30, '*', '', $user)['id'];

			db_execute_prepared('UPDATE rest_api_keys SET expires = NOW() - INTERVAL 1 DAY WHERE id = ?', [$c]);

			$full    = rest_api_key_limit_reached($user);
			$expired = $left($c);
			$live    = $left($a);
			$after   = rest_api_key_limit_reached($user);

			set_config_option('rest_api_key_max_per_user', '1');

			$lowered = $left($b);

			set_config_option('rest_api_key_max_per_user', '0');

			$stopped = $left($b);

			expect([$full, $expired, $live, $after, $lowered, $stopped])->toBe([true, false, true, true, false, false]);
			expect(rest_api_key_limit_reached(990002))->toBeTrue();
		} finally {
			set_config_option('rest_api_key_max_per_user', (string) $limit);
			db_execute_prepared('DELETE FROM rest_api_keys WHERE user_id = ?', [$user]);
		}
	});

	it('counts a renewed key again once its replacement is revoked', function () {
		$user  = 990003;
		$limit = read_config_option('rest_api_key_max_per_user', true);

		try {
			set_config_option('rest_api_key_max_per_user', '1');

			$old = rest_api_key_create($user, 'chain', 30, '*', '', $user)['id'];
			$new = rest_api_key_rotate($old, $user);

			$free = rest_api_key_limit_reached($user, $new['id']);

			rest_api_key_revoke($new['id'], $user);

			expect([$free, rest_api_key_limit_reached($user)])->toBe([false, true]);
		} finally {
			set_config_option('rest_api_key_max_per_user', (string) $limit);
			db_execute_prepared('DELETE FROM rest_api_keys WHERE user_id = ?', [$user]);
		}
	});

	it('holds for keys created at the same moment', function () {
		$limit = read_config_option('rest_api_key_max_per_user', true);
		$count = function (): int {
			return (int) db_fetch_cell("SELECT COUNT(*) FROM rest_api_keys WHERE user_id = 1 AND revoked = '' AND rotated_to = 0 AND (expires IS NULL OR expires > NOW())");
		};

		$before = $count();
		$multi  = curl_multi_init();
		$calls  = [];

		set_config_option('rest_api_key_max_per_user', (string) ($before + 1));

		try {
			for ($i = 0; $i < 8; $i++) {
				$call = curl_init(getenv('REST_API_E2E_BASE') . '/keys');

				curl_setopt_array($call, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => '{"displayName":"e2e at once"}', CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $GLOBALS['rest_api_e2e_key'], 'Content-Type: application/json']]);
				curl_multi_add_handle($multi, $call);

				$calls[] = $call;
			}

			do {
				curl_multi_exec($multi, $running);
				curl_multi_select($multi, 0.2);
			} while ($running > 0);

			$made = $count() - $before;
		} finally {
			set_config_option('rest_api_key_max_per_user', (string) $limit);
			db_execute("DELETE FROM rest_api_keys WHERE user_id = 1 AND name = 'e2e at once'");
		}

		expect($made)->toBe(1);
	});
});

describe('HTTP: inventory and monitoring', function () {
	it('previews a change without storing it or consuming a retry key', function () {
		$headers = ['Idempotency-Key' => 'preview-' . bin2hex(random_bytes(8))];
		$input = ['displayName' => 'e2e preview', 'city' => 'Toronto'];
		$preview = rest_api_e2e('/sites?validateOnly=true', $headers, 'POST', $input);
		expect($preview['json']['validateOnly'])->toBeTrue();
		expect((int) db_fetch_cell("SELECT COUNT(*) FROM sites WHERE name = 'e2e preview'"))->toBe(0);
		$created = rest_api_e2e('/sites', $headers, 'POST', $input)['json'];
		$path = '/' . $created['name'];

		try {
			$change = ['city' => 'Montreal'];
			$preview = rest_api_e2e($path . '?validateOnly=true', [], 'PATCH', $change);
			expect($preview['json']['changes'])->toBe([['field' => 'city', 'before' => 'Toronto', 'after' => 'Montreal']]);
			expect(rest_api_e2e($path . '?validateOnly=true', ['If-Match' => '"old"'], 'PATCH', $change)['status'])->toBe(412);
			expect(rest_api_e2e($path . '?validateOnly=maybe', [], 'PATCH', $change)['status'])->toBe(400);
			expect(rest_api_e2e($path . '?validateOnly=true', [], 'DELETE')['status'])->toBe(400);
			expect(rest_api_e2e($path)['json']['city'])->toBe('Toronto');
		} finally {
			rest_api_e2e($path, [], 'DELETE');
		}
	});

	it('redacts write-only fields and checks device references during validation', function () {
		$input = ['description' => 'Preview', 'hostname' => '192.0.2.90', 'snmpCommunity' => 'example-private-value'];
		$response = rest_api_e2e('/devices?validateOnly=true', [], 'POST', $input);
		expect($response['status'])->toBe(200);
		expect($response['body'])->not->toContain($input['snmpCommunity']);
		expect($response['json']['changes'])->toContain(['field' => 'snmpCommunity', 'redacted' => true]);
		expect(rest_api_e2e('/devices?validateOnly=true', [], 'POST', $input + ['siteId' => 9999999])['status'])->toBe(400);
		$invalid = $input + ['snmpVersion' => 3, 'snmpAuthProtocol' => 'SHA', 'snmpPassword' => 'short'];
		expect(rest_api_e2e('/devices?validateOnly=true', [], 'POST', $invalid)['status'])->toBe(400);
		expect(rest_api_e2e('/devices/1?validateOnly=true', [], 'PATCH', $invalid)['status'])->toBe(400);
	});

	it('synchronizes only new, changed and removed sites', function () {
		$site = rest_api_e2e('/sites', [], 'POST', ['displayName' => 'sync site'])['json'];
		$id = $site['id'];
		$sync = fn ($known) => rest_api_e2e('/sites:sync', [], 'POST', ['afterId' => $id - 1, 'known' => $known])['json'];
		$path = '/' . $site['name'];

		try {
			$first = $sync([])['changes'][0];
			expect($first['resource']['name'])->toBe($site['name']);
			$known = [$id => $first['fingerprint']];
			expect($sync($known)['changes'])->toBe([]);
			rest_api_e2e($path, [], 'PATCH', ['city' => 'Vienna']);
			expect($sync($known)['changes'][0]['resource']['city'])->toBe('Vienna');
		} finally {
			rest_api_e2e($path, [], 'DELETE');
		}

		expect($sync($known)['removed'])->toBe([$site['name']]);
		expect(rest_api_e2e('/devices:sync', [], 'POST', [])['status'])->toBe(200);
		expect(rest_api_e2e('/devices:sync', [], 'POST', ['known' => [1 => 'bad']])['status'])->toBe(400);
	});

	it('serves authenticated Prometheus gauges and only exposed monitoring operations', function () {
		$response = rest_api_e2e('/metrics');
		expect($response['status'])->toBe(200);
		expect($response['headers']['content-type'])->toContain('text/plain; version=0.0.4');
		expect($response['body'])->toContain('# TYPE cacti_devices gauge', 'cacti_devices{state="up"} ', 'cacti_poll_errors ');
		$paths = rest_api_e2e('/openapi.json')['json']['paths'];
		if (!isset($paths['/events'])) {
			expect(rest_api_e2e('/events')['status'])->toBe(404);

			return;
		}
		foreach (['/events', '/devices/1:diagnose', '/pollers/1/statistics', '/topology', '/interfaces', '/diagnostics/coverage'] as $url) {
			expect(rest_api_e2e($url)['status'])->toBe(200, $url);
		}
		expect(rest_api_e2e('/events?limit=0')['status'])->toBe(400);
		expect(rest_api_e2e('/devices/1:diagnose?name=devices/2')['status'])->toBe(400);
	});
});
