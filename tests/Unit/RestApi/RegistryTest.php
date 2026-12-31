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

beforeEach(function (): void {
	rest_api_test_reset();
});

function rest_api_test_plugin_resource(array $overrides = []) : array {
	return array_replace_recursive([
		'realm'  => 'example.php',
		'from'   => 'example_items AS i LEFT JOIN host AS h ON h.id = i.host_id',
		'id'     => 'i.id',
		'acl'    => ['device' => 'i.host_id'],
		'fields' => [
			'id'      => ['sql' => 'i.id', 'type' => 'int'],
			'name'    => ['sql' => 'i.name', 'type' => 'string'],
			'host_id' => ['sql' => 'i.host_id', 'type' => 'int'],
		],
	], $overrides);
}

describe('plugin resource validation', function () {
	beforeEach(function () {
		// plugin_db_changes says the plugin owns example_items; unknown realm files do not resolve
		$GLOBALS['rest_api_test_db']['cell'] = function ($sql) {
			return strpos($sql, 'plugin_realms') !== false ? false : 1;
		};
	});

	it('accepts a well formed resource', function () {
		expect(rest_api_validate_plugin_resource('example', 'items', rest_api_test_plugin_resource()))->toBe([]);
	});

	it('rejects sensitive field names and columns', function (array $field) {
		$res    = rest_api_test_plugin_resource(['fields' => $field]);
		$errors = rest_api_validate_plugin_resource('example', 'items', $res);

		expect(implode(' ', $errors))->toContain('sensitive');
	})->with([
		'password column'  => [['password' => ['sql' => 'i.password', 'type' => 'string']]],
		'aliased secret'   => [['label' => ['sql' => 'i.api_token', 'type' => 'string']]],
		'snmp community'   => [['community' => ['sql' => 'h.snmp_community', 'type' => 'string']]],
		'nut username'     => [['owner' => ['sql' => 'i.nut_username', 'type' => 'string']]],
	]);

	it('rejects SQL that could reach other data', function (array $overrides, string $expected) {
		$errors = rest_api_validate_plugin_resource('example', 'items', rest_api_test_plugin_resource($overrides));

		expect(implode(' ', $errors))->toContain($expected);
	})->with([
		'subquery in from'     => [['from' => 'example_items AS i WHERE i.id IN (SELECT id FROM user_auth)'], 'from contains a forbidden token'],
		'comment in field'     => [['fields' => ['name' => ['sql' => 'i.name -- x', 'type' => 'string']]], 'forbidden token'],
		'union in where'       => [['where' => '1 = 1 UNION SELECT 1'], 'where contains a forbidden token'],
		'comma join'           => [['from' => 'example_items AS i, user_auth AS u'], 'forbidden token'],
		'bad id reference'     => [['id' => 'i.id + 1'], 'id must be a plain column reference'],
		'bad acl reference'    => [['acl' => ['device' => '1 OR 1=1']], 'acl.device must be a plain column reference'],
		'unknown operator'     => [['fields' => ['name' => ['sql' => 'i.name', 'type' => 'string', 'ops' => ['regexp']]]], 'unknown operator'],
		'unknown realm'        => [['realm' => 'nope.php'], 'is not a registered realm file'],
	]);

	it('rejects tables the plugin does not own', function () {
		$GLOBALS['rest_api_test_db']['cell'] = fn () => 0;

		$errors = rest_api_validate_plugin_resource('example', 'items', rest_api_test_plugin_resource());

		expect(implode(' ', $errors))->toContain('table "example_items" is not owned by plugin example');
	});

	it('requires an existing handler function when no SQL is given', function () {
		$res = ['realm' => 'example.php', 'handler' => 'no_such_function_anywhere', 'fields' => ['id' => ['type' => 'int']]];

		expect(implode(' ', rest_api_validate_plugin_resource('example', 'summary', $res)))->toContain('handler must be the name of an existing function');
	});

	it('changes the fingerprint when security relevant parts change', function () {
		$a = rest_api_resource_fingerprint(rest_api_test_plugin_resource());
		$b = rest_api_resource_fingerprint(rest_api_test_plugin_resource(['fields' => ['name' => ['sql' => 'UPPER(i.name)']]]));
		$c = rest_api_resource_fingerprint(rest_api_test_plugin_resource(['description' => 'cosmetic']));

		expect($a)->not->toBe($b)->toBe($c);
	});
});

