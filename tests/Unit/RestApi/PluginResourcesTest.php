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
 * The bootstrap enables two plugins: "testplugin", which publishes one
 * resource through the restapi_resources hook, and "backup", which has
 * built-in support (its table columns come from the information_schema stub).
 */

beforeEach(function (): void {
	rest_api_test_reset();
	$GLOBALS['rest_api_test_settings']['rest_api_writes_enabled'] = 'on';
});

/**
 * The approval table changes made so far, one line each: the statement
 * and its parameters.
 *
 * @return array<int,string>
 */
function rest_api_test_approval_changes() : array {
	return array_map(fn (array $q): string => strtok(trim($q[0]), "\n") . ' ' . implode(',', $q[1]), $GLOBALS['rest_api_test_sql']);
}

describe('plugin resources', function () {
	it('records hook resources and serves them only once approved', function () {
		$all = rest_api_plugin_resources(true);

		expect($all)->toHaveKey('plugins/testplugin/boxes');
		expect($all['plugins/testplugin/boxes']['scope'])->toBe('plugin:testplugin');
		expect($all['plugins/testplugin/boxes']['schema'])->toBe('Testplugin.Boxes');
		expect($all['plugins/testplugin/boxes']['_approved'])->toBeFalse();
		expect(rest_api_plugin_resources())->not->toHaveKey('plugins/testplugin/boxes');
	});

	it('lists pending resources for an administrator whichever lookup runs first', function (string $order) {
		// The lookup is cached for the whole process, so each order needs its own.
		$code = 'require ' . var_export(dirname(__DIR__, 2) . '/fixtures/RestApi/bootstrap.php', true) . '; rest_api_test_reset();'
			. ($order === 'public first' ? ' rest_api_plugin_resources();' : '')
			. ' print json_encode([array_keys(rest_api_plugin_resources(true)), array_keys(rest_api_plugin_resources())]);';

		exec(escapeshellarg(PHP_BINARY) . ' -d xdebug.mode=off -r ' . escapeshellarg($code) . ' 2>&1', $output, $status);

		expect($status)->toBe(0);
		expect(json_decode(implode("\n", $output), true))->toBe([['plugins/testplugin/boxes'], []]);
	})->with(['admin first', 'public first']);

	it('serves built-in resources of enabled plugins, fitted to the installed schema', function () {
		$all = rest_api_builtin_resources(true);

		expect($all)->toHaveKey('plugins/backup/backups');
		expect($all['plugins/backup/backups']['_reason'])->toBe('');
		expect(rest_api_builtin_resources())->toHaveKey('plugins/backup/backups');
		expect(rest_api_registry())->toHaveKey('plugins/backup/backups');
	});

	it('carries an approval saved before the camelCase rename over to the current id', function () {
		$approvals = rest_api_plugin_resource_approvals([
			['plugin' => 'foo', 'resource' => 'boxes', 'fingerprint' => 'fp', 'approved' => 'on', 'approved_fp' => 'fp', 'last_error' => ''],
			['plugin' => 'foo', 'resource' => 'dhcp-leases', 'fingerprint' => 'fp', 'approved' => 'on', 'approved_fp' => 'fp', 'last_error' => ''],
		]);

		expect(array_keys($approvals))->toBe(['foo/boxes', 'foo/dhcpLeases']);
		expect([$approvals['foo/dhcpLeases']['resource'], $approvals['foo/dhcpLeases']['approved']])->toBe(['dhcpLeases', 'on']);
		expect(rest_api_test_approval_changes())->toBe(['UPDATE rest_api_plugin_resources dhcpLeases,foo,dhcp-leases']);
	});

	it('keeps the row under the current id and deletes the old one when both exist', function (string $legacy, string $current, int $approved_by) {
		$approvals = rest_api_plugin_resource_approvals([
			['plugin' => 'foo', 'resource' => 'fooBar', 'fingerprint' => 'fp', 'approved' => $current, 'approved_fp' => $current === 'on' ? 'fp' : '', 'approved_by' => $approved_by, 'last_error' => ''],
			['plugin' => 'foo', 'resource' => 'foo-bar', 'fingerprint' => 'fp', 'approved' => $legacy, 'approved_fp' => $legacy === 'on' ? 'fp' : '', 'approved_by' => 1, 'last_error' => ''],
		]);

		expect(array_keys($approvals))->toBe(['foo/fooBar']);
		expect([$approvals['foo/fooBar']['resource'], $approvals['foo/fooBar']['approved']])->toBe(['fooBar', $current]);
		expect(rest_api_test_approval_changes())->toBe(['DELETE FROM rest_api_plugin_resources foo,foo-bar']);
	})->with([
		'old approved, current never approved'  => ['on', '', 0],
		'old approved, current revoked'         => ['on', '', 1],
		'old unapproved, current approved'      => ['', 'on', 1],
	]);

	it('reads each table\'s columns with one query per connection', function () {
		$schema = rest_api_builtin_schema(['backups', 'rest_api_missing_table'], '');

		expect(array_keys($schema['backups']))->toContain('filename', 'backup_date');
		expect($schema['rest_api_missing_table'])->toBe([]);
	});
});

