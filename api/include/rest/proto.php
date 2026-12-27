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

/*
 * A proto3 description of the API, built per caller like openapi.json.
 * The HTTP API is the gRPC HTTP/JSON transcoding of this service: JSON
 * members carry each field's lowerCamelCase json_name, and the protobuf
 * names are accepted in requests too, so a gRPC gateway or a generated
 * client can be pointed at it. Field numbers follow the order of
 * the resource definition, not the caller's visible subset, so they do not
 * change from one user to another.
 */

/**
 * A proto identifier in UpperCamelCase.
 *
 * @param string $text Source text.
 *
 * @return string
 */
function rest_api_proto_camel(string $text) : string {
	$name = str_replace(' ', '', ucwords((string) preg_replace('/[^A-Za-z0-9]+/', ' ', $text)));

	return preg_match('/^[A-Za-z]/', $name) ? $name : 'R' . $name;
}

/**
 * Protobuf type of a field.
 *
 * @param string $type Field type.
 *
 * @return string
 */
function rest_api_proto_type(string $type) : string {
	return match ($type) {
		'int'      => 'int64',
		'float'    => 'double',
		'bool'     => 'bool',
		'datetime' => 'google.protobuf.Timestamp',
		default    => 'string',
	};
}

/**
 * A comment block, one // line per line of text.
 *
 * @param string $text   Text.
 * @param string $indent Indentation.
 *
 * @return string
 */
function rest_api_proto_comment(string $text, string $indent = '') : string {
	$out = '';

	foreach (explode("\n", wordwrap(trim(str_replace(["\r", '*/'], ['', '* /'], $text)), 76)) as $line) {
		$out .= $indent . '// ' . $line . "\n";
	}

	return $text === '' ? '' : $out;
}

/**
 * The List request message.
 *
 * @param string $name Message name.
 *
 * @return string
 */
function rest_api_proto_list_request(string $name) : string {
	return "message $name {\n" .
		"  // AIP-160 filter.\n  string filter = 1;\n" .
		"  // AIP-132 order: \"field desc, other\".\n  string order_by = 2;\n" .
		"  int32 page_size = 3;\n  string page_token = 4;\n" .
		"  // AIP-158 rows to skip.\n  int32 skip = 5;\n" .
		"  google.protobuf.FieldMask read_mask = 6;\n}\n\n";
}

/**
 * Unique message and List method names for each resource. Plugin
 * collections are prefixed with the plugin name; a clash still left is
 * resolved with a suffix.
 *
 * @param array<string,RestApiResource> $resources Resources keyed by path.
 *
 * @return array{0:array<string,string>,1:array<string,string>} Message names and plurals, keyed by path.
 */
function rest_api_proto_names(array $resources) : array {
	$used    = [];
	$names   = [];
	$plurals = [];

	foreach ($resources as $path => $res) {
		$base   = rest_api_proto_camel(str_replace('.', '', $res['schema']));
		$plural = rest_api_proto_camel(($res['plugin'] !== '' ? $res['plugin'] . '-' : '') . $res['name']);

		while (isset($used[$base])) {
			$base .= 'X';
		}

		$used[$base] = true;

		while (isset($used['List' . $plural])) {
			$plural .= 'X';
		}

		$used['List' . $plural] = true;
		$names[$path]           = $base;
		$plurals[$path]         = $plural;
	}

	return [$names, $plurals];
}

/**
 * Build the proto3 document for a user.
 *
 * @param int    $user_id User id.
 * @param string $scopes  Key scopes.
 *
 * @return string
 */
function rest_api_proto_spec(int $user_id, string $scopes = '*') : string {
	return rest_api_proto_document(rest_api_user_resources($user_id, $scopes), $user_id);
}

/**
 * Build the proto3 document for a set of resources.
 *
 * @param array<string,RestApiResource> $resources Resources keyed by path.
 * @param int                           $user_id   User whose visible fields are described.
 *
 * @return string
 */