describe('core resources', function () {
	it('never publish a field matching the sensitive pattern', function () {
		foreach (rest_api_core_resources() as $name => $res) {
			foreach ($res['fields'] as $field => $def) {
				expect(preg_match(REST_API_DENY_PATTERN, $field . ' ' . $def['sql']))->toBe(0, "$name.$field");
			}
		}
	});

	it('publishes no core or built-in field whose protobuf or JSON name matches the sensitive pattern', function () {
		$definitions = ['core' => rest_api_core_resources()];

		foreach (glob(dirname(__DIR__, 3) . '/api/include/rest/plugins/*.php') ?: [] as $file) {
			$plugin = basename($file, '.php');

			require_once($file);

			if ($plugin !== 'index' && function_exists('rest_api_builtin_' . $plugin)) {
				$definitions[$plugin] = (array) (call_user_func('rest_api_builtin_' . $plugin)['resources'] ?? []);
			}
		}

		expect(count($definitions))->toBeGreaterThan(20);

		foreach ($definitions as $plugin => $resources) {
			foreach ($resources as $name => $res) {
				foreach (array_keys((array) ($res['fields'] ?? [])) as $field) {
					expect(preg_match(REST_API_DENY_PATTERN, $field . ' ' . rest_api_json_name((string) $field)))->toBe(0, "$plugin.$name.$field");
				}
			}
		}
	});

	it('names every collection and child in lowerCamelCase (AIP-122)', function () {
		foreach (rest_api_core_resources() as $name => $res) {
			expect($name)->toMatch('/^[a-z][a-zA-Z0-9]*$/');

			foreach ($res['children'] ?? [] as $child => $rel) {
				expect([$child, $rel['resource']])->each->toMatch('/^[a-z][a-zA-Z0-9]*$/');
			}

			foreach ($res['fields'] as $def) {
				if (isset($def['link'])) {
					expect(rest_api_core_resources())->toHaveKey($def['link']);
				}
			}
		}
	});

	it('lists plugins by directory and keeps every caller to its own keys', function () {
		$core = rest_api_core_resources();

		expect($core['plugins'])->toMatchArray(['realm' => ['plugins.php'], 'id' => 'pc.directory']);
		expect(preg_match($core['plugins']['id_pattern'], 'thold'))->toBe(1);
		expect(preg_match($core['plugins']['id_pattern'], '../x'))->toBe(0);

		expect($core['keys']['acl_callback'])->toBe('rest_api_acl_own_keys');
		expect(rest_api_acl_own_keys(7))->toBe('k.user_id = 7');
		expect(array_keys($core['keys']['fields']))->not->toContain('secret_hash');

		[$where] = rest_api_build_where(rest_api_normalize_resource($core['keys']), [], ['filter' => null], 7);

		expect($where)->toContain('(k.user_id = 7)');
	});

	it('uses the reminder setting for an expiring key, as the key pages do', function () {
		$GLOBALS['rest_api_test_settings']['rest_api_key_reminder_days'] = '30';

		expect(rest_api_core_resources()['keys']['fields']['status']['sql'])->toContain('INTERVAL 30 DAY');
	});
});

describe('response scrubbing', function () {
	it('removes sensitive members at any depth and keeps links', function () {
		$data = rest_api_scrub([
			'data' => [
				['id' => 1, 'snmp_password' => 'x', '_links' => ['self' => '/a']],
				['id' => 2, 'nested' => ['dbpass' => 'y', 'ok' => true]],
			],
		]);

		expect($data)->toBe([
			'data' => [
				['id' => 1, '_links' => ['self' => '/a']],
				['id' => 2, 'nested' => ['ok' => true]],
			],
		]);

		expect(rest_api_scrub(['devices' => [], 'next_page_token' => 'abc', 'token' => 'x', 'properties' => ['next_page_token' => ['type' => 'string']]]))
			->toBe(['devices' => [], 'next_page_token' => 'abc', 'properties' => ['next_page_token' => ['type' => 'string']]]);
	});
});