describe('OpenAPI document', function () {
	it('uses the shared paging, filtering and error contract for each advertised collection', function () {
		$spec = rest_api_openapi_spec(1);

		foreach (rest_api_user_resources(1) as $resource) {
			$path   = '/' . $resource['path'];
			$list   = $spec['paths'][$path]['get'];
			$params = array_column($list['parameters'], 'name');

			expect($params)->toContain('pageSize', 'pageToken', 'orderBy', 'readMask');

			foreach (rest_api_resource_fields($resource, 1) as $field) {
				if ($field['ops']) {
					expect($params)->toContain('filter');

					break;
				}
			}

			$schema = $resource['schema'] . 'List';
			expect($list['responses'][200]['content']['application/json']['schema']['$ref'])->toBe('#/components/schemas/' . $schema);
			expect($spec['components']['schemas'][$schema]['properties'])->toHaveKeys(['nextPageToken', 'totalSize', rest_api_json_name(rest_api_collection_key($resource))]);
			expect($list['responses'][400]['$ref'])->toBe('#/components/responses/Error');

			if (isset($spec['paths'][$path . '/{id}']['patch'])) {
				$update = $spec['paths'][$path . '/{id}']['patch'];
				expect(array_column($update['parameters'], 'name'))->toContain('If-Match');
				expect($update['responses'])->toHaveKeys([409, 412]);
			}
		}
	});

	it('projects read-only and scoped contracts without changing resource identifiers', function () {
		$GLOBALS['rest_api_test_denied_realms'] = [REST_API_REALM_EDIT, 3];
		$spec                                  = rest_api_openapi_spec(9010);

		foreach ($spec['paths'] as $path => $methods) {
			// Sync is a read with a client inventory in the request body.
			expect(array_keys($methods))->toBe(str_ends_with($path, ':sync') ? ['post'] : ['get']);
		}

		$fields = $spec['components']['schemas']['Device']['properties'];
		expect($fields)->toHaveKeys(['name', 'id', 'etag'])->not->toHaveKey('statusLastError');
		expect(rest_api_proto_spec(9010))->not->toContain('rpc CreateDevice(', 'rpc DeleteOperation(', 'rpc CancelOperation(');
		expect(rest_api_openapi_spec(9010, 'devices')['paths'])->not->toHaveKeys(['/graphs', '/devices/{id}/graphs']);
	});

	it('omits nested writes and custom methods when changes are switched off', function () {
		$GLOBALS['rest_api_test_settings']['rest_api_writes_enabled'] = '';
		$paths                                                      = rest_api_openapi_spec(1)['paths'];

		expect($paths['/trees/{id}/items'])->not->toHaveKey('post');
		expect($paths)->not->toHaveKey('/devices/{id}:disable');
		expect(rest_api_proto_spec(1))->not->toContain('rpc UpdateDevice(');
	});

	it('describes core, built-in plugin and meta paths for the caller', function () {
		$spec = rest_api_openapi_spec(1);

		expect($spec['openapi'])->toBe('3.1.0');
		expect($spec['info']['description'])->toContain('pageSize')->toContain('google.rpc.Status')->toContain('lowerCamelCase');
		expect($spec['paths'])->toHaveKeys(['/devices', '/devices/{id}', '/devices/{id}/graphs', '/plugins/backup/backups', '/me', '/restapi.proto']);
		expect($spec['paths'])->toHaveKeys(['/graphs/{id}:render', '/graphs/{id}:export', '/graphs/{id}:listColumns', '/graphTemplates/{id}:listColumns']);
		expect($spec['paths'])->not->toHaveKey('/graphs/{id}/image');
		expect($spec['paths']['/restapi.proto']['get']['responses']['200']['content'])->toHaveKey('text/plain');
		expect($spec['paths']['/devices/{id}']['get']['responses']['200']['content']['application/json']['schema'])->toBe(['$ref' => '#/components/schemas/Device']);
		expect(array_column($spec['paths']['/devices/{id}']['get']['parameters'], 'name'))->toBe(['id', 'readMask']);
		expect(array_keys($spec['components']['schemas']['DeviceList']['properties']))->toBe(['devices', 'nextPageToken', 'totalSize']);
		expect(array_keys($spec['components']['schemas']['DataSourceList']['properties'])[0])->toBe('dataSources');
		expect(array_key_first($spec['components']['schemas']['Device']['properties']))->toBe('name');
		expect($spec['components']['schemas']['Device']['properties'])->toHaveKey('hostTemplateId')->not->toHaveKey('host_template_id');
		expect($spec['components']['schemas']['DeviceTemplate']['properties'])->toHaveKey('displayName')->not->toHaveKey('_links');
		expect($spec['components']['schemas']['Status']['properties']['error']['properties']['details']['items']['properties'])->toHaveKeys(['fieldViolations', 'resourceType', 'retryDelay']);
		expect($spec['components']['responses']['Error']['content'])->toHaveKey('application/json');
		expect($spec['components']['schemas']['Status']['properties']['error']['required'])->toBe(['code', 'message', 'status', 'details']);

		$tags = array_column($spec['tags'], 'description', 'name');

		expect($tags['Backup'])->toBe('Data of the backup plugin (built-in support).');
	});

	it('describes nested Gets, the plugins collection with text ids and the caller\'s keys', function () {
		$spec = rest_api_openapi_spec(1);

		$nested = $spec['paths']['/devices/{id}/graphs/{childId}']['get'];

		expect(array_column($nested['parameters'], 'name'))->toBe(['id', 'childId', 'readMask']);
		expect($nested['responses']['200']['content']['application/json']['schema'])->toBe(['$ref' => '#/components/schemas/Graph']);
		expect($spec['paths'])->toHaveKeys(['/plugins', '/plugins/{id}', '/keys', '/keys/{id}']);
		expect($spec['paths']['/plugins/{id}']['get']['parameters'][0]['schema'])->toBe(['type' => 'string', 'pattern' => '^[a-z0-9_]{1,64}$']);
	});

	it('resolves every referenced schema, and keeps write-only credentials out of what is read', function () {
		$spec = rest_api_openapi_spec(1);
		$json = (string) json_encode($spec, JSON_UNESCAPED_SLASHES);

		preg_match_all('~"#/components/(schemas|responses)/([^"]+)"~', $json, $refs, PREG_SET_ORDER);

		expect($refs)->not->toBeEmpty();

		foreach ($refs as [, $kind, $name]) {
			expect($spec['components'][$kind])->toHaveKey($name);
		}

		expect(array_keys($spec['components']['schemas']['DeviceList']['properties']))->toBe(['devices', 'nextPageToken', 'totalSize']);

		// the response body sends the document as it is: no renaming, no scrubbing
		expect(json_decode(rest_api_response_body($spec, false), true))->toBe(json_decode($json, true));

		$create = $spec['paths']['/devices']['post']['requestBody']['content']['application/json']['schema']['properties'];

		expect($create['snmpCommunity'])->toMatchArray(['type' => 'string', 'writeOnly' => true]);
		expect($spec['components']['schemas']['Device']['properties'])->not->toHaveKey('snmpCommunity');
	});

	it('describes Create, Update, Delete, custom methods and operations', function () {
		$spec    = rest_api_openapi_spec(1);
		$devices = $spec['paths']['/devices'];
		$device  = $spec['paths']['/devices/{id}'];

		expect($devices['post']['requestBody']['content']['application/json']['schema']['required'])->toBe(['description', 'hostname']);
		expect(array_column($devices['post']['parameters'], 'name'))->toBe(['Idempotency-Key', 'requestId', 'validateOnly']);
		expect($devices['post']['responses'])->toHaveKeys(['200', '403', '409']);

		expect(array_column($device['patch']['parameters'], 'name'))->toBe(['id', 'updateMask', 'If-Match', 'Idempotency-Key', 'requestId', 'validateOnly']);
		expect($device['patch']['requestBody']['content']['application/json']['schema']['properties'])->toHaveKeys(['etag', 'hostTemplateId', 'snmpCommunity']);
		expect($spec['paths']['/trees/{id}/items']['post']['requestBody'])->toBeArray();
		expect($spec['paths']['/treeItems/{id}']['patch']['requestBody']['content']['application/json']['schema']['properties'])->not->toHaveKey('parentId');
		expect($device['patch']['responses'])->toHaveKey('412');
		expect(array_column($device['delete']['parameters'], 'name'))->toContain('force')->toContain('etag');
		expect($device['delete']['responses']['200']['content']['application/json']['schema'])->toBe(['$ref' => '#/components/schemas/Empty']);

		expect($spec['paths']['/devices/{id}:reindex']['post']['responses']['200']['content']['application/json']['schema'])->toBe(['$ref' => '#/components/schemas/Operation']);
		expect($spec['paths']['/devices/{id}:disable']['post']['responses']['200']['content']['application/json']['schema'])->toBe(['$ref' => '#/components/schemas/Device']);
		expect($spec['paths']['/trees/{id}/items']['post']['requestBody']['content']['application/json']['schema']['properties'])->not->toHaveKey('treeId')->toHaveKey('title');
		expect($spec['paths']['/keys']['post']['responses']['200']['content']['application/json']['schema'])->toBe(['$ref' => '#/components/schemas/KeyCreated']);
		expect($spec['components']['schemas']['KeyCreated'])->toMatchArray(['additionalProperties' => false]);
		expect($spec['components']['schemas']['KeyCreated']['properties']['key'])->toMatchArray(['type' => 'string', 'readOnly' => true]);
		expect($spec['components']['schemas']['KeyCreated']['properties'])->toHaveKeys(array_keys($spec['components']['schemas']['Key']['properties']));
		expect($spec['components']['schemas']['Key']['properties'])->not->toHaveKey('key');
		expect($spec['paths'])->toHaveKeys(['/sites:sync', '/devices:sync']);
		expect($spec['paths']['/sites']['post']['responses']['200']['content']['application/json']['schema']['anyOf'][0])->toBe(['$ref' => '#/components/schemas/Site']);
		expect($spec['paths']['/graphs/{id}'])->toHaveKey('delete')->not->toHaveKey('patch');
		expect($spec['paths']['/dataTemplates'])->not->toHaveKey('post');

		expect($spec['components']['schemas']['Device']['properties']['etag'])->toMatchArray(['readOnly' => true]);
		expect($spec['components']['schemas']['Operation']['properties'])->toHaveKeys(['name', 'metadata', 'done', 'error', 'response']);
		expect($spec['paths']['/operations/{id}:cancel']['post']['responses']['200']['content']['application/json']['schema'])->toBe(['$ref' => '#/components/schemas/Empty']);
		expect($spec['info']['description'])->toContain('Idempotency-Key')->toContain('If-Match');
	});
});

