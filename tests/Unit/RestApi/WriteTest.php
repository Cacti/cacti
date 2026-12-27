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

/**
 * The error a call throws.
 *
 * @param callable $fn Call.
 *
 * @return Rest_Api_Error
 */
function rest_api_test_write_error(callable $fn) : Rest_Api_Error {
	try {
		$fn();
	} catch (Rest_Api_Error $e) {
		return $e;
	}

	throw new RuntimeException('expected a Rest_Api_Error');
}

/**
 * Writable fields used by the tests below.
 *
 * @return array<string,array<string,mixed>>
 */
function rest_api_test_writable() : array {
	return [
		'description' => ['type' => 'string', 'required' => true, 'max' => 10],
		'port'        => ['type' => 'int', 'min' => 1, 'max_value' => 65535, 'default' => 161],
		'ratio'       => ['type' => 'float', 'default' => 0.0],
		'disabled'    => ['type' => 'bool', 'default' => false],
		'level'       => ['type' => 'int', 'enum' => [1, 2]],
		'code'        => ['type' => 'string', 'pattern' => '/^[A-Z]+$/', 'default' => ''],
		'timeout'     => ['type' => 'int', 'min' => 1, 'max_value' => 60000],
		'community'   => ['type' => 'string', 'max' => 100, 'input_only' => true, 'default' => ''],
		'version'     => ['type' => 'int', 'enum' => [0, 1, 2, 3]],
	];
}

describe('request bodies', function () {
	it('decodes a JSON object and treats an empty body as no body', function () {
		expect(rest_api_write_parse_body('{"a":1}', 'application/json; charset=utf-8'))->toBe(['a' => 1]);
		expect(rest_api_write_parse_body('{}', 'application/merge-patch+json'))->toBe([]);
		expect(rest_api_write_parse_body('  ', ''))->toBe([]);
	});

	it('refuses other media types, non-objects and oversized bodies', function (string $raw, string $type, int $status, string $reason) {
		$e = rest_api_test_write_error(fn () => rest_api_write_parse_body($raw, $type));

		expect([$e->status, $e->reason, rest_api_status_name($e->status)])->toBe([$status, $reason, 'INVALID_ARGUMENT']);
	})->with([
		'form post'  => ['a=1', 'application/x-www-form-urlencoded', 415, 'UNSUPPORTED_MEDIA_TYPE'],
		'array'      => ['[1,2]', 'application/json', 400, 'INVALID_BODY'],
		'scalar'     => ['"x"', 'application/json', 400, 'INVALID_BODY'],
		'broken'     => ['{"a":', 'application/json', 400, 'INVALID_BODY'],
		'too large'  => [str_repeat(' ', REST_API_WRITE_MAX_BODY + 1), 'application/json', 413, 'BODY_TOO_LARGE'],
	]);
});

describe('writable values', function () {
	it('takes JSON or protobuf names, converts types and ignores output only members', function () {
		$values = rest_api_write_values(['description' => 'core', 'port' => '162', 'ratio' => 2, 'disabled' => true, 'name' => 'devices/1', 'etag' => 'x', 'status' => 3], rest_api_test_writable(), ['description', 'status'], true);

		expect($values)->toBe(['description' => 'core', 'port' => 162, 'ratio' => 2.0, 'disabled' => true]);
	});

	it('requires required fields on Create, not on Update', function () {
		$e = rest_api_test_write_error(fn () => rest_api_write_values(['port' => 1], rest_api_test_writable(), [], true));

		expect([$e->reason, $e->field])->toBe(['REQUIRED_FIELD', 'description']);
		expect(rest_api_write_values(['port' => 1], rest_api_test_writable(), [], false))->toBe(['port' => 1]);

		$e = rest_api_test_write_error(fn () => rest_api_write_values(['description' => null], rest_api_test_writable(), [], true));

		expect($e->reason)->toBe('REQUIRED_FIELD');
	});

	it('resets a field sent as null on Update to its default', function () {
		expect(rest_api_write_values(['port' => null, 'disabled' => null, 'ratio' => null, 'code' => null], rest_api_test_writable(), [], false))
			->toBe(['port' => 161, 'disabled' => false, 'ratio' => 0.0, 'code' => '']);
	});

	it('refuses to reset a field without a default, or whose default its own checks refuse', function (array $body, ?string $mask, string $field) {
		$e = rest_api_test_write_error(fn () => rest_api_write_values($body, rest_api_test_writable(), [], false, $mask === null ? null : rest_api_write_mask($mask, rest_api_test_writable(), $body)));

		expect([$e->status, $e->reason, $e->field, $e->metadata])->toBe([400, 'INVALID_VALUE', $field, ['field' => $field]]);
	})->with([
		'minimum sent as null'   => [['timeout' => null], null, 'timeout'],
		'enum sent as null'      => [['level' => null], null, 'level'],
		'masked and omitted'     => [[], 'timeout', 'timeout'],
		'empty value would pass' => [[], 'version', 'version'],
		'every field'            => [['description' => 'core', 'timeout' => 5, 'version' => 2], '*', 'level'],
	]);

	it('refuses a reset to a declared default that the field\'s own checks refuse', function () {
		$e = rest_api_test_write_error(fn () => rest_api_write_reset(['type' => 'int', 'min' => 1, 'default' => 0], 'snmpPort'));

		expect([$e->status, $e->reason, $e->field])->toBe([400, 'INVALID_VALUE', 'snmpPort']);
	});

	it('leaves write-only fields the body omits out of an updateMask of *', function () {
		$writable = rest_api_test_writable();
		$body     = ['description' => 'core', 'port' => 162, 'level' => 1, 'timeout' => 5, 'version' => 2];

		expect(rest_api_write_mask('*', $writable, $body))->not->toContain('community');
		expect(rest_api_write_values($body, $writable, [], false, rest_api_write_mask('*', $writable, $body)))
			->toBe(['description' => 'core', 'port' => 162, 'ratio' => 0.0, 'disabled' => false, 'level' => 1, 'code' => '', 'timeout' => 5, 'version' => 2]);

		// sent, or named in the mask, it is changed as asked
		expect(rest_api_write_mask('*', $writable, $body + ['community' => 'public']))->toContain('community');
		expect(rest_api_write_values([], $writable, [], false, rest_api_write_mask('community', $writable)))->toBe(['community' => '']);
	});

	it('changes exactly the masked fields, resetting masked ones the body leaves out', function () {
		$mask = rest_api_write_mask('port,ratio', rest_api_test_writable());

		expect($mask)->toBe(['port', 'ratio']);
		expect(rest_api_write_values(['port' => 2, 'description' => 'ignored'], rest_api_test_writable(), [], false, $mask))->toBe(['port' => 2, 'ratio' => 0.0]);
		expect(rest_api_write_mask('*', rest_api_test_writable()))->toBe(array_values(array_diff(array_keys(rest_api_test_writable()), ['community'])));
		expect(rest_api_write_mask(null, rest_api_test_writable()))->toBeNull();
		expect(rest_api_write_mask('', rest_api_test_writable()))->toBeNull();

		$e = rest_api_test_write_error(fn () => rest_api_write_values([], rest_api_test_writable(), [], false, ['description']));

		expect($e->reason)->toBe('REQUIRED_FIELD');
	});

	it('refuses masks naming fields that cannot change', function (mixed $mask) {
		$e = rest_api_test_write_error(fn () => rest_api_write_mask($mask, rest_api_test_writable()));

		expect([$e->reason, $e->field])->toBe(['INVALID_UPDATE_MASK', 'update_mask']);
	})->with([
		'unknown'  => ['nope'],
		'not text' => [['port']],
	]);

	it('refuses unknown fields and values of the wrong type or range', function (array $body, string $reason, string $field) {
		$e = rest_api_test_write_error(fn () => rest_api_write_values($body + ['description' => 'x'], rest_api_test_writable(), ['description'], true));

		expect([$e->status, $e->reason, $e->field])->toBe([400, $reason, $field]);
	})->with([
		'unknown field' => [['bogus' => 1], 'UNKNOWN_FIELD', 'bogus'],
		'int as text'   => [['port' => 'x'], 'INVALID_VALUE', 'port'],
		'int as float'  => [['port' => 1.5], 'INVALID_VALUE', 'port'],
		'float as text' => [['ratio' => 'x'], 'INVALID_VALUE', 'ratio'],
		'bool as text'  => [['disabled' => 'on'], 'INVALID_VALUE', 'disabled'],
		'string as int' => [['code' => 5], 'INVALID_VALUE', 'code'],
		'too long'      => [['description' => str_repeat('x', 11)], 'VALUE_TOO_LONG', 'description'],
		'pattern'       => [['code' => 'abc'], 'INVALID_VALUE', 'code'],
		'enum'          => [['level' => 3], 'INVALID_VALUE', 'level'],
		'below min'     => [['port' => 0], 'VALUE_OUT_OF_RANGE', 'port'],
		'above max'     => [['port' => 70000], 'VALUE_OUT_OF_RANGE', 'port'],
	]);
});