describe('AIP resource normalization', function () {
	it('publishes a name column as display_name and keeps the handler key as its source', function () {
		$res = rest_api_normalize_resource([
			'name'           => 'x',
			'fields'         => ['id' => ['type' => 'int'], 'name' => ['sql' => 't.name', 'search' => true], 'kind' => []],
			'default_fields' => ['id', 'name'],
			'default_sort'   => '-name,kind',
			'links'          => ['image' => 'x/{id}/image'],
		]);

		expect(array_keys($res['fields']))->toBe(['id', 'display_name', 'kind']);
		expect($res['fields']['display_name'])->toMatchArray(['sql' => 't.name', 'source' => 'name', 'search' => true]);
		expect($res['default_fields'])->toBe(['id', 'display_name']);
		expect($res['default_sort'])->toBe('display_name desc, kind');
		expect($res)->not->toHaveKey('links');
		expect(rest_api_normalize_resource($res)['fields'])->toBe($res['fields']);
	});

	it('drops a name column when display_name is already defined', function () {
		$res = rest_api_normalize_resource(['name' => 'x', 'fields' => ['name' => [], 'display_name' => ['sql' => 'a']]]);

		expect(array_keys($res['fields']))->toBe(['display_name']);
		expect($res['fields']['display_name']['sql'])->toBe('a');
		expect($res['default_fields'])->toBe(['display_name']);
	});

	it('converts kebab-case children and links of older plugin definitions to camelCase', function () {
		$res = rest_api_normalize_resource([
			'name'     => 'wirelessAps',
			'fields'   => ['id' => ['type' => 'int'], 'host_id' => ['type' => 'int', 'link' => 'device-templates']],
			'children' => ['health-sensors' => ['resource' => 'health-sensors', 'field' => 'host_id']],
		]);

		expect($res['children'])->toBe(['healthSensors' => ['resource' => 'healthSensors', 'field' => 'host_id']]);
		expect($res['fields']['host_id']['link'])->toBe('deviceTemplates');
		expect($res['title'])->toBe('Wireless Aps');
	});

	it('requires lowerCamelCase plugin collection names', function () {
		$GLOBALS['rest_api_test_db']['cell'] = function ($sql) {
			return strpos($sql, 'plugin_realms') !== false ? false : 1;
		};

		expect(rest_api_validate_plugin_resource('example', 'healthSensors', rest_api_test_plugin_resource()))->toBe([]);
		expect(implode(' ', rest_api_validate_plugin_resource('example', 'health-sensors', rest_api_test_plugin_resource())))->toContain('lowerCamelCase');
	});

	it('converts default sorts to order_by syntax', function (string $sort, string $order_by) {
		expect(rest_api_order_by_normalize($sort))->toBe($order_by);
	})->with([
		['', 'id'],
		['-time', 'time desc'],
		['+host, -time', 'host, time desc'],
		['time desc, host', 'time desc, host'],
		['name desc', 'display_name desc'],
		['tree_id,parent_id,position', 'tree_id, parent_id, position'],
	]);
});

describe('loose value helpers', function () {
	it('converts scalars the way a cast does', function () {
		expect(rest_api_int('42'))->toBe(42)
			->and(rest_api_int(null))->toBe(0)
			->and(rest_api_int(true))->toBe(1)
			->and(rest_api_float('2.5'))->toBe(2.5)
			->and(rest_api_float(null))->toBe(0.0)
			->and(rest_api_str(12))->toBe('12')
			->and(rest_api_str(null))->toBe('')
			->and(rest_api_str(false))->toBe('');
	});

	it('treats arrays like an int cast and objects as empty', function () {
		expect(rest_api_int([]))->toBe(0)
			->and(rest_api_int([0]))->toBe(1)
			->and(rest_api_int(new stdClass()))->toBe(0)
			->and(rest_api_float([1]))->toBe(0.0)
			->and(rest_api_str(['a']))->toBe('')
			->and(rest_api_str(new stdClass()))->toBe('');
	});

	it('turns a definition entry into a list of strings', function () {
		expect(rest_api_str_list('host.php'))->toBe(['host.php'])
			->and(rest_api_str_list(['a' => 'x', 'b' => 3, 'c' => null]))->toBe(['a' => 'x', 'b' => '3', 'c' => ''])
			->and(rest_api_str_list(null))->toBe([]);
	});
});