function rest_api_proto_document(array $resources, int $user_id) : string {
	$rpcs      = '';
	$messages  = '';

	[$names, $plurals] = rest_api_proto_names($resources);

	// child collections that can also be read through a parent: graphs under devices/*/graphs
	$nested = [];

	foreach ($resources as $res) {
		foreach ($res['children'] as $child => $rel) {
			$child_res = rest_api_resource($rel['resource'], $res['plugin']);

			if ($child_res !== null && $res['item'] && $child_res['item'] && isset($names[$child_res['path']])) {
				$nested[$child_res['path']][] = [$res['path'], $child, rest_api_snake_name($names[$res['path']])];
			}
		}
	}

	$operations      = false;
	$operation_write = null;

	foreach ($resources as $res) {
		// operations are google.longrunning.Operation, described by the Operations rpcs below
		if (!empty($res['row_format'])) {
			$operations      = true;
			$operation_write = rest_api_write_definition($res);

			continue;
		}

		$msg     = $names[$res['path']];
		$plural  = $plurals[$res['path']];
		$fields  = rest_api_resource_fields($res, $user_id);
		$numbers = array_flip(array_keys($res['fields']));
		$type    = REST_API_ERROR_DOMAIN . '/' . $msg;
		$extra   = $nested[$res['path']] ?? [];

		$bindings = function (string $suffix) use ($extra): string {
			$out = '';

			foreach ($extra as [$parent_path, $child]) {
				$out .= "\n      additional_bindings { get: \"/" . REST_API_API_VERSION . '/{name=' . $parent_path . '/*/' . $child . '/*}' . $suffix . '" }';
			}

			return $out === '' ? '' : $out . "\n    ";
		};

		$messages .= rest_api_proto_comment($res['title'] . '. ' . $res['description']);
		$messages .= "message $msg {\n";

		if ($res['item']) {
			$singular  = strtolower((string) preg_replace('/([a-z])([A-Z])/', '$1_$2', $msg));
			$messages .= "  option (google.api.resource) = {\n    type: \"$type\"\n    pattern: \"" . $res['path'] . '/{' . $singular . "}\"\n";

			foreach ($extra as [$parent_path, $child, $parent_var]) {
				$messages .= '    pattern: "' . $parent_path . '/{' . $parent_var . '}/' . $child . '/{' . $singular . "}\"\n";
			}

			$messages .= "  };\n\n";
			$messages .= '  // Resource name, such as ' . $res['path'] . "/12.\n";
			$messages .= "  string name = 1 [(google.api.field_behavior) = IDENTIFIER];\n";
		}

		$definition = rest_api_write_definition($res);
		$write      = $definition !== null && rest_api_can_describe_writes($definition, $user_id) ? $definition : null;
		$writable   = $write !== null ? $write['fields'] : [];

		foreach ($fields as $fname => $field) {
			$messages .= rest_api_proto_comment($field['description'], '  ');
			$messages .= '  optional ' . rest_api_proto_type($field['type']) . ' ' . $fname . ' = ' . ($numbers[$fname] + 2) . rest_api_proto_behavior($write, $writable[$fname] ?? null) . ";\n";
		}

		if ($definition !== null) {
			$next = count($res['fields']) + 2;

			$messages .= "  // AIP-154 etag: send it back with a change to make sure nothing changed in between.\n  string etag = " . $next . ";\n";
		}

		if ($write !== null) {
			foreach ($writable as $fname => $field) {
				if (!isset($res['fields'][$fname])) {
					$next++;
					$messages .= rest_api_proto_comment($field['description'] ?? '', '  ');
					$messages .= '  optional ' . rest_api_proto_type($field['type']) . ' ' . $fname . ' = ' . $next . " [(google.api.field_behavior) = INPUT_ONLY];\n";
				}
			}

			foreach ($write['create_extra'] ?? [] as $fname => $field) {
				$next++;
				$messages .= rest_api_proto_comment($field['description'] . ' Set only in the answer to Create.', '  ');
				$messages .= '  optional ' . rest_api_proto_type($field['type']) . ' ' . $fname . ' = ' . $next . " [(google.api.field_behavior) = OUTPUT_ONLY];\n";
			}
		}

		$messages .= "}\n\n";
		$messages .= rest_api_proto_list_request('List' . $plural . 'Request');
		$messages .= 'message List' . $plural . "Response {\n  repeated $msg " . rest_api_collection_key($res) . " = 1;\n  string next_page_token = 2;\n  int32 total_size = 3;\n}\n\n";

		$rpcs .= '  rpc List' . $plural . '(List' . $plural . 'Request) returns (List' . $plural . "Response) {\n    option (google.api.http) = { get: \"/" . REST_API_API_VERSION . '/' . $res['path'] . "\" };\n  }\n\n";

		if (!$res['item']) {
			continue;
		}

		$messages .= "message Get{$msg}Request {\n  string name = 1 [\n    (google.api.field_behavior) = REQUIRED,\n    (google.api.resource_reference).type = \"$type\"\n  ];\n  google.protobuf.FieldMask read_mask = 2;\n}\n\n";

		$rpcs .= "  rpc Get$msg(Get{$msg}Request) returns ($msg) {\n    option (google.api.http) = { get: \"/" . REST_API_API_VERSION . '/{name=' . $res['path'] . '/*}"' . $bindings('') . " };\n  }\n\n";

		if ($write !== null) {
			[$write_rpcs, $write_messages] = rest_api_proto_writes($res, $write, $msg, $type, $resources);

			$rpcs .= $write_rpcs;
			$messages .= $write_messages;
		}

		[$batch_rpcs, $batch_messages] = rest_api_proto_batches($res, $write, $msg, $plural);

		$rpcs .= $batch_rpcs;
		$messages .= $batch_messages;

		foreach ($res['children'] as $child => $rel) {
			$child_res = rest_api_resource($rel['resource'], $res['plugin']);

			if ($child_res === null || !isset($names[$child_res['path']])) {
				continue;
			}

			$child_plural = $plurals[$child_res['path']];
			$rpc          = 'List' . rest_api_proto_camel($child) . 'Of' . $msg;
			$request      = $rpc . 'Request';

			$messages .= "message $request {\n  // Parent resource name, such as " . $res['path'] . "/12.\n  string parent = 1 [(google.api.field_behavior) = REQUIRED];\n" .
				"  string filter = 2;\n  string order_by = 3;\n  int32 page_size = 4;\n  string page_token = 5;\n  int32 skip = 6;\n  google.protobuf.FieldMask read_mask = 7;\n}\n\n";

			$rpcs .= "  rpc $rpc($request) returns (List{$child_plural}Response) {\n    option (google.api.http) = { get: \"/" . REST_API_API_VERSION . '/{parent=' . $res['path'] . '/*}/' . $child . "\" };\n  }\n\n";
		}

		$custom = [];
		$window = [
			['string', 'timespan', 'A Cacti time span id or name, from /v1/timespans. Not with start or end.'],
			['string', 'anchor', 'What a time span ends at: poller (the last poller run, the default) or now.'],
			['string', 'start', 'Start of the window: unix time, an ISO 8601 date or a relative time such as -1d.'],
			['string', 'end', 'End of the window, in the same forms as start.'],
			['int32', 'rra_id', 'Round robin archive to read, instead of the one Cacti chooses.'],
		];

		if ($res['path'] === 'graphs') {
			$custom = [
				'Render' . $msg           => ['render', 'google.api.HttpBody', 'A rendered PNG or SVG image.', array_merge([
					['string', 'format', 'png (the default) or svg.'],
					['int32', 'width', 'Graph width in pixels, 50 to 3000.'],
					['int32', 'height', 'Graph height in pixels, 30 to 3000.'],
					['bool', 'legend', 'False to draw the graph without its legend.'],
				], $window)],
				'Export' . $msg           => ['export', 'google.protobuf.Struct', 'The data behind the graph, as Cacti\'s graph export.', array_merge([
					['string', 'columns', 'Comma separated export columns to return, from :listColumns; all by default.'],
					['string', 'format', 'json (the default) or csv.'],
				], $window)],
				'List' . $msg . 'Columns' => ['listColumns', 'google.protobuf.Struct', 'The export columns of one graph.', []],
			];
		} elseif ($res['path'] === 'graphTemplates') {
			$custom = ['List' . $msg . 'Columns' => ['listColumns', 'google.protobuf.Struct', 'The export columns every graph of this template returns.', []]];
		}

		foreach ($custom as $rpc => [$method, $returns, $doc, $options]) {
			$request = $rpc . 'Request';
			$fields  = '';

			// query parameters bind to the request fields not in the path (gRPC transcoding)
			foreach ($options as $number => [$field_type, $field_name, $field_doc]) {
				$fields .= rest_api_proto_comment($field_doc, '  ') . '  ' . $field_type . ' ' . $field_name . ' = ' . ($number + 2) . ";\n";
			}

			$messages .= "message $request {\n  string name = 1 [\n    (google.api.field_behavior) = REQUIRED,\n    (google.api.resource_reference).type = \"$type\"\n  ];\n" . $fields . "}\n\n";
			$rpcs .= rest_api_proto_comment($doc, '  ');
			$rpcs .= "  rpc $rpc($request) returns ($returns) {\n    option (google.api.http) = { get: \"/" . REST_API_API_VERSION . '/{name=' . $res['path'] . "/*}:$method\"" . $bindings(':' . $method) . " };\n  }\n\n";
		}
	}

	$meta = '';

	if ($operations) {
		$meta .= "  // AIP-151 long-running operations.\n" .
			"  rpc ListOperations(ListOperationsRequest) returns (ListOperationsResponse) {\n    option (google.api.http) = { get: \"/" . REST_API_API_VERSION . "/operations\" };\n  }\n\n" .
			"  rpc GetOperation(google.longrunning.GetOperationRequest) returns (google.longrunning.Operation) {\n    option (google.api.http) = { get: \"/" . REST_API_API_VERSION . "/{name=operations/*}\" };\n  }\n\n";

		if ($operation_write !== null && rest_api_can_describe_writes($operation_write, $user_id)) {
			$meta .= "  rpc CancelOperation(google.longrunning.CancelOperationRequest) returns (google.protobuf.Empty) {\n    option (google.api.http) = { post: \"/" . REST_API_API_VERSION . "/{name=operations/*}:cancel\" body: \"*\" };\n  }\n\n" .
				"  rpc DeleteOperation(google.longrunning.DeleteOperationRequest) returns (google.protobuf.Empty) {\n    option (google.api.http) = { delete: \"/" . REST_API_API_VERSION . "/{name=operations/*}\" };\n  }\n\n";
		}

		// the list is paged and counted like every other collection, which google.longrunning's own messages cannot carry
		$messages .= rest_api_proto_list_request('ListOperationsRequest');
		$messages .= "message ListOperationsResponse {\n  repeated google.longrunning.Operation operations = 1;\n  string next_page_token = 2;\n  int32 total_size = 3;\n}\n\n";
	}

	// A scoped key can start an operation without permission to list operations.
	if ($operations || str_contains($rpcs, 'google.longrunning.operation_info')) {
		$messages .= "// Metadata of a long-running operation.\nmessage OperationMetadata {\n  // What is done, such as device.reindex.\n  string verb = 1;\n  // Resource name acted on.\n  string target = 2;\n  // queued, running, succeeded, failed or cancelled.\n  string state = 3;\n  int32 progress_percent = 4;\n  bool cancel_requested = 5;\n  google.protobuf.Timestamp create_time = 6;\n  google.protobuf.Timestamp start_time = 7;\n  google.protobuf.Timestamp end_time = 8;\n}\n\n";
	}

	foreach (['Me' => 'me', 'Version' => 'version', 'Health' => 'health', 'Timespans' => 'timespans'] as $verb => $path) {
		$meta .= "  rpc Get$verb(google.protobuf.Empty) returns (google.protobuf.Struct) {\n    option (google.api.http) = { get: \"/" . REST_API_API_VERSION . '/' . $path . "\" };\n  }\n\n";
	}

	return '// Cacti REST API ' . CACTI_VERSION . ", generated for the calling account: only the\n" .
		"// collections and fields it may see are listed. JSON over HTTP uses each field's\n" .
		"// lowerCamelCase json_name; requests may also use the protobuf names. Errors are google.rpc.Status with an ErrorInfo detail in domain\n" .
		'// ' . REST_API_ERROR_DOMAIN . ".\n\n" .
		"syntax = \"proto3\";\n\npackage cacti.restapi." . REST_API_API_VERSION . ";\n\n" .
		"import \"google/api/annotations.proto\";\nimport \"google/api/field_behavior.proto\";\n" .
		"import \"google/api/httpbody.proto\";\nimport \"google/api/resource.proto\";\nimport \"google/longrunning/operations.proto\";\nimport \"google/protobuf/empty.proto\";\n" .
		"import \"google/protobuf/field_mask.proto\";\nimport \"google/protobuf/struct.proto\";\nimport \"google/protobuf/timestamp.proto\";\n\n" .
		"// Access to Cacti. Reads are HTTP GET; changes need REST API Edit and the Cacti permission\n// for the object, accept a retry key (request_id or Idempotency-Key) and an etag.\nservice CactiApi {\n" .
		$meta . rtrim($rpcs) . "\n}\n\n" . rtrim($messages) . "\n";
}