describe('update guards', function () {
	it('derives a stable etag from what the resource shows', function () {
		$a = rest_api_etag(['id' => 1, 'city' => 'Ottawa']);

		expect($a)->toMatch('/^[0-9a-f]{32}$/');
		expect(rest_api_etag(['city' => 'Ottawa', 'id' => 1, 'etag' => 'old']))->toBe($a);
		expect(rest_api_etag(['id' => 1, 'city' => 'Quebec']))->not->toBe($a);

		// fields that change without an edit, such as a key's use count, are left out when asked
		$b = rest_api_etag(['id' => 1, 'use_count' => 4, 'last_ip' => '192.0.2.1'], ['use_count', 'last_ip']);

		expect(rest_api_etag(['id' => 1, 'use_count' => 5, 'last_ip' => '192.0.2.9'], ['use_count', 'last_ip']))->toBe($b);
		expect(rest_api_etag(['id' => 2, 'use_count' => 4, 'last_ip' => '192.0.2.1'], ['use_count', 'last_ip']))->not->toBe($b);
		expect(rest_api_etag(['id' => 1, 'use_count' => 5]))->not->toBe(rest_api_etag(['id' => 1, 'use_count' => 4]));
	});

	it('covers settings the API changes but does not show, through a keyed digest', function () {
		$write = ['fields' => [], 'guard_sql' => 'SELECT snmp_timeout, snmp_community FROM host WHERE id = ?'];
		$data  = ['id' => 4, 'hostname' => 'a.example'];

		try {
			$GLOBALS['rest_api_test_db']['row'] = function (string $sql, array $params): array {
				$GLOBALS['rest_api_test_guard'][] = [$sql, $params];

				return ['snmp_timeout' => '500', 'snmp_community' => 'public'];
			};

			$guard = rest_api_write_etag($write, 4, $data);

			expect($GLOBALS['rest_api_test_guard'][0])->toBe([$write['guard_sql'], [4]]);
			expect($guard)->toMatch('/^[0-9a-f]{32}$/')->not->toBe(rest_api_etag($data));
			expect(rest_api_write_etag($write, 4, $data))->toBe($guard);

			// a hidden setting changed, nothing shown did
			$GLOBALS['rest_api_test_db']['row'] = ['snmp_timeout' => '900', 'snmp_community' => 'public'];

			expect(rest_api_write_etag($write, 4, $data))->not->toBe($guard);

			$GLOBALS['rest_api_test_db']['row'] = ['snmp_timeout' => '500', 'snmp_community' => 'private'];

			expect(rest_api_write_etag($write, 4, $data))->not->toBe($guard);

			// the digest is keyed: the etag of the same values in the clear differs
			expect($guard)->not->toBe(rest_api_etag($data + ['@settings' => hash('sha256', (string) json_encode(['snmp_timeout' => '500', 'snmp_community' => 'public']))]));

			// a collection without hidden settings is guarded by what it shows, less what changes on its own
			expect(rest_api_write_etag(['fields' => [], 'etag_ignore' => ['use_count']], 9, ['id' => 9, 'use_count' => 3]))->toBe(rest_api_etag(['id' => 9]));
		} finally {
			unset($GLOBALS['rest_api_test_guard']);
		}
	});

	it('matches quoted, weak, listed and wildcard etags', function () {
		expect(rest_api_etag_matches('abc', 'abc'))->toBeTrue();
		expect(rest_api_etag_matches('"abc"', 'abc'))->toBeTrue();
		expect(rest_api_etag_matches('W/"abc"', 'abc'))->toBeTrue();
		expect(rest_api_etag_matches('"x", "abc"', 'abc'))->toBeTrue();
		expect(rest_api_etag_matches('*', 'abc'))->toBeTrue();
		expect(rest_api_etag_matches('"x"', 'abc'))->toBeFalse();
	});

	it('answers a stale If-Match with 412 and a stale body etag with 409', function () {
		rest_api_etag_check('', [], 'abc', 'sites/1');
		rest_api_etag_check('"abc"', ['etag' => 'abc'], 'abc', 'sites/1');

		$e = rest_api_test_write_error(fn () => rest_api_etag_check('"old"', [], 'abc', 'sites/1'));

		expect([$e->status, $e->reason, rest_api_status_name($e->status)])->toBe([412, 'ETAG_MISMATCH', 'FAILED_PRECONDITION']);

		$e = rest_api_test_write_error(fn () => rest_api_etag_check('', ['etag' => 'old'], 'abc', 'sites/1'));

		expect([$e->status, rest_api_status_name($e->status), $e->field])->toBe([409, 'ABORTED', 'etag']);
		expect(rest_api_test_write_error(fn () => rest_api_etag_check('', ['etag' => 5], 'abc', 'sites/1'))->status)->toBe(409);
	});
});

