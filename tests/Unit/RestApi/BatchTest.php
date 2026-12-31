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
 * Route a batch of changes and read one of its items.
 *
 * @param string $path    Path, such as devices:batchUpdate.
 * @param mixed  $request Batch item.
 *
 * @return array{route:array<string,mixed>,body:array<string,mixed>,params:array<string,mixed>}
 */
function rest_api_test_batch_item(string $path, mixed $request) : array {
	$route = rest_api_route([$path], 'POST');

	return rest_api_batch_item($route, rest_api_write_definition($route['res']) ?? [], $request);
}

/**
 * The error a call throws.
 *
 * @param callable $fn Call.
 *
 * @return Rest_Api_Error
 */
function rest_api_test_batch_error(callable $fn) : Rest_Api_Error {
	try {
		$fn();
	} catch (Rest_Api_Error $e) {
		return $e;
	}

	throw new RuntimeException('expected a Rest_Api_Error');
}

/**
 * A delete handler that breaks for one device.
 *
 * @param int $id Device.
 *
 * @return void
 */
function rest_api_test_batch_delete(int $id) : void {
	if ($id === 13) {
		throw new RuntimeException('broken');
	}
}

describe('batch routes', function () {
	it('routes each method with the cost of one item', function (string $http, string $path, string $type, int $cost, string $label) {
		expect(rest_api_route([$path], $http))->type->toBe($type)->cost->toBe($cost)->label->toBe($label);
	})->with([
		['GET', 'devices:batchGet', 'batch-get', 1, '/devices:batchGet'],
		['GET', 'graphs:batchExport', 'batch-export', 5, '/graphs:batchExport'],
		['POST', 'devices:batchCreate', 'batch-create', 5, 'POST /devices:batchCreate'],
		['POST', 'treeItems:batchUpdate', 'batch-update', 5, 'POST /treeItems:batchUpdate'],
		['POST', 'graphs:batchDelete', 'batch-delete', 5, 'POST /graphs:batchDelete'],
	]);

	it('refuses a method the collection or HTTP verb does not have', function (string $http, string $path, int $status, string $reason) {
		$e = rest_api_test_batch_error(function () use ($http, $path) {
			rest_api_route([$path], $http);
		});

		expect([$e->status, $e->reason])->toBe([$status, $reason]);
	})->with([
		'a change sent as a read'                => ['GET', 'devices:batchDelete', 405, 'METHOD_NOT_ALLOWED'],
		'a read sent as a change'                => ['POST', 'devices:batchGet', 405, 'METHOD_NOT_ALLOWED'],
		'an export of something else'            => ['GET', 'devices:batchExport', 404, 'UNKNOWN_METHOD'],
		'keys, whose secret is shown only once'  => ['POST', 'keys:batchCreate', 404, 'UNKNOWN_METHOD'],
		'a collection nothing can be created in' => ['POST', 'dataTemplates:batchCreate', 404, 'UNKNOWN_METHOD'],
		'operations'                             => ['GET', 'operations:batchGet', 404, 'UNKNOWN_METHOD'],
	]);

	it('costs as much as its items, each one', function (string $ids, float $cost) {
		rest_api_query_params(['ids' => $ids]);

		expect(rest_api_batch_cost(rest_api_route(['graphs:batchExport'], 'GET')))->toBe($cost);

		rest_api_query_params([]);
	})->with([['1', 5.0], ['1,2,3', 15.0], ['1,2,3,4,5,6,7,8,9', 45.0]]);

	it('leaves the cost of other requests alone', function () {
		expect(rest_api_batch_cost(rest_api_route(['graphs'], 'GET')))->toBe(1.0);
	});
});