describe('loosely typed input', function () {
	beforeEach(function (): void {
		rest_api_test_reset();
	});

	it('uses the Cacti database for an unknown connection name', function () {
		expect(rest_api_resource_connection(['connection' => 'nope']))->toBeFalse();
	});

	it('rejects a built-in resource whose permission column is missing', function () {
		$res = ['from' => 't AS t', 'id' => 't.id', 'acl' => ['device' => 't.host_id'], 'fields' => ['id' => ['sql' => 't.id']]];

		expect(rest_api_builtin_fit($res, ['t' => ['id' => true]])[1])->toContain('permissions');
	});

	it('names a field whose key is not a string', function () {
		$res              = rest_api_test_plugin_resource();
		$res['fields'][0] = ['sql' => 'h.id', 'type' => 'int'];

		expect(implode(' ', rest_api_validate_plugin_resource('example', 'items', $res)))->toContain('field name "0" is invalid');
	});

	it('only counts a repeat use from the same address within 10 seconds', function () {
		rest_api_key_touch(['id' => 5, 'last_used' => date('Y-m-d H:i:s'), 'last_ip' => '192.0.2.1'], '192.0.2.1', '/v1/devices');

		expect(end($GLOBALS['rest_api_test_sql'])[0])->not->toContain('last_used');
	});

	it('takes Cacti\'s word for whether the request is secure, so an untrusted proxy header does not count', function () {
		$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';

		try {
			$GLOBALS['rest_api_test_https'] = false;

			expect(rest_api_request_is_https())->toBeFalse();

			$GLOBALS['rest_api_test_https'] = true;

			expect(rest_api_request_is_https())->toBeTrue();
		} finally {
			unset($_SERVER['HTTP_X_FORWARDED_PROTO'], $GLOBALS['rest_api_test_https']);
		}
	});


	it('formats a datetime column given as text', function () {
		expect(rest_api_format_row(['t' => '2026-01-02 03:04:05'], ['t' => ['type' => 'datetime']], ['t']))->toBe(['t' => date('c', (int) strtotime('2026-01-02 03:04:05'))]);
	});

	it('orders by every column of a composite key once', function () {
		$seen = '';

		$GLOBALS['rest_api_test_db']['assoc'] = function (string $sql) use (&$seen): array {
			$seen = $sql;

			return [];
		};
		$GLOBALS['rest_api_test_db']['cell'] = '0';

		$res        = rest_api_resource('devices');
		$res['key'] = ['h.id', 'h.hostname'];

		rest_api_run_query($res, 1, []);

		expect($seen)->toContain('h.id ASC, h.hostname ASC')
			->and(substr_count($seen, 'h.id ASC'))->toBe(1);
	});

	it('reads a numeric rra_id', function () {
		expect(rest_api_graph_window(['start' => '1800000000', 'end' => '1800003600', 'rra_id' => '3'], 1, [])[2])->toBe(3);
	});

	it('offers a scope per plugin, labelled with its tag', function () {
		expect(rest_api_scope_choices(1))->toHaveKey('plugin:backup');
	});

});

describe('operations and changes', function () {
	it('shows REST API administrators every operation and others their own', function () {
		expect(rest_api_acl_own_operations(601))->toBe('1 = 1');

		$GLOBALS['rest_api_test_denied_realms'] = [rest_api_realm_id('rest_api_admin.php') ?? 0];

		expect(rest_api_acl_own_operations(602))->toBe('o.user_id = 602');
	});

	it('returns operations as google.longrunning.Operation, reading every field', function () {
		$res = rest_api_normalize_resource(rest_api_core_resources()['operations']);

		$GLOBALS['rest_api_test_db']['assoc'] = [['id' => 4, 'verb' => 'device.poll', 'target' => 'devices/2', 'state' => 'running', 'done' => 0, 'progress' => 0, 'cancel_requested' => 0, 'created' => '2026-12-08 10:00:00', 'started' => null, 'ended' => null, 'result' => null, 'error' => null]];
		$GLOBALS['rest_api_test_db']['cell']  = 1;

		$result = rest_api_run_query($res, 1, ['read_mask' => 'id'], [], false, 'operations');

		expect($result['data'][0])->toMatchArray(['name' => 'operations/4', 'done' => false]);
		expect($result['data'][0]['metadata']['state'])->toBe('running');
		expect(rest_api_list_response($res, $result))->toHaveKey('operations');
	});

	it('lets a change find a device its owner hides once disabled', function () {
		$GLOBALS['rest_api_test_settings']['user:hide_disabled'] = 'on';

		expect(rest_api_acl_device_sql(701))->toContain("h.disabled = ''");

		rest_api_acl_hide_disabled(false);

		expect(rest_api_acl_device_sql(701))->not->toContain("h.disabled = ''");
		expect(rest_api_acl_graph_sql(701))->not->toContain("h.disabled = ''");

		rest_api_acl_hide_disabled(true);

		expect(rest_api_acl_device_sql(701))->toContain("h.disabled = ''");
	});

	it('sends an explicit canonical code when the HTTP status alone does not decide it', function () {
		$e = new Rest_Api_Error(400, 'DEVICE_HAS_GRAPHS', 'has graphs');

		$e->canonical = 'FAILED_PRECONDITION';

		expect(rest_api_error_body($e)['error']['status'])->toBe('FAILED_PRECONDITION');
		expect(rest_api_status_name(413))->toBe('INVALID_ARGUMENT');
		expect(rest_api_status_name(415))->toBe('INVALID_ARGUMENT');
	});
});