describe('retry keys', function () {
	it('reads the key from the header, the query or the body, and validates it', function () {
		expect(rest_api_request_id('', null))->toBe('');
		expect(rest_api_request_id(' 0f8c-11aa-22bb ', null))->toBe('0f8c-11aa-22bb');
		expect(rest_api_request_id('', 'request-0001'))->toBe('request-0001');
		expect(rest_api_request_id('', null, 'request-0001'))->toBe('request-0001');
		expect(rest_api_test_write_error(fn () => rest_api_request_id('short', null))->reason)->toBe('INVALID_REQUEST_ID');
		expect(rest_api_test_write_error(fn () => rest_api_request_id('', 'has spaces in it'))->field)->toBe('request_id');
	});

	it('accepts the same key sent twice and refuses two different keys', function (string $header, array $params) {
		$e = rest_api_test_write_error(fn () => rest_api_request_id($header, ...$params));

		expect([$e->status, $e->reason, $e->field])->toBe([400, 'REQUEST_ID_MISMATCH', 'request_id']);
	})->with([
		'header and query'       => ['request-0001', ['request-0002']],
		'header and body'        => ['request-0001', [null, 'request-0002']],
		'query and body'         => ['', ['request-0001', 'request-0002']],
		'both body spellings'    => ['', [null, 'request-0001', 'request-0002']],
	]);

	it('takes a key repeated in each place once', function () {
		expect(rest_api_request_id('request-0001', ' request-0001 ', 'request-0001'))->toBe('request-0001');
		expect(rest_api_request_id('12345678', '12345678'))->toBe('12345678');
	});

	it('fingerprints the request without the retry key or pretty', function () {
		$a = rest_api_request_fingerprint('POST', '/devices', ['request_id' => 'a', 'pretty' => '1'], ['x' => 1]);

		expect($a)->toBe(rest_api_request_fingerprint('POST', '/devices', [], ['x' => 1]));
		expect($a)->not->toBe(rest_api_request_fingerprint('POST', '/devices', [], ['x' => 2]));
	});

	it('names the concrete target of a change, parent ids included', function () {
		$trees = ['path' => 'trees'];
		$items = ['path' => 'treeItems'];
		$route = ['type' => 'create', 'res' => $items, 'id' => 0, 'child' => '', 'cost' => 5, 'label' => 'POST /trees/{id}/items'];

		expect(rest_api_route_target($route + ['parent' => ['res' => $trees, 'id' => 3, 'field' => 'graph_tree_id', 'child' => 'items']]))->toBe('trees/3/items');
		expect(rest_api_route_target($route + ['parent' => ['res' => $trees, 'id' => 4, 'field' => 'graph_tree_id', 'child' => 'items']]))->toBe('trees/4/items');
		expect(rest_api_route_target(['res' => $items, 'id' => 0, 'label' => 'POST /treeItems']))->toBe('treeItems');
		expect(rest_api_route_target(['res' => ['path' => 'graphs'], 'id' => 12, 'label' => 'PATCH /devices/{id}/graphs/{id}', 'parent' => ['res' => ['path' => 'devices'], 'id' => 1, 'field' => 'host_id', 'child' => 'graphs']]))->toBe('devices/1/graphs/12');
		expect(rest_api_route_target(['res' => ['path' => 'devices'], 'id' => 12, 'label' => 'POST /devices/{id}:poll', 'method' => 'poll']))->toBe('devices/12:poll');
		expect(rest_api_route_target(['res' => null, 'id' => 0, 'label' => '/me']))->toBe('me');
	});

	it('tells the same body under two parents apart, so a reused retry key is refused', function () {
		$route = static fn (int $tree): array => ['res' => ['path' => 'treeItems'], 'id' => 0, 'label' => 'POST /trees/{id}/items', 'parent' => ['res' => ['path' => 'trees'], 'id' => $tree, 'field' => 'graph_tree_id', 'child' => 'items']];

		$first  = rest_api_request_fingerprint('create', rest_api_route_target($route(3)), [], ['title' => 'Core']);
		$second = rest_api_request_fingerprint('create', rest_api_route_target($route(4)), [], ['title' => 'Core']);

		expect($first)->not->toBe($second);

		$GLOBALS['rest_api_test_db']['row'] = ['fingerprint' => $first, 'status' => 200, 'response' => '{"id":1}'];

		expect(rest_api_test_write_error(fn () => rest_api_request_begin(7, 'request-0001', $second))->reason)->toBe('REQUEST_ID_REUSED');
	});

	it('runs a new request, replays a finished one and refuses reuse or a request still running', function () {
		// new: no row, the insert wins
		expect(rest_api_request_begin(7, 'request-0001', 'fp'))->toBeNull();

		$GLOBALS['rest_api_test_db']['row'] = ['fingerprint' => 'fp', 'status' => 200, 'response' => '{"id":1}'];

		expect(rest_api_request_begin(7, 'request-0001', 'fp'))->toBe(['status' => 200, 'body' => '{"id":1}']);
		expect(rest_api_test_write_error(fn () => rest_api_request_begin(7, 'request-0001', 'other'))->reason)->toBe('REQUEST_ID_REUSED');

		$GLOBALS['rest_api_test_db']['row'] = ['fingerprint' => 'fp', 'status' => 0, 'response' => null];

		$e = rest_api_test_write_error(fn () => rest_api_request_begin(7, 'request-0001', 'fp'));

		expect([$e->status, $e->reason, $e->headers['Retry-After']])->toBe([409, 'REQUEST_IN_PROGRESS', '2']);

		// lost the insert race
		$GLOBALS['rest_api_test_db']['row'] = [];
		$GLOBALS['rest_api_test_affected']  = 0;

		expect(rest_api_test_write_error(fn () => rest_api_request_begin(7, 'request-0001', 'fp'))->reason)->toBe('REQUEST_IN_PROGRESS');
	});

	it('stores a final answer and forgets errors worth retrying', function (int $status, string $body, string $sql) {
		rest_api_request_finish(7, 'request-0001', $status, $body);

		expect(end($GLOBALS['rest_api_test_sql'])[0])->toContain($sql);
	})->with([
		'success'      => [200, '{}', 'UPDATE rest_api_requests'],
		'client error' => [400, '{}', 'UPDATE rest_api_requests'],
		'server error' => [500, '{}', 'DELETE FROM rest_api_requests'],
		'throttled'    => [429, '{}', 'DELETE FROM rest_api_requests'],
		'in progress'  => [409, '{"reason":"REQUEST_IN_PROGRESS"}', 'DELETE FROM rest_api_requests'],
		'locked'       => [409, '{"reason":"CONCURRENT_UPDATE"}', 'DELETE FROM rest_api_requests'],
		'etag'         => [409, '{"reason":"ETAG_MISMATCH"}', 'UPDATE rest_api_requests'],
	]);

	it('keeps any answer once the change was made, so a retry never makes it twice', function (int $status, string $body) {
		rest_api_request_finish(7, 'request-0001', $status, $body, true);

		[$sql, $params] = end($GLOBALS['rest_api_test_sql']);

		expect($sql)->toContain('UPDATE rest_api_requests');
		expect(array_slice($params, 0, 2))->toBe([$status, $body]);
	})->with([
		'read back failed' => [500, '{"reason":"QUERY_FAILED"}'],
		'throttled'        => [429, '{}'],
	]);

	it('marks the request as having made its change', function () {
		rest_api_request_committed(false);

		$state = &rest_api_request_state();

		try {
			expect($state['committed'])->toBeFalse();

			rest_api_request_committed();

			expect(rest_api_request_state()['committed'])->toBeTrue();
		} finally {
			$state['committed'] = false;
		}
	});

	it('takes the retry key of a custom method out of its body, in either spelling', function () {
		$body = ['requestId' => 'request-0001', 'force' => true];

		expect(rest_api_request_id_from_body($body))->toBe(['request-0001']);
		expect($body)->toBe(['force' => true]);

		$body = ['request_id' => 'request-0002', 'requestId' => 'request-0003'];

		expect(rest_api_request_id_from_body($body))->toBe(['request-0002', 'request-0003']);
		expect($body)->toBe([]);

		$body = ['force' => true];

		expect(rest_api_request_id_from_body($body))->toBe([]);
		expect($body)->toBe(['force' => true]);
	});

	it('replays a stored answer with only what the caller may read now', function () {
		$stored = '{"id":12,"name":"devices/12","hostname":"a.example","notes":"secret plans","hostTemplateId":3,"etag":"abc"}';

		expect(rest_api_request_replay_id($stored))->toBe(12);
		expect(rest_api_request_replay_id('{"id":"x1"}'))->toBe('x1');
		expect(rest_api_request_replay_id('{"id":[1]}'))->toBe('');
		expect(rest_api_request_replay_id('[]'))->toBe('');

		expect(json_decode(rest_api_request_replay_filter($stored, ['id', 'hostname', 'host_template_id']), true))->toBe(['id' => 12, 'name' => 'devices/12', 'hostname' => 'a.example', 'hostTemplateId' => 3, 'etag' => 'abc']);
		expect(rest_api_request_replay_filter('{}', ['id']))->toBe('{}');
		expect(rest_api_request_replay_filter('not json', ['id']))->toBe('not json');

		// an object the caller cannot read now: its id and name only
		expect(json_decode(rest_api_request_replay_filter($stored, ['id'], false), true))->toBe(['id' => 12, 'name' => 'devices/12']);
	});

	it('shows a new key once and keeps its answer for retries without the secret', function () {
		$state = &rest_api_request_state();
		$key   = ['id' => 9, 'name' => 'keys/9', 'display_name' => 'ci'];

		try {
			// without a retry key nothing is stored here
			expect(rest_api_request_created($key, ['key' => 'cacti_abc_secret']))->toBe($key + ['key' => 'cacti_abc_secret']);
			expect($GLOBALS['rest_api_test_sql'])->toBe([]);

			// a create without extra members is stored by rest_api_send() as usual
			$state['key_id']     = 7;
			$state['request_id'] = 'request-0001';

			expect(rest_api_request_created(['id' => 3], []))->toBe(['id' => 3]);
			expect([$GLOBALS['rest_api_test_sql'], $state['request_id']])->toBe([[], 'request-0001']);

			$body = rest_api_request_created($key, ['key' => 'cacti_abc_secret']);

			expect($body['key'])->toBe('cacti_abc_secret');
			expect($state['request_id'])->toBe('');

			[$sql, $params] = end($GLOBALS['rest_api_test_sql']);

			expect($sql)->toContain('UPDATE rest_api_requests');
			expect($params[0])->toBe(200);
			expect($params[1])->not->toContain('cacti_abc_secret');
			expect(json_decode($params[1], true))->toBe(['id' => 9, 'name' => 'keys/9', 'displayName' => 'ci']);
			expect(array_slice($params, 2))->toBe([7, 'request-0001']);
		} finally {
			$state['key_id']     = 0;
			$state['request_id'] = '';
		}
	});

	it('finishes a retry key its request left in progress when it died', function (bool $committed, string $sql) {
		$state = &rest_api_request_state();

		try {
			// nothing to do without a retry key, or once rest_api_send() has recorded the answer
			rest_api_request_abandoned();

			$state['key_id']     = 7;
			$state['request_id'] = 'request-0001';
			$state['committed']  = $committed;

			$GLOBALS['rest_api_test_db']['cell'] = '200';

			rest_api_request_abandoned();

			expect(array_filter($GLOBALS['rest_api_test_sql'], fn (array $q): bool => !str_starts_with($q[0], 'SELECT')))->toBe([]);

			$GLOBALS['rest_api_test_db']['cell'] = '0';

			rest_api_request_abandoned();

			[$query, $params] = end($GLOBALS['rest_api_test_sql']);

			expect($query)->toContain($sql);
			expect(array_slice($params, -2))->toBe([7, 'request-0001']);

			if ($committed) {
				expect($params[0])->toBe(500);
				expect(json_decode($params[1], true)['error']['message'])->toContain('may have been made');
			}
		} finally {
			$state['key_id']     = 0;
			$state['request_id'] = '';
			$state['committed']  = false;
		}
	})->with([
		'nothing changed: released for a retry' => [false, 'DELETE FROM rest_api_requests'],
		'changed: a retry gets the error'       => [true, 'UPDATE rest_api_requests'],
	]);
});