describe('batch ids', function () {
	it('reads each id once, in order', function () {
		expect(rest_api_batch_ids((array) rest_api_resource('devices'), '3, 1,3,2', 100))->toBe([3, 1, 2]);
	});

	it('refuses a missing, malformed or oversized list', function (mixed $ids, string $reason) {
		expect(rest_api_test_batch_error(function () use ($ids) {
			rest_api_batch_ids((array) rest_api_resource('devices'), $ids, 3);
		})->reason)->toBe($reason);
	})->with([['', 'REQUIRED_FIELD'], [['1'], 'REQUIRED_FIELD'], ['1,x', 'INVALID_RESOURCE_ID'], ['1,2,3,4', 'BATCH_TOO_LARGE']]);
});

describe('batch items', function () {
	it('takes the object of a Create from its member', function () {
		$item = rest_api_test_batch_item('treeItems:batchCreate', ['treeItem' => ['treeId' => 1, 'title' => 'x']]);

		expect($item['route']['type'])->toBe('create');
		expect($item['body'])->toBe(['treeId' => 1, 'title' => 'x']);
	});

	it('takes the id of an Update from the name of its object', function () {
		$item = rest_api_test_batch_item('devices:batchUpdate', ['device' => ['name' => 'devices/12', 'notes' => 'x', 'etag' => 'e'], 'updateMask' => 'notes']);

		expect([$item['route']['type'], $item['route']['id'], $item['params']])->toBe(['update', 12, ['update_mask' => 'notes']]);
		expect($item['body']['etag'])->toBe('e');
	});

	it('gives a Delete its parameters as text, as in a query string', function () {
		$item = rest_api_test_batch_item('devices:batchDelete', ['name' => 'devices/12', 'etag' => 'e', 'force' => false]);

		expect([$item['route']['type'], $item['route']['id'], $item['params'], $item['body']])->toBe(['delete', 12, ['etag' => 'e', 'force' => 'false'], []]);
	});

	it('refuses an item it cannot read', function (string $path, mixed $request, string $reason) {
		expect(rest_api_test_batch_error(function () use ($path, $request) {
			rest_api_test_batch_item($path, $request);
		})->reason)->toBe($reason);
	})->with([
		'not an object'          => ['devices:batchCreate', 5, 'INVALID_VALUE'],
		'unknown member'         => ['devices:batchCreate', ['device' => [], 'parent' => 'sites/1'], 'UNKNOWN_FIELD'],
		'its own retry key'      => ['devices:batchCreate', ['device' => [], 'requestId' => 'abcdefgh'], 'UNKNOWN_FIELD'],
		'no object'              => ['devices:batchCreate', [], 'REQUIRED_FIELD'],
		'no name'                => ['devices:batchUpdate', ['device' => ['notes' => 'x']], 'REQUIRED_FIELD'],
		'name of something else' => ['devices:batchDelete', ['name' => 'graphs/12'], 'REQUIRED_FIELD'],
		'name without a number'  => ['devices:batchDelete', ['name' => 'devices/x'], 'INVALID_RESOURCE_ID'],
		'etag that is not text'  => ['devices:batchDelete', ['name' => 'devices/1', 'etag' => 5], 'INVALID_VALUE'],
	]);
});