describe('protobuf description', function () {
	it('gives a List-only collection no Get method or resource name', function () {
		$res = rest_api_normalize_resource([
			'name'   => 'interfaces',
			'path'   => 'plugins/x/interfaces',
			'scope'  => 'plugin:x',
			'plugin' => 'x',
			'schema' => 'X.Interface',
			'item'   => false,
			'fields' => ['host_id' => ['type' => 'int'], 'name' => ['type' => 'string']],
		]);

		$proto = rest_api_proto_document(['plugins/x/interfaces' => $res], 1);

		expect($proto)->toContain('rpc ListXInterfaces(ListXInterfacesRequest) returns (ListXInterfacesResponse)')
			->toContain("message XInterface {\n  optional int64 host_id = 2;")
			->toContain('optional string display_name = 3;')
			->not->toContain('rpc GetXInterface')
			->not->toContain('google.api.resource) =');
	});

	it('lists the AIP-160 comparators of each field in the column reference', function () {
		$devices = array_column(rest_api_column_reference(1), null, 'path')['/devices'];
		$fields  = array_column($devices['fields'], 'filters', 'name');

		expect($fields['status'])->toBe(['=', '!=', '>', '>=', '<', '<=', ':*']);
		expect($fields['description'])->toBe(['=', '!=', ':', ':*']);
		expect($fields['notes'] ?? [])->toBe([]);
		expect($fields)->toHaveKey('hostTemplateId');
		expect($devices['default_sort'])->toBe('description');
	});

	it('describes the caller\'s collections as a proto3 service with HTTP bindings', function () {
		$proto = rest_api_proto_spec(1);

		expect($proto)->toContain('syntax = "proto3";')
			->toContain('package cacti.restapi.v1;')
			->toContain('service CactiApi {')
			->toContain("rpc ListDevices(ListDevicesRequest) returns (ListDevicesResponse) {\n    option (google.api.http) = { get: \"/v1/devices\" };")
			->toContain('rpc GetDevice(GetDeviceRequest) returns (Device) {')
			->toContain('get: "/v1/{name=devices/*}"')
			->toContain('get: "/v1/{parent=devices/*}/graphs"')
			->toContain('rpc RenderGraph(RenderGraphRequest) returns (google.api.HttpBody)')
			->toContain('get: "/v1/{name=graphs/*}:render"')
			->toMatch('/message RenderGraphRequest \{\n  string name = 1 \[.*?\];\n(  \/\/ .*\n)?  string format = 2;\n(  \/\/ .*\n)?  int32 width = 3;\n(  \/\/ .*\n)?  int32 height = 4;\n(  \/\/ .*\n)?  bool legend = 5;\n(  \/\/ .*\n)?  string timespan = 6;\n(  \/\/ .*\n)?  string anchor = 7;\n(  \/\/ .*\n)?  string start = 8;\n(  \/\/ .*\n)?  string end = 9;\n(  \/\/ .*\n)?  int32 rra_id = 10;\n\}/s')
			->toMatch('/message ExportGraphRequest \{.*?string columns = 2;.*?string format = 3;.*?string timespan = 4;.*?int32 rra_id = 8;\n\}/s')
			->toMatch('/message ListGraphColumnsRequest \{\n  string name = 1 \[[^\]]*\];\n\}/')
			->toContain('get: "/v1/{name=graphTemplates/*}:listColumns"')
			->toContain('get: "/v1/plugins/backup/backups"')
			->toContain('pattern: "devices/{device}"')
			->toContain('string name = 1 [(google.api.field_behavior) = IDENTIFIER];')
			->toContain("repeated Device devices = 1;\n  string next_page_token = 2;\n  int32 total_size = 3;")
			->toContain('optional string display_name = 3;')
			->toContain('optional google.protobuf.Timestamp last_updated = ')
			->toContain('rpc GetMe(google.protobuf.Empty) returns (google.protobuf.Struct)');
	});

	it('describes changes as Create, Update, Delete, custom and Operations rpcs', function () {
		$proto = rest_api_proto_spec(1);

		expect($proto)->toContain("rpc CreateDevice(CreateDeviceRequest) returns (Device) {\n    option (google.api.http) = {\n      post: \"/v1/devices\"\n      body: \"device\"")
			->toContain('rpc UpdateDevice(UpdateDeviceRequest) returns (Device)')
			->toContain('patch: "/v1/{device.name=devices/*}" body: "device"')
			->toContain("message DeleteDeviceRequest {\n  string name = 1 [")
			->toContain('bool force = 3;')
			->toContain("rpc ReindexDevice(ReindexDeviceRequest) returns (google.longrunning.Operation) {\n    option (google.api.http) = { post: \"/v1/{name=devices/*}:reindex\" body: \"*\" };\n    option (google.longrunning.operation_info) = {\n      response_type: \"Device\"")
			->toContain('rpc DisableDevice(DisableDeviceRequest) returns (Device)')
			->toContain('additional_bindings { post: "/v1/{parent=trees/*}/items" body: "tree_item" }')
			->toContain('optional string snmp_community = ')
			->toContain('[(google.api.field_behavior) = INPUT_ONLY]')
			->toContain('optional string description = 3 [(google.api.field_behavior) = REQUIRED];')
			->toContain('[(google.api.field_behavior) = OUTPUT_ONLY]')
			->toContain('(google.api.field_behavior) = IMMUTABLE')
			->toContain('string etag = ')
			->toContain('rpc GetOperation(google.longrunning.GetOperationRequest) returns (google.longrunning.Operation)')
			->toContain("rpc ListOperations(ListOperationsRequest) returns (ListOperationsResponse) {\n    option (google.api.http) = { get: \"/v1/operations\" };")
			->toContain("message ListOperationsResponse {\n  repeated google.longrunning.Operation operations = 1;\n  string next_page_token = 2;\n  int32 total_size = 3;\n}")
			->toContain("message ListOperationsRequest {\n  // AIP-160 filter.\n  string filter = 1;")
			->not->toContain('google.longrunning.ListOperationsResponse')
			->toContain('rpc CancelOperation(google.longrunning.CancelOperationRequest) returns (google.protobuf.Empty)')
			->toContain('message OperationMetadata {')
			->toContain('import "google/longrunning/operations.proto";')
			->toMatch('/message Key \{.*?\n  optional string key = \d+ \[\(google\.api\.field_behavior\) = OUTPUT_ONLY\];\n\}/s')
			->toContain("  // The new API key. Shown this once; store it safely. Set only in the answer to\n  // Create.\n  optional string key = ")
			->not->toContain('message Operation {')
			->not->toContain('rpc CreateGraphTemplate');

		// only the key carries a member set by Create alone
		expect(substr_count($proto, 'Set only in the answer to'))->toBe(1);
	});

	it('binds a child\'s Get and custom methods to its parents as well', function () {
		$devices = rest_api_normalize_resource(rest_api_core_resources()['devices']);
		$alone   = rest_api_proto_document(['devices' => $devices], 1);

		// children the caller cannot see get no List rpc and no nested binding
		expect($alone)->toContain('rpc ReindexDevice')->toContain('message OperationMetadata {')
			->not->toContain('rpc ListOperations')->not->toContain('rpc ListGraphsOfDevice')->not->toContain('additional_bindings');

		$proto = rest_api_proto_spec(1);

		expect($proto)->toContain("pattern: \"graphs/{graph}\"\n    pattern: \"devices/{device}/graphs/{graph}\"")
			->toContain("get: \"/v1/{name=graphs/*}\"\n      additional_bindings { get: \"/v1/{name=devices/*/graphs/*}\" }")
			->toContain('additional_bindings { get: "/v1/{name=devices/*/graphs/*}:render" }')
			->toContain('additional_bindings { get: "/v1/{name=dataTemplates/*/dataSources/*}" }')
			->toContain('repeated DataSource data_sources = 1;');
	});

	it('builds safe identifiers and maps every field type', function () {
		expect(rest_api_proto_camel('graphTemplates'))->toBe('GraphTemplates');
		expect(rest_api_proto_camel('Thold.Threshold'))->toBe('TholdThreshold');
		expect(rest_api_proto_camel('3d-models'))->toBe('R3dModels');
		expect(array_map('rest_api_proto_type', ['int', 'float', 'bool', 'datetime', 'string']))->toBe(['int64', 'double', 'bool', 'google.protobuf.Timestamp', 'string']);
		expect(rest_api_proto_comment(''))->toBe('');
		expect(rest_api_proto_comment('a */ b', '  '))->toBe("  // a * / b\n");
	});

	it('keeps message and method names unique across plugins', function () {
		[$names, $plurals] = rest_api_proto_names([
			'devices'           => ['schema' => 'Device', 'plugin' => '', 'name' => 'devices'],
			'plugins/a/devices' => ['schema' => 'Device', 'plugin' => 'a', 'name' => 'devices'],
			'plugins/b/x'       => ['schema' => 'Device', 'plugin' => '', 'name' => 'devices'],
		]);

		expect($names)->toBe(['devices' => 'Device', 'plugins/a/devices' => 'DeviceX', 'plugins/b/x' => 'DeviceXX']);
		expect($plurals)->toBe(['devices' => 'Devices', 'plugins/a/devices' => 'ADevices', 'plugins/b/x' => 'DevicesX']);
	});
});