describe('created objects', function () {
	it('reads a new object back through the caller\'s read filter', function () {
		$sql = [];

		$GLOBALS['rest_api_test_db']['assoc'] = function (string $query) use (&$sql): array {
			if (!str_contains($query, 'FROM sites AS s')) {
				return [];
			}

			$sql[] = $query;

			return [['id' => '7', 'display_name' => 'Branch', 'city' => 'Ottawa']];
		};

		$data = rest_api_write_read_created(rest_api_resource('sites'), 3, 7, ['display_name' => 'Branch'], rest_api_write_definitions()['sites']['fields']);

		expect($data)->toMatchArray(['name' => 'sites/7', 'id' => 7, 'display_name' => 'Branch', 'city' => 'Ottawa']);
		expect($sql[0])->toContain('hs.site_id');
	});

	it('answers a create the caller cannot read with what the caller sent, not 404', function () {
		$sql = [];

		// a user without full device access sees only the sites holding a device they may see
		$GLOBALS['rest_api_test_db']['assoc'] = function (string $query) use (&$sql): array {
			if (str_contains($query, 'FROM sites AS s')) {
				$sql[] = $query;
			}

			return [];
		};

		$data = rest_api_write_read_created(rest_api_resource('sites'), 3, 7, ['display_name' => 'Branch', 'city' => 'Ottawa'], rest_api_write_definitions()['sites']['fields']);

		expect($data)->toBe(['name' => 'sites/7', 'id' => 7, 'display_name' => 'Branch', 'city' => 'Ottawa']);
		expect($sql[0])->toContain('hs.site_id');
	});

	it('never answers such a create with write-only values or fields of other objects', function () {
		$GLOBALS['rest_api_test_db']['assoc'] = function (string $query): array {
			// the device row, joined to its site, exists but the read filter hides it
			return str_contains($query, 'FROM host AS h') && !str_contains($query, 'IN (') ? [['id' => '12', 'description' => 'core', 'site' => 'Hidden HQ']] : [];
		};

		$values = ['description' => 'core', 'hostname' => '192.0.2.1', 'site_id' => 4, 'snmp_community' => 'secret-community'];
		$data   = rest_api_write_read_created(rest_api_resource('devices'), 3, 12, $values, rest_api_write_definitions()['devices']['fields']);

		expect($data)->toBe(['name' => 'devices/12', 'id' => 12, 'description' => 'core', 'hostname' => '192.0.2.1', 'site_id' => 4]);
		expect(json_encode($data))->not->toContain('Hidden HQ')->not->toContain('secret-community');
	});

	it('still reads a new key back through the owner filter', function () {
		$sql = [];

		$GLOBALS['rest_api_test_db']['assoc'] = function (string $query) use (&$sql): array {
			if (!str_contains($query, 'FROM rest_api_keys AS k')) {
				return [];
			}

			$sql[] = $query;

			return [['id' => '9']];
		};

		rest_api_write_read_created(rest_api_resource('keys'), 3, 9, ['display_name' => 'ci'], rest_api_write_definitions()['keys']['fields']);

		expect($sql[0])->toContain('k.user_id = 3');
	});

	it('does not turn a failed read-back into an answer', function () {
		// only a filter that hides the new object is answered from the request; a query that fails is still an error
		$GLOBALS['rest_api_test_db']['assoc'] = fn (string $query): array|false => str_contains($query, 'FROM sites AS s') ? false : [];

		$e = rest_api_test_write_error(fn () => rest_api_write_read_created(rest_api_resource('sites'), 3, 7, ['display_name' => 'Branch'], rest_api_write_definitions()['sites']['fields']));

		expect($e->status)->toBe(500);
		expect($e->reason)->toBe('QUERY_FAILED');
	});

	it('logs a create before reading the object back', function () {
		$source = (string) file_get_contents(dirname(__DIR__, 3) . '/api/include/rest/dispatch.php');
		$logged = strpos($source, 'rest_api_write_log($ctx, \'create\'');
		$read   = strpos($source, 'rest_api_write_read_created(');

		expect($logged)->toBeInt();
		expect($read)->toBeInt();
		expect($logged)->toBeLessThan($read);
	});
});