describe('a batch of changes', function () {
	it('is refused as a whole when it cannot be read', function (array $body, string $if_match, string $reason) {
		$route                    = rest_api_route(['devices:batchDelete'], 'POST');
		$_SERVER['HTTP_IF_MATCH'] = $if_match;

		$e = rest_api_test_batch_error(function () use ($route, $body) {
			rest_api_batch_write($route, rest_api_write_definition($route['res']) ?? [], ['user_id' => 1], $body);
		});

		unset($_SERVER['HTTP_IF_MATCH']);

		expect([$e->status, $e->reason])->toBe([400, $reason]);
	})->with([
		'no requests'       => [[], '', 'REQUIRED_FIELD'],
		'empty requests'    => [['requests' => []], '', 'REQUIRED_FIELD'],
		'not a list'        => [['requests' => ['name' => 'devices/1']], '', 'REQUIRED_FIELD'],
		'another member'    => [['requests' => [[]], 'force' => true], '', 'UNKNOWN_FIELD'],
		'too many'          => [['requests' => array_fill(0, 51, [])], '', 'BATCH_TOO_LARGE'],
		'an If-Match guard' => [['requests' => [[]]], '"abc"', 'INVALID_VALUE'],
	]);

	it('reports an item it cannot read and goes on', function () {
		$route = rest_api_route(['devices:batchDelete'], 'POST');
		$data  = rest_api_batch_write($route, rest_api_write_definition($route['res']) ?? [], ['user_id' => 1], ['requests' => [[], 5]]);

		expect([$data['success_count'], $data['failure_count'], array_column($data['results'], 'status')])->toBe([0, 2, [400, 400]]);
	});

	it('keeps its retry key once an item was changed, whatever the later ones do', function () {
		$state = &rest_api_request_state();

		rest_api_request_committed();

		$state['changed'] = true;

		rest_api_request_committed(false);

		$kept = $state['committed'];

		$state['changed'] = false;

		rest_api_request_committed(false);

		expect([$kept, $state['committed']])->toBe([true, false]);
	});

	it('keeps a stored answer it cannot take apart', function () {
		$route = rest_api_route(['devices:batchDelete'], 'POST');

		expect(rest_api_batch_replay_body($route, [], 1, '{"error":{}}'))->toBe('{"error":{}}');
	});
});

describe('batch methods in the descriptions', function () {
	it('are the ones that can be called', function () {
		$GLOBALS['rest_api_test_settings']['rest_api_writes_enabled'] = 'on';

		$paths = rest_api_openapi_spec(1)['paths'];

		expect($paths)->toHaveKeys(['/devices:batchGet', '/devices:batchCreate', '/devices:batchUpdate', '/devices:batchDelete', '/graphs:batchExport', '/keys:batchDelete']);
		expect($paths)->not->toHaveKey('/keys:batchCreate');
		expect($paths)->not->toHaveKey('/operations:batchGet');

		foreach ($paths as $path => $verbs) {
			if (str_contains($path, ':batch')) {
				expect(rest_api_route(explode('/', trim($path, '/')), strtoupper((string) array_key_first($verbs)))['type'])->toStartWith('batch-');
			}
		}

		$item = $paths['/treeItems:batchUpdate']['post']['requestBody']['content']['application/json']['schema']['properties']['requests']['items'];

		expect(array_keys($item['properties']))->toBe(['treeItem', 'updateMask']);
		expect($item['properties']['treeItem']['required'])->toBe(['name']);
	});

	it('are in the protobuf description with the same members', function () {
		$GLOBALS['rest_api_test_settings']['rest_api_writes_enabled'] = 'on';

		expect(rest_api_proto_spec(1))
			->toContain('post: "/v1/devices:batchCreate" body: "*"')
			->toContain('get: "/v1/graphs:batchExport"')
			->toContain('repeated UpdateTreeItemRequest requests = 1')
			->toContain('TreeItem tree_item = 3;')
			->not->toContain('BatchCreateKeys');
	});
});