describe('SQL resources', function () {
	it('selects only the requested fields and counts the matches', function () {
		$GLOBALS['rest_api_test_db']['assoc'] = [['id' => '4', 'display_name' => 'Cisco Router']];
		$GLOBALS['rest_api_test_db']['cell']  = '1';

		$result = rest_api_run_query(rest_api_resource('deviceTemplates'), 1, ['read_mask' => 'id,display_name']);

		expect($result['total'])->toBe(1);
		expect($result['data'][0])->toBe(['name' => 'deviceTemplates/4', 'id' => 4, 'display_name' => 'Cisco Router']);
	});

	it('turns a failed query into a 500 error', function () {
		$GLOBALS['rest_api_test_db']['assoc'] = false;

		expect(fn () => rest_api_run_query(rest_api_resource('deviceTemplates'), 1, []))
			->toThrow(Rest_Api_Error::class, 'The query could not be completed');
	});
});

describe('user limits', function () {
	it('uses a per user override when one exists', function () {
		$GLOBALS['rest_api_test_db']['row'] = ['rpm' => '30', 'burst' => '0'];

		expect(rest_api_user_limits(7))->toBe(['rpm' => 30, 'burst' => 30, 'override' => true]);
	});

	it('falls back to the system defaults', function () {
		$limits = rest_api_user_limits(7);

		expect($limits['override'])->toBeFalse();
		expect($limits['rpm'])->toBeGreaterThan(0);
	});
});