describe('refusals that change nothing', function () {
	it('refuses a blank value for a required field', function () {
		$e = rest_api_test_write_error(fn () => rest_api_write_values(['description' => ' '], rest_api_test_writable(), [], false));

		expect([$e->status, $e->reason])->toBe([400, 'REQUIRED_FIELD']);
	});

	it('lets a key refused by the limit be asked for again with the same retry key', function () {
		$GLOBALS['rest_api_test_settings']['rest_api_key_max_per_user'] = '1';
		$GLOBALS['rest_api_test_db']['cell']                            = 1;

		rest_api_request_committed();

		$e = rest_api_test_write_error(fn () => rest_api_key_create_api(['display_name' => 'ci'], ['user_id' => 1, 'key_id' => 0, 'scopes' => '*']));

		expect($e->reason)->toBe('KEY_LIMIT_REACHED');
		expect(rest_api_request_state()['committed'])->toBeFalse();

		// once the key may exist a retry must not make a second one
		$GLOBALS['rest_api_test_db']['cell']   = 0;
		$GLOBALS['rest_api_test_insert_id'] = 0;

		try {
			rest_api_test_write_error(fn () => rest_api_key_create_api(['display_name' => 'ci'], ['user_id' => 1, 'key_id' => 0, 'scopes' => '*']));

			expect(rest_api_request_state()['committed'])->toBeTrue();
		} finally {
			unset($GLOBALS['rest_api_test_insert_id']);
			rest_api_request_committed(false);
		}
	});
});

describe('who may write', function () {
	it('needs writes enabled, REST API Edit and the Cacti realm of the object', function () {
		$write = ['realm' => ['tree.php']];

		$GLOBALS['rest_api_test_settings']['rest_api_writes_enabled'] = '';

		expect(rest_api_test_write_error(fn () => rest_api_write_allowed($write, 501))->reason)->toBe('API_WRITES_DISABLED');

		$GLOBALS['rest_api_test_settings']['rest_api_writes_enabled'] = 'on';

		rest_api_write_allowed($write, 502);

		$config            = $GLOBALS['config'] ?? [];
		$GLOBALS['config'] = ['poller_id' => 2, 'connection' => 'offline'] + $config;

		try {
			$e = rest_api_test_write_error(fn () => rest_api_write_allowed($write, 502));

			expect([$e->status, $e->reason])->toBe([503, 'COLLECTOR_OFFLINE']);
		} finally {
			$GLOBALS['config'] = $config;
		}

		$GLOBALS['rest_api_test_denied_realms'] = [REST_API_REALM_EDIT];

		$e = rest_api_test_write_error(fn () => rest_api_write_allowed($write, 503));

		expect([$e->status, $e->reason, rest_api_status_name($e->status)])->toBe([403, 'API_EDIT_REALM_MISSING', 'PERMISSION_DENIED']);

		$GLOBALS['rest_api_test_denied_realms'] = [153];

		expect(rest_api_test_write_error(fn () => rest_api_write_allowed($write, 504))->metadata['realm'])->toBe('tree.php');
	});
});

describe('write locks', function () {
	it('takes a free lock at once and releases only its own', function () {
		$token = rest_api_write_lock('sites/4');

		expect($token)->toMatch('/^[0-9a-f]{32}$/');

		$sql = array_column($GLOBALS['rest_api_test_sql'], 0);

		expect($sql[0])->toContain('DELETE FROM rest_api_locks')->toContain('expires < NOW()');
		expect($sql[1])->toContain('INSERT IGNORE INTO rest_api_locks');
		expect($GLOBALS['rest_api_test_sql'][1][1])->toBe(['sites/4', $token, 120]);

		rest_api_write_unlock('sites/4', $token);

		$last = end($GLOBALS['rest_api_test_sql']);

		expect($last[0])->toContain('DELETE FROM rest_api_locks')->toContain('AND token = ?');
		expect($last[1])->toBe(['sites/4', $token]);
	});

	it('waits while another change holds the lock, then takes it', function () {
		$GLOBALS['rest_api_test_affected'] = [0, 0, 1];

		rest_api_write_lock('sites/4', 2.0);

		$inserts = array_filter(array_column($GLOBALS['rest_api_test_sql'], 0), fn (string $sql): bool => str_contains($sql, 'INSERT IGNORE'));

		expect($inserts)->toHaveCount(3);
	});

	it('gives up with 409 CONCURRENT_UPDATE when the lock stays taken', function () {
		$GLOBALS['rest_api_test_affected'] = 0;

		$e = rest_api_test_write_error(fn () => rest_api_write_lock('sites/4', 0.1));

		expect([$e->status, $e->reason, rest_api_status_name($e->status), $e->headers['Retry-After']])->toBe([409, 'CONCURRENT_UPDATE', 'ABORTED', '1']);
	});
});