describe('batches end to end on stubbed queries', function () {
	it('charges a batch of changes at least one change', function () {
		expect(rest_api_batch_cost(rest_api_route(['devices:batchDelete'], 'POST')))->toBe(5.0);
	});

	it('refuses only a batch that could never be paid, and says what could', function (string $type, float $cost, int $burst, ?string $limit) {
		$GLOBALS['rest_api_test_db']['row'] = ['rpm' => '600', 'burst' => (string) $burst, 'blocked' => ''];

		$e = rest_api_batch_refusal(['type' => $type, 'cost' => 5] + rest_api_route(['devices:batchDelete'], 'POST'), 1, $cost);

		expect($e === null ? null : (string) $e->metadata['limit'])->toBe($limit);
	})->with([
		'within the limit'           => ['batch-delete', 30.0, 30, null],
		'more than the limit'        => ['batch-delete', 35.0, 30, '6'],
		'more than the method takes' => ['batch-export', 125.0, 120, '20'],
		'too many and affordable'    => ['batch-export', 105.0, 1000, '20'],
		'not even one item'          => ['batch-delete', 35.0, 4, null],
		'a request without batches'  => ['delete', 35.0, 30, null],
	]);

	it('refuses an object named twice and a name it does not know without repeating it', function () {
		$GLOBALS['rest_api_test_db']['assoc'] = [['id' => 12]];

		$write = ['fields' => [], 'delete' => 'rest_api_test_batch_delete'];
		$route = rest_api_route(['devices:batchDelete'], 'POST');
		$ctx   = ['user_id' => 1, 'key_id' => 1, 'username' => 'admin'];

		expect(fn () => rest_api_batch_write($route, $write, $ctx, ['requests' => [['name' => 'devices/12'], ['name' => 'devices/12']]]))
			->toThrow(Rest_Api_Error::class, 'devices/12 more than once');

		$data = rest_api_batch_write($route, $write, $ctx, ['requests' => [['name' => 'devices/12', 'pasted' => 1]]]);

		expect((string) json_encode($data))->not->toContain('pasted')->toContain('Allowed: name');

		$sites = rest_api_route(['sites:batchUpdate'], 'POST');
		$data  = rest_api_batch_write($sites, rest_api_write_definition($sites['res']) ?? [], $ctx, ['requests' => [['site' => ['name' => 'sites/12', 'pasted' => 1]]]]);

		expect((string) json_encode($data))->not->toContain('pasted')->toContain('Changeable fields: ');
	});

	it('gets the objects in the order asked for', function () {
		$GLOBALS['rest_api_test_db']['assoc'] = function (string $sql, array $params): array {
			return [['id' => end($params)]];
		};

		$data = rest_api_batch_get((array) rest_api_resource('graphTemplates'), 1, ['ids' => '9,4', 'read_mask' => 'id']);

		expect($data)->toBe(['graph_templates' => [['name' => 'graphTemplates/9', 'id' => 9], ['name' => 'graphTemplates/4', 'id' => 4]]]);
	});

	it('replaces a replayed object the caller may no longer read with an error', function () {
		$GLOBALS['rest_api_test_db']['assoc'] = [];

		$route = rest_api_route(['devices:batchUpdate'], 'POST');
		$body  = rest_api_batch_replay_body($route, rest_api_write_definition($route['res']) ?? [], 1, '{"results":[{"status":200,"device":{"id":12,"name":"devices/12","notes":"private"}},{"status":400,"error":{"code":400}}],"successCount":1,"failureCount":1}');
		$data  = json_decode($body, true);

		expect($body)->not->toContain('private');
		expect(array_column($data['results'], 'status'))->toBe([404, 400]);
		expect([$data['successCount'], $data['failureCount']])->toBe([0, 2]);
	});

	it('makes each change, and goes on after one that breaks', function () {
		$GLOBALS['rest_api_test_db']['assoc'] = [['id' => 12]];

		$write = ['fields' => [], 'delete' => 'rest_api_test_batch_delete'];
		$route = rest_api_route(['devices:batchDelete'], 'POST');
		$state = &rest_api_request_state();
		$data  = rest_api_batch_write($route, $write, ['user_id' => 1, 'key_id' => 1, 'username' => 'admin'], ['requests' => [['name' => 'devices/13'], ['name' => 'devices/12']]]);

		$kept = $state['changed'];

		$state['changed'] = $state['committed'] = false;

		expect($data['results'][0]['error']['details'][0]['reason'])->toBe('INTERNAL_ERROR');
		expect($data['results'][1])->toBe(['status' => 200]);
		expect([$data['success_count'], $data['failure_count'], $kept])->toBe([1, 1, true]);
	});
});