/**
 * The field_behavior annotation of a field of a changeable resource.
 *
 * @param RestApiWrite|null      $write Write definition, null for a read-only resource.
 * @param RestApiWriteField|null $field Writable field definition, null when not writable.
 *
 * @return string
 */
function rest_api_proto_behavior(?array $write, ?array $field) : string {
	if ($write === null) {
		return '';
	}

	if ($field === null) {
		return ' [(google.api.field_behavior) = OUTPUT_ONLY]';
	}

	$behaviors = [];

	if (!empty($field['required'])) {
		$behaviors[] = 'REQUIRED';
	}

	if (!empty($field['create_only'])) {
		$behaviors[] = 'IMMUTABLE';
	}

	if (!cacti_sizeof($behaviors)) {
		return '';
	}

	return ' [' . implode(', ', array_map(function (string $behavior): string {
		return '(google.api.field_behavior) = ' . $behavior;
	}, $behaviors)) . ']';
}

/**
 * Create, Update, Delete and custom method rpcs of a changeable resource.
 *
 * @param RestApiResource               $res       Resource.
 * @param RestApiWrite                  $write     Write definition.
 * @param string                        $msg       Message name.
 * @param string                        $type      google.api.resource type.
 * @param array<string,RestApiResource> $resources Resources described.
 *
 * @return array{0:string,1:string} Rpcs and messages.
 */