describe('long-running operations', function () {
	it('describes a queued, a finished and a failed operation as google.longrunning.Operation', function () {
		$queued = rest_api_operation_document(['id' => 7, 'verb' => 'device.reindex', 'target' => 'devices/3', 'state' => 'queued', 'progress' => 0, 'created' => '2026-12-08 10:00:00']);

		expect($queued)->toMatchArray(['name' => 'operations/7', 'done' => false]);
		expect($queued['metadata'])->toMatchArray(['@type' => 'type.googleapis.com/cacti.restapi.v1.OperationMetadata', 'verb' => 'device.reindex', 'state' => 'queued', 'startTime' => null]);
		expect($queued['metadata']['createTime'])->toEndWith('Z');
		expect($queued)->not->toHaveKey('response')->not->toHaveKey('error');

		$done = rest_api_operation_document(['id' => 7, 'state' => 'succeeded', 'result' => '{"@type":"x","id":3}', 'cancel_requested' => true, 'started' => '0000-00-00 00:00:00']);

		expect($done)->toMatchArray(['done' => true, 'response' => ['@type' => 'x', 'id' => 3]]);
		expect($done['metadata'])->toMatchArray(['cancelRequested' => true, 'startTime' => null]);

		expect(rest_api_operation_document(['id' => 7, 'state' => 'failed', 'error' => '{"code":5,"message":"gone"}'])['error'])->toBe(['code' => 5, 'message' => 'gone']);
		expect(rest_api_operation_document(['id' => 7, 'state' => 'cancelled'])['error'])->toMatchArray(['code' => 2]);
	});

	it('returns the target of a finished operation only as the caller may read it now', function () {
		$type   = ['@type' => 'type.googleapis.com/cacti.restapi.v1.Device'];
		$stored = $type + ['id' => 3, 'hostname' => 'stored.example', 'notes' => 'stored notes'];
		$row    = ['id' => 7, 'state' => 'succeeded', 'target' => 'devices/3', 'result' => (string) json_encode($stored)];

		try {
			// outside a request (poller, CLI) there is no caller
			expect(rest_api_operation_document_for_viewer($row)['response'])->toBe($type + ['name' => 'devices/3']);

			rest_api_operation_viewer(1, 'operations');

			// a key that may not read devices sees only what was acted on
			expect(rest_api_operation_document_for_viewer($row)['response'])->toBe($type + ['name' => 'devices/3']);
			expect(rest_api_operation_response($stored, 'nothing/3'))->toBe($type + ['name' => 'nothing/3']);
			expect(rest_api_operation_response([], 'devices'))->toBe(['name' => 'devices']);

			rest_api_operation_viewer(1, '*');

			// the device is read again for the caller, not taken from what was stored
			$GLOBALS['rest_api_test_db']['assoc'] = [['id' => '3', 'hostname' => 'now.example']];

			$response = rest_api_operation_document_for_viewer($row)['response'];

			expect($response)->toMatchArray($type + ['id' => 3, 'hostname' => 'now.example', 'name' => 'devices/3']);
			expect((string) json_encode($response))->not->toContain('stored');

			// gone, or hidden from the caller
			$GLOBALS['rest_api_test_db']['assoc'] = [];

			expect(rest_api_operation_response($stored, 'devices/3'))->toBe($type + ['name' => 'devices/3']);

			// an operation that has not finished has no response to filter
			expect(rest_api_operation_document_for_viewer(['id' => 7, 'state' => 'queued', 'target' => 'devices/3']))->not->toHaveKey('response');
		} finally {
			rest_api_operation_viewer(null, null, true);
		}

		expect(rest_api_operation_viewer())->toBeNull();
	});

	it('carries a failure as a google.rpc.Status with a numeric code', function () {
		$error = rest_api_operation_error(new Rest_Api_Error(404, 'RESOURCE_NOT_FOUND', 'gone'));

		expect($error)->toMatchArray(['code' => 5, 'message' => 'gone']);
		expect($error['details'][0]['reason'])->toBe('RESOURCE_NOT_FOUND');
	});

	it('queues, reports progress, cancels and finishes operations', function () {
		$GLOBALS['rest_api_test_insert_id'] = 9;

		expect(rest_api_operation_create(1, 2, 'device.reindex', 'devices/3', ['device_id' => 3]))->toBe(9);

		$GLOBALS['rest_api_test_db']['cell'] = 'on';

		expect(rest_api_operation_progress(9, 150))->toBeTrue();

		rest_api_operation_cancel(9);
		rest_api_operation_finish(9, 'succeeded', ['id' => 3]);

		$sql = implode("\n", array_column($GLOBALS['rest_api_test_sql'], 0));

		expect($sql)->toContain("state = IF(state = 'queued', 'cancelled', state)")->toContain("cancel_requested = IF(state = 'running', 'on', cancel_requested)")->toContain('progress = IF(');

		// a single statement: queued ends at once, running is asked to stop, and the state is assigned after what depends on it
		$cancel = array_values(array_filter($GLOBALS['rest_api_test_sql'], fn (array $q): bool => str_contains($q[0], "AND state IN ('queued', 'running')")));

		expect($cancel)->toHaveCount(1);
		expect(strrpos($cancel[0][0], 'state = IF('))->toBeGreaterThan(strpos($cancel[0][0], 'ended = IF('));
		expect($cancel[0][1][1])->toBe(9);
		expect(rest_api_operation_row(9))->toBe([]);
	});

	it('runs queued operations, keeping poll operations for after a poller run', function () {
		$GLOBALS['rest_api_test_ops'] = [['id' => 1, 'verb' => 'test.ok', 'params' => '{"n":2}'], ['id' => 2, 'verb' => 'test.fail', 'params' => ''], ['id' => 3, 'verb' => 'test.crash', 'params' => '']];

		$GLOBALS['rest_api_test_db']['row'] = function (string $sql, array $params): array {
			return array_shift($GLOBALS['rest_api_test_ops']) ?? [];
		};

		$handlers = static function (): array {
			return [
				'test.ok'    => ['handler' => static fn (int $id, array $row, array $params): array => ['n' => $params['n']], 'after_poll' => false],
				'test.fail'  => ['handler' => static function (): array {
					throw new Rest_Api_Error(499, 'CANCELLED', 'stopped');
				}, 'after_poll' => false],
				'test.crash' => ['handler' => static function (): array {
					throw new RuntimeException('boom');
				}, 'after_poll' => false],
			];
		};

		expect(rest_api_operations_run(60, false, $handlers()))->toBe(3);

		$finished = array_values(array_filter($GLOBALS['rest_api_test_sql'], fn (array $q): bool => str_contains($q[0], 'SET state = ?')));

		expect(array_column(array_column($finished, 1), 0))->toBe(['succeeded', 'cancelled', 'failed']);
		expect(implode("\n", $GLOBALS['rest_api_test_log']))->toContain('boom');

		// only the poll-after verbs that are allowed now, and none to run
		$GLOBALS['rest_api_test_db']['row'] = [];

		expect(rest_api_operations_run(60, false, ['test.poll' => ['handler' => 'strval', 'after_poll' => true]]))->toBe(0);
		expect(rest_api_operations_run(60, true, ['test.poll' => ['handler' => 'strval', 'after_poll' => true]]))->toBe(0);
	});

	it('skips an operation another worker claimed first', function () {
		$GLOBALS['rest_api_test_ops']       = [['id' => 1, 'verb' => 'test.ok', 'params' => '']];
		$GLOBALS['rest_api_test_affected']  = [0];
		$GLOBALS['rest_api_test_db']['row'] = function (): array {
			return array_shift($GLOBALS['rest_api_test_ops']) ?? [];
		};

		expect(rest_api_operations_run(60, false, ['test.ok' => ['handler' => static fn (): array => [], 'after_poll' => false]]))->toBe(0);
	});

	it('puts an operation that is not ready back in the queue and leaves it for the rest of the run', function () {
		$GLOBALS['rest_api_test_ops']       = [['id' => 5, 'verb' => 'test.wait', 'params' => ''], ['id' => 6, 'verb' => 'test.wait', 'params' => '']];
		$GLOBALS['rest_api_test_selects']   = [];
		$GLOBALS['rest_api_test_db']['row'] = function (string $sql, array $params): array {
			$GLOBALS['rest_api_test_selects'][] = $params;

			return array_shift($GLOBALS['rest_api_test_ops']) ?? [];
		};

		$ready = static fn (int $id): ?array => $id === 6 ? ['ok' => true] : null;

		expect(rest_api_operations_run(60, true, ['test.wait' => ['handler' => $ready, 'after_poll' => true]]))->toBe(1);

		$requeue = array_values(array_filter($GLOBALS['rest_api_test_sql'], fn (array $q): bool => str_contains($q[0], "state = IF(cancel_requested = 'on', 'cancelled', 'queued')")));

		expect($requeue)->toHaveCount(1);
		expect($requeue[0][1][1])->toBe(5);
		expect($requeue[0][0])->toContain("started = IF(cancel_requested = 'on', started, NULL)")->toContain("AND state = 'running'");
		expect(json_decode($requeue[0][1][0], true))->toBe(['code' => 1, 'message' => 'The operation was cancelled']);

		// the second and third selects exclude the operation put back
		expect($GLOBALS['rest_api_test_selects'][1])->toBe(['test.wait', 0, 5]);
	});

	it('cancels an operation asked to stop while it waited, without running it again', function () {
		$GLOBALS['rest_api_test_ops']       = [['id' => 5, 'verb' => 'test.wait', 'params' => '', 'cancel_requested' => 'on']];
		$GLOBALS['rest_api_test_db']['row'] = function (): array {
			return array_shift($GLOBALS['rest_api_test_ops']) ?? [];
		};

		$ran = false;

		expect(rest_api_operations_run(60, true, ['test.wait' => ['handler' => function () use (&$ran): ?array {
			$ran = true;

			return null;
		}, 'after_poll' => true]]))->toBe(1);

		$finished = array_values(array_filter($GLOBALS['rest_api_test_sql'], fn (array $q): bool => str_contains($q[0], 'SET state = ?')));

		expect($ran)->toBeFalse();
		expect($finished[0][1][0])->toBe('cancelled');
		expect(json_decode((string) $finished[0][1][3], true))->toBe(['code' => 1, 'message' => 'The operation was cancelled']);
	});

	it('fails an operation that waits for the poller after an hour in the queue', function () {
		$GLOBALS['rest_api_test_db']['row'] = [];

		rest_api_operations_run(60, false, ['test.wait' => ['handler' => 'strval', 'after_poll' => true], 'test.now' => ['handler' => 'strval', 'after_poll' => false]]);

		$expire = array_values(array_filter($GLOBALS['rest_api_test_sql'], fn (array $q): bool => str_contains($q[0], "WHERE state = 'queued'")));

		expect($expire[0][0])->toContain('created < NOW() - INTERVAL 1 HOUR');
		expect(array_slice($expire[0][1], 1))->toBe(['test.wait']);
		expect($expire[0][1][0])->toContain('No poller cycle');
	});

	it('starts a background worker when the PHP binary is known', function () {
		rest_api_operations_kick();

		expect($GLOBALS['rest_api_test_calls'])->toBe([]);

		$GLOBALS['rest_api_test_settings']['path_php_binary'] = '/usr/bin/php';

		rest_api_operations_kick();

		expect($GLOBALS['rest_api_test_calls'][0][0])->toBe('exec_background');
		expect($GLOBALS['rest_api_test_calls'][0][2])->toContain('cli/rest_api.php')->toContain('--run-operations');
	});

	it('starts no second worker while one is registered', function () {
		$GLOBALS['rest_api_test_settings']['path_php_binary'] = '/usr/bin/php';
		$GLOBALS['rest_api_test_db']['cell']                  = '1234';

		rest_api_operations_kick();

		expect($GLOBALS['rest_api_test_calls'])->toBe([]);
		expect(end($GLOBALS['rest_api_test_sql'])[0])->toContain('FROM processes')->toContain("taskname = 'operations'");
	});

	it('starts a worker when the registered one has died without unregistering', function () {
		$GLOBALS['rest_api_test_settings']['path_php_binary'] = '/usr/bin/php';
		$GLOBALS['rest_api_test_db']['cell']                  = '1234';
		$GLOBALS['rest_api_test_alive']                       = false;

		rest_api_operations_kick();

		expect($GLOBALS['rest_api_test_calls'][0][0])->toBe('exec_background');
	});

	it('runs the worker registered in the process table, and only one at a time', function () {
		// another worker holds the registration: this one runs nothing
		$GLOBALS['rest_api_test_registry'] = false;

		expect(rest_api_operations_worker(60))->toBe(0);
		expect(array_column($GLOBALS['rest_api_test_calls'], 0))->toBe(['register_process_start']);
		expect($GLOBALS['rest_api_test_sql'])->toBe([]);

		// registered: runs the queue, unregisters, and looks once more for work queued meanwhile
		rest_api_test_reset();

		$GLOBALS['rest_api_test_registry']   = [true, false];
		$GLOBALS['rest_api_test_db']['cell'] = '1';

		rest_api_operations_worker(60);

		expect(array_column($GLOBALS['rest_api_test_calls'], 0))->toBe(['register_process_start', 'unregister_process', 'register_process_start']);
		expect(array_slice($GLOBALS['rest_api_test_calls'][0], 1))->toBe(['rest_api', 'operations', 0, 3600]);

		// registered, and nothing queued meanwhile: it runs the queue once and ends
		rest_api_test_reset();

		$GLOBALS['rest_api_test_db']['cell'] = '0';

		expect(rest_api_operations_worker(60))->toBe(0);
		expect(array_column($GLOBALS['rest_api_test_calls'], 0))->toBe(['register_process_start', 'unregister_process']);
	});

	it('looks for queued work only among the operations that need not wait for the poller', function () {
		$GLOBALS['rest_api_test_db']['cell'] = '1';

		expect(rest_api_operations_waiting(['test.poll' => ['handler' => 'strval', 'after_poll' => true]]))->toBeFalse();
		expect($GLOBALS['rest_api_test_sql'])->toBe([]);

		expect(rest_api_operations_waiting())->toBeTrue();
		expect(end($GLOBALS['rest_api_test_sql'])[1])->toBe(['device.reindex']);
	});

	it('finds no worker running where Cacti has no process table', function () {
		$GLOBALS['rest_api_test_tables']     = false;
		$GLOBALS['rest_api_test_db']['cell'] = '1';

		expect(rest_api_operations_worker_running())->toBeFalse();
		expect($GLOBALS['rest_api_test_sql'])->toBe([]);
	});
});