describe('beside the REST API plugin', function () {
	it('declares no class of the plugin until a plugin handler runs', function () {
		$code = 'require ' . var_export(dirname(__DIR__, 2) . '/fixtures/RestApi/bootstrap.php', true) . ';'
			. 'print json_encode([class_exists("RestApiError", false), class_exists("RestApiContext", false)]);'
			. 'rest_api_context_alias(); rest_api_context_alias();'
			. '$handler = function (RestApiContext $ctx): int { return $ctx->userId(); };'
			. 'print $handler(new Rest_Api_Context(7, [], []));';

		exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1', $output, $status);

		expect([$status, implode('', $output)])->toBe([0, '[false,false]7']);
	});
});

describe('remote data collectors', function () {
	it('receive the API files and load none of them to poll', function () {
		$root   = dirname(__DIR__, 3);
		$poller = (string) file_get_contents($root . '/poller.php');

		expect((string) file_get_contents($root . '/lib/poller.php'))->toMatch("/'api'\\s+=> \\['recursive' => true/");
		expect(strpos($poller, 'api/include/rest/loader.php'))->toBeGreaterThan(strpos($poller, 'rrdcheck_poller_bottom();'));
	});
});

describe('changes from the web pages', function () {
	it('are refused on a data collector that lost the main server, and new keys while the API is off', function (int $poller, string $connection, string $enabled, array $blocked) {
		$config = $GLOBALS['config'];

		$GLOBALS['config']['poller_id']                 = $poller;
		$GLOBALS['config']['connection']                = $connection;
		$GLOBALS['rest_api_test_settings']['api_enabled'] = $enabled;

		$seen = array_values(array_filter(['create', 'renew', 'revoke'], function (string $action): bool {
			return rest_api_change_blocked($action) !== '';
		}));

		$GLOBALS['config'] = $config;

		expect($seen)->toBe($blocked);
	})->with([
		'main server'                 => [1, 'online', 'on', []],
		'connected collector'         => [2, 'online', 'on', []],
		'collector on its own'        => [2, 'recovery', 'on', ['create', 'renew', 'revoke']],
		'main server, API turned off' => [1, 'online', '', ['create', 'renew']],
	]);
});

describe('approving a plugin resource', function () {
	it('holds for the definition shown and is logged only when it happened', function () {
		$GLOBALS['rest_api_test_affected'] = [0, 1];

		$stale = rest_api_resource_review(true, 'example', 'items', 'old', 1);
		$logs  = count($GLOBALS['rest_api_test_log']);
		$fresh = rest_api_resource_review(true, 'example', 'items', 'new', 1);

		expect([$stale, $logs, $fresh, count($GLOBALS['rest_api_test_log'])])->toBe([false, 0, true, 1]);
		expect(end($GLOBALS['rest_api_test_sql'])[0])->toContain('AND fingerprint = ?');
		expect(end($GLOBALS['rest_api_test_sql'])[1])->toBe([1, 'example', 'items', 'new']);
	});

	it('is withdrawn whatever the definition looks like now', function () {
		$GLOBALS['rest_api_test_affected'] = [1];

		expect(rest_api_resource_review(false, 'example', 'items', '', 1))->toBeTrue();
		expect(end($GLOBALS['rest_api_test_sql'])[1])->toBe([1, 'example', 'items']);
		expect($GLOBALS['rest_api_test_log'])->toHaveCount(1);
	});
});