function rest_api_proto_writes(array $res, array $write, string $msg, string $type, array $resources) : array {
	$rpcs     = '';
	$messages = '';
	$version  = REST_API_API_VERSION;
	$field    = rest_api_snake_name($msg);
	$path     = $res['path'];
	$ref      = "(google.api.resource_reference).type = \"$type\"";

	if (isset($write['create'])) {
		$parents = [];

		foreach ($resources as $parent) {
			foreach ($parent['children'] as $child => $rel) {
				if ($rel['resource'] === $path && $parent['plugin'] === '') {
					$parents[] = '      additional_bindings { post: "/' . $version . '/{parent=' . $parent['path'] . '/*}/' . $child . '" body: "' . $field . "\" }\n";
				}
			}
		}

		$messages .= "message Create{$msg}Request {\n" .
			(cacti_sizeof($parents) ? "  // Parent resource name when created under it, such as trees/3; sets the parent field.\n  string parent = 1;\n" : '') .
			"  $msg $field = 2 [(google.api.field_behavior) = REQUIRED];\n" .
			"  // AIP-155 retry key.\n  string request_id = 3;\n}\n\n";

		$rpcs .= "  rpc Create$msg(Create{$msg}Request) returns ($msg) {\n    option (google.api.http) = {\n      post: \"/$version/$path\"\n      body: \"$field\"\n" . implode('', $parents) . "    };\n  }\n\n";
	}

	if (isset($write['update'])) {
		$messages .= "message Update{$msg}Request {\n  $msg $field = 1 [(google.api.field_behavior) = REQUIRED];\n  google.protobuf.FieldMask update_mask = 2;\n  string request_id = 3;\n}\n\n";

		$rpcs .= "  rpc Update$msg(Update{$msg}Request) returns ($msg) {\n    option (google.api.http) = { patch: \"/$version/{" . $field . ".name=$path/*}\" body: \"$field\" };\n  }\n\n";
	}

	if (isset($write['delete'])) {
		$extra  = '';
		$number = 3;

		foreach ($write['delete_params'] ?? [] as $param) {
			$extra .= '  bool ' . $param . ' = ' . $number++ . ";\n";
		}

		$messages .= "message Delete{$msg}Request {\n  string name = 1 [\n    (google.api.field_behavior) = REQUIRED,\n    $ref\n  ];\n  string etag = 2;\n" . $extra . '  string request_id = ' . $number . ";\n}\n\n";

		$rpcs .= "  rpc Delete$msg(Delete{$msg}Request) returns (google.protobuf.Empty) {\n    option (google.api.http) = { delete: \"/$version/{name=$path/*}\" };\n  }\n\n";
	}

	foreach ($write['methods'] ?? [] as $method => $def) {
		$rpc     = rest_api_proto_camel($method) . $msg;
		$returns = isset($def['operation']) ? 'google.longrunning.Operation' : (!empty($def['empty']) ? 'google.protobuf.Empty' : $msg);
		$info    = isset($def['operation']) ? "\n    option (google.longrunning.operation_info) = {\n      response_type: \"$msg\"\n      metadata_type: \"OperationMetadata\"\n    };" : '';

		$messages .= "message {$rpc}Request {\n  string name = 1 [\n    (google.api.field_behavior) = REQUIRED,\n    $ref\n  ];\n  string request_id = 2;\n}\n\n";
		$rpcs .= rest_api_proto_comment($def['description'] ?? '', '  ');
		$rpcs .= "  rpc $rpc({$rpc}Request) returns ($returns) {\n    option (google.api.http) = { post: \"/$version/{name=$path/*}:$method\" body: \"*\" };$info\n  }\n\n";
	}

	return [$rpcs, $messages];
}