describe('housekeeping of changes', function () {
	it('starts every request without a retry key', function () {
		expect(rest_api_request_state()['request_id'])->toBe('');
	});

	it('names the operation verbs and which wait for the poller', function () {
		$handlers = rest_api_operation_handlers();

		expect(array_keys($handlers))->toBe(['device.reindex', 'device.poll']);
		expect($handlers['device.poll']['after_poll'])->toBeTrue();
		expect($handlers['device.reindex']['after_poll'])->toBeFalse();
	});

	it('forgets retry keys after a day and finished operations after a week', function () {
		rest_api_maintenance(true);

		$sql = implode("\n", array_column($GLOBALS['rest_api_test_sql'], 0));

		expect($sql)->toContain('DELETE FROM rest_api_requests')->toContain('INTERVAL 1 DAY');
		expect($sql)->toContain('DELETE FROM rest_api_operations')->toContain('INTERVAL 7 DAY');
	});

	it('runs the operations that wait for the poller after each run, and leaves the others to a worker', function () {
		$GLOBALS['rest_api_test_settings']['rest_api_last_maintenance'] = (string) time();

		rest_api_poller_bottom();

		$sql = implode("\n", array_column($GLOBALS['rest_api_test_sql'], 0));

		expect($sql)->toContain("WHERE state = 'queued'");

		$taken = array_values(array_filter($GLOBALS['rest_api_test_sql'], fn (array $q): bool => str_contains($q[0], 'AND id NOT IN')));

		expect($taken[0][1])->toBe(['device.poll', 0]);
		expect($GLOBALS['rest_api_test_calls'])->toBe([]);

		$GLOBALS['rest_api_test_settings']['path_php_binary'] = '/usr/bin/php';
		$GLOBALS['rest_api_test_db']['cell']                  = fn (string $sql): int => str_contains($sql, 'COUNT(*)') ? 1 : 0;

		rest_api_poller_bottom();

		expect($GLOBALS['rest_api_test_calls'][0][2])->toContain('--run-operations');
	});

	it('logs a failed operations run and carries on', function () {
		$GLOBALS['rest_api_test_settings']['rest_api_last_maintenance'] = (string) time();
		$GLOBALS['rest_api_test_db']['row']                            = function (): array {
			throw new RuntimeException('database gone');
		};

		rest_api_poller_bottom();

		expect(implode("\n", $GLOBALS['rest_api_test_log']))->toContain('RESTAPI operations failed: database gone');
	});
});

/**
 * Statements that change data, leaving out the reads the database mock records too.
 *
 * @return array<int,array{0:string,1:array<int,mixed>}>
 */
function rest_api_test_writes() : array {
	return array_values(array_filter($GLOBALS['rest_api_test_sql'], fn (array $q): bool => !str_starts_with(ltrim($q[0]), 'SELECT')));
}

describe('device poll operations', function () {
	it('refuses a disabled device and records the collector, poll count and time of the request', function () {
		$GLOBALS['rest_api_test_db']['row'] = ['disabled' => 'on', 'poller_id' => 1, 'total_polls' => 9, 'now' => 1000];

		$e = rest_api_test_write_error(fn () => rest_api_device_poll_prepare(12));

		expect([$e->status, $e->reason, $e->canonical])->toBe([400, 'DEVICE_DISABLED', 'FAILED_PRECONDITION']);
		expect(rest_api_test_writes())->toBe([]);

		$GLOBALS['rest_api_test_db']['row'] = ['disabled' => '', 'poller_id' => 2, 'total_polls' => 9, 'now' => 1000];

		expect(rest_api_device_poll_prepare(12))->toBe(['collector' => 2, 'polls' => 9, 'requested' => 1000]);
		expect(rest_api_test_writes()[0][0])->toContain('SET rrd_next_step = 0');
	});

	it('waits while the last cycle of the collector started before the request, taking the poll count again', function () {
		$GLOBALS['rest_api_test_db']['row']  = ['disabled' => '', 'poller_id' => 2, 'total_polls' => 10];
		$GLOBALS['rest_api_test_db']['cell'] = '1000';

		// the in-progress cycle polled the device (10 > 9), but it started at 1000, not after the request at 1000
		expect(rest_api_op_device_poll(5, [], ['device_id' => 12, 'collector' => 2, 'polls' => 9, 'requested' => 1000]))->toBeNull();

		$update = end($GLOBALS['rest_api_test_sql']);

		expect($update[0])->toContain('UPDATE rest_api_operations');
		expect(json_decode($update[1][0], true))->toBe(['device_id' => 12, 'collector' => 2, 'polls' => 10, 'requested' => 1000]);
	});

	it('waits when a later cycle finished without polling the device', function () {
		$GLOBALS['rest_api_test_db']['row']  = ['disabled' => '', 'poller_id' => 2, 'total_polls' => 10];
		$GLOBALS['rest_api_test_db']['cell'] = '1060';

		expect(rest_api_op_device_poll(5, [], ['device_id' => 12, 'collector' => 2, 'polls' => 10, 'requested' => 1000]))->toBeNull();
		expect(rest_api_test_writes())->toBe([]);
	});

	it('completes once a cycle that started after the request has polled the device', function () {
		$GLOBALS['rest_api_test_db']['row']  = function (string $sql): array {
			return str_contains($sql, 'total_polls') ? ['disabled' => '', 'poller_id' => 2, 'total_polls' => 11] : [];
		};
		$GLOBALS['rest_api_test_db']['cell']  = '1060';
		$GLOBALS['rest_api_test_db']['assoc'] = [['id' => 12, 'description' => 'core-sw1']];

		expect(rest_api_op_device_poll(5, ['user_id' => 1], ['device_id' => 12, 'collector' => 2, 'polls' => 10, 'requested' => 1000]))->toMatchArray(['@type' => 'type.googleapis.com/cacti.restapi.v1.Device']);
	});

	it('starts over when the device moved to another collector', function () {
		$GLOBALS['rest_api_test_db']['row']  = ['disabled' => '', 'poller_id' => 3, 'total_polls' => 11];
		$GLOBALS['rest_api_test_db']['cell'] = '1500';

		expect(rest_api_op_device_poll(5, [], ['device_id' => 12, 'collector' => 2, 'polls' => 10, 'requested' => 1000]))->toBeNull();
		expect(json_decode(end($GLOBALS['rest_api_test_sql'])[1][0], true))->toBe(['device_id' => 12, 'collector' => 3, 'polls' => 11, 'requested' => 1500]);
	});

	it('fails when the device is deleted or disabled before it is collected', function () {
		$GLOBALS['rest_api_test_db']['row'] = [];

		expect(rest_api_test_write_error(fn () => rest_api_op_device_poll(5, [], ['device_id' => 12]))->status)->toBe(404);

		$GLOBALS['rest_api_test_db']['row'] = ['disabled' => 'on', 'poller_id' => 1, 'total_polls' => 1];

		expect(rest_api_test_write_error(fn () => rest_api_op_device_poll(5, [], ['device_id' => 12]))->reason)->toBe('DEVICE_DISABLED');
	});
});

describe('a tree item Cacti did not add', function () {
	it('is a conflict only when the item is there, and can be retried otherwise', function () {
		$state = &rest_api_request_state();
		$seen  = [];

		foreach (['12', false] as $found) {
			$GLOBALS['rest_api_test_db']['cell'] = $found;

			rest_api_request_committed();

			$e      = rest_api_tree_item_error(1, 2, 30, 0, 0, '');
			$seen[] = [$e->status, $e->reason, $state['committed']];
		}

		$state['committed'] = false;

		expect($seen)->toBe([[409, 'ALREADY_EXISTS', true], [409, 'CONCURRENT_UPDATE', false]]);
	});
});
