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
 * What can be changed through the API and how. Each collection lists its
 * writable fields, the Cacti realm that allows editing those objects (in
 * addition to REST API Edit), and handlers that call Cacti's own functions
 * (api_device_save(), api_tree_item_save(), create_complete_graph_from_template(),
 * ...) so a change through the API has the same effects as one in the UI.
 *
 * Field definitions: type (int, float, bool, string), required (on Create),
 * create_only (cannot be changed by Update), input_only (never returned,
 * such as SNMP credentials), default, max (string length), enum, pattern,
 * description.
 */

/**
 * Write definitions keyed by collection path.
 *
 * @return array<string,RestApiWrite>
 */
function rest_api_write_definitions() : array {
	$snmp_auth = ['[None]', 'MD5', 'SHA', 'SHA224', 'SHA256', 'SHA384', 'SHA512'];
	$snmp_priv = ['[None]', 'DES', 'AES', 'AES128', 'AES192', 'AES192C', 'AES256', 'AES256C'];

	return [
		'devices' => [
			'realm'  => ['host.php'],
			'fields' => [
				'description'          => ['type' => 'string', 'required' => true, 'max' => 150, 'description' => 'Device description (display name).'],
				'hostname'             => ['type' => 'string', 'required' => true, 'max' => 100, 'description' => 'Hostname or IP address used for polling.'],
				'host_template_id'     => ['type' => 'int', 'default' => 0, 'min' => 0, 'description' => 'Device template id. Changing it applies the template, as in Cacti.'],
				'site_id'              => ['type' => 'int', 'default' => 0, 'min' => 0, 'description' => 'Site id, 0 for none.'],
				'poller_id'            => ['type' => 'int', 'default' => 1, 'min' => 1, 'description' => 'Data collector id.'],
				'location'             => ['type' => 'string', 'default' => '', 'max' => 40, 'description' => 'Location within the site.'],
				'external_id'          => ['type' => 'string', 'default' => '', 'max' => 40, 'description' => 'External (CMDB) id.'],
				'notes'                => ['type' => 'string', 'default' => '', 'max' => 65535, 'description' => 'Free text notes.'],
				'disabled'             => ['type' => 'bool', 'default' => false, 'description' => 'True to stop polling the device.'],
				'snmp_version'         => ['type' => 'int', 'enum' => [0, 1, 2, 3], 'description' => 'SNMP version (0 none). Default: the Cacti default.'],
				'snmp_community'       => ['type' => 'string', 'max' => 100, 'input_only' => true, 'description' => 'SNMP v1/v2c community. Write only.'],
				'snmp_username'        => ['type' => 'string', 'default' => '', 'max' => 50, 'input_only' => true, 'description' => 'SNMPv3 user. Write only.'],
				'snmp_password'        => ['type' => 'string', 'default' => '', 'max' => 50, 'input_only' => true, 'description' => 'SNMPv3 authentication passphrase. Write only.'],
				'snmp_auth_protocol'   => ['type' => 'string', 'default' => '[None]', 'enum' => $snmp_auth, 'input_only' => true, 'description' => 'SNMPv3 authentication protocol. Write only.'],
				'snmp_priv_passphrase' => ['type' => 'string', 'default' => '', 'max' => 200, 'input_only' => true, 'description' => 'SNMPv3 privacy passphrase. Write only.'],
				'snmp_priv_protocol'   => ['type' => 'string', 'default' => '[None]', 'enum' => $snmp_priv, 'input_only' => true, 'description' => 'SNMPv3 privacy protocol. Write only.'],
				'snmp_context'         => ['type' => 'string', 'default' => '', 'max' => 64, 'input_only' => true, 'description' => 'SNMPv3 context. Write only.'],
				'snmp_engine_id'       => ['type' => 'string', 'default' => '', 'max' => 64, 'input_only' => true, 'description' => 'SNMPv3 engine id. Write only.'],
				'snmp_port'            => ['type' => 'int', 'min' => 1, 'max_value' => 65535, 'description' => 'SNMP port.'],
				'snmp_timeout'         => ['type' => 'int', 'min' => 1, 'max_value' => 60000, 'description' => 'SNMP timeout in ms.'],
				'availability_method'  => ['type' => 'int', 'enum' => [0, 1, 2, 3, 4, 5, 6], 'description' => 'Availability detection method code.'],
				'ping_method'          => ['type' => 'int', 'enum' => [1, 2, 3], 'description' => 'Ping method: 1 ICMP, 2 UDP, 3 TCP.'],
				'ping_port'            => ['type' => 'int', 'min' => 0, 'max_value' => 65535, 'description' => 'Ping port for UDP and TCP.'],
				'ping_timeout'         => ['type' => 'int', 'min' => 1, 'max_value' => 60000, 'description' => 'Ping timeout in ms.'],
				'ping_retries'         => ['type' => 'int', 'min' => 0, 'max_value' => 10, 'description' => 'Ping retries.'],
				'max_oids'             => ['type' => 'int', 'min' => 1, 'max_value' => 100, 'description' => 'Maximum OIDs per SNMP get request.'],
				'device_threads'       => ['type' => 'int', 'min' => 1, 'max_value' => 100, 'description' => 'Collector threads for this device.'],
				'bulk_walk_size'       => ['type' => 'int', 'min' => -1, 'max_value' => 1000, 'description' => 'SNMP bulk walk size, -1 to detect.'],
			],
			'create'        => 'rest_api_device_create',
			'update'        => 'rest_api_device_update',
			'delete'        => 'rest_api_device_delete',
			'delete_params' => ['force'],
			'guard_sql'     => 'SELECT description, hostname, host_template_id, site_id, poller_id, location, external_id, notes, disabled, snmp_version, snmp_community, snmp_username, snmp_password, snmp_auth_protocol, snmp_priv_passphrase, snmp_priv_protocol, snmp_context, snmp_engine_id, snmp_port, snmp_timeout, availability_method, ping_method, ping_port, ping_timeout, ping_retries, max_oids, device_threads, bulk_walk_size FROM host WHERE id = ?',
			'methods'       => [
				'enable'  => ['handler' => 'rest_api_device_enable', 'description' => 'Enable polling of the device.'],
				'disable' => ['handler' => 'rest_api_device_disable', 'description' => 'Disable polling of the device.'],
				'reindex' => ['operation' => 'device.reindex', 'description' => 'Run every data query of the device again. Long-running: returns an Operation.'],
				'poll'    => ['operation' => 'device.poll', 'prepare' => 'rest_api_device_poll_prepare', 'description' => 'Collect the device in the next poller cycle of its data collector. Long-running: returns an Operation, done once a cycle that started after the request has polled the device.'],
			],
			// the poller rewrites these every cycle, so a guard read before a poll would fail after it
			'etag_ignore'   => [
				'status', 'status_text', 'availability', 'cur_time', 'avg_time', 'min_time', 'max_time',
				'polling_time', 'total_polls', 'failed_polls', 'status_event_count', 'status_fail_date',
				'status_rec_date', 'status_last_error', 'snmp_sysName', 'snmp_sysDescr', 'snmp_sysLocation',
				'snmp_sysContact', 'snmp_sysObjectID', 'snmp_sysUpTime', 'last_updated',
			],
		],
		'sites' => [
			'realm'  => ['sites.php'],
			'fields' => [
				'display_name' => ['type' => 'string', 'required' => true, 'max' => 100, 'description' => 'Site name.'],
				'address1'     => ['type' => 'string', 'default' => '', 'max' => 100, 'description' => 'Address line 1.'],
				'address2'     => ['type' => 'string', 'default' => '', 'max' => 100, 'description' => 'Address line 2.'],
				'city'         => ['type' => 'string', 'default' => '', 'max' => 50, 'description' => 'City.'],
				'state'        => ['type' => 'string', 'default' => '', 'max' => 20, 'description' => 'State or region.'],
				'postal_code'  => ['type' => 'string', 'default' => '', 'max' => 20, 'description' => 'Postal code.'],
				'country'      => ['type' => 'string', 'default' => '', 'max' => 30, 'description' => 'Country.'],
				'timezone'     => ['type' => 'string', 'default' => '', 'max' => 40, 'description' => 'Time zone.'],
				'latitude'     => ['type' => 'float', 'min' => -90, 'max_value' => 90, 'description' => 'Latitude.'],
				'longitude'    => ['type' => 'float', 'min' => -180, 'max_value' => 180, 'description' => 'Longitude.'],
				'alternate_id' => ['type' => 'string', 'default' => '', 'max' => 30, 'description' => 'Alternate (external) id.'],
				'notes'        => ['type' => 'string', 'default' => '', 'max' => 65535, 'description' => 'Notes.'],
			],
			'create'    => 'rest_api_site_create',
			'update'    => 'rest_api_site_update',
			'delete'    => 'rest_api_site_delete',
			'guard_sql' => 'SELECT name, address1, address2, city, state, postal_code, country, timezone, latitude, longitude, alternate_id, notes FROM sites WHERE id = ?',
		],
		'trees' => [
			'realm'  => ['tree.php'],
			'fields' => [
				'display_name' => ['type' => 'string', 'required' => true, 'max' => 255, 'description' => 'Tree name.'],
				'sort_type'    => ['type' => 'int', 'enum' => [1, 2, 3, 4], 'default' => 1, 'description' => 'Sort type: 1 manual, 2 alphabetic, 3 numeric, 4 natural.'],
				'enabled'      => ['type' => 'bool', 'default' => true, 'description' => 'True to publish the tree.'],
				'sequence'     => ['type' => 'int', 'min' => 1, 'description' => 'Display order. Default: after the last tree.'],
			],
			'create'    => 'rest_api_tree_create',
			'update'    => 'rest_api_tree_update',
			'delete'    => 'rest_api_tree_delete',
			'authorize' => 'rest_api_tree_authorize',
			'guard_sql' => 'SELECT name, sort_type, enabled, sequence FROM graph_tree WHERE id = ?',
		],
		'treeItems' => [
			'realm'  => ['tree.php'],
			'fields' => [
				'tree_id'            => ['type' => 'int', 'required' => true, 'create_only' => true, 'min' => 1, 'description' => 'Tree id. Set by the path when created under trees/{id}/items.'],
				'parent_id'          => ['type' => 'int', 'default' => 0, 'create_only' => true, 'min' => 0, 'description' => 'Parent branch id, 0 for the tree root.'],
				'title'              => ['type' => 'string', 'default' => '', 'max' => 255, 'description' => 'Branch title; required for a branch, optional for the others.'],
				'local_graph_id'     => ['type' => 'int', 'default' => 0, 'create_only' => true, 'min' => 0, 'description' => 'Graph id, for a graph item.'],
				'host_id'            => ['type' => 'int', 'default' => 0, 'create_only' => true, 'min' => 0, 'description' => 'Device id, for a device item.'],
				'site_id'            => ['type' => 'int', 'default' => 0, 'create_only' => true, 'min' => 0, 'description' => 'Site id, for a site item.'],
				'host_grouping_type' => ['type' => 'int', 'enum' => [1, 2], 'default' => 1, 'description' => 'Device grouping: 1 graph template, 2 data query index.'],
				'sort_children_type' => ['type' => 'int', 'enum' => [0, 1, 2, 3, 4], 'default' => 0, 'description' => 'Child sort: 0 inherit, 1 manual, 2 alphabetic, 3 numeric, 4 natural.'],
			],
			'create'    => 'rest_api_tree_item_create',
			'update'    => 'rest_api_tree_item_update',
			'delete'    => 'rest_api_tree_item_delete',
			'authorize' => 'rest_api_tree_item_authorize',
			'guard_sql' => 'SELECT graph_tree_id, parent, title, local_graph_id, host_id, site_id, host_grouping_type, sort_children_type FROM graph_tree_items WHERE id = ?',
		],
		'graphs' => [
			'realm'  => ['graphs.php'],
			'fields' => [
				'graph_template_id'   => ['type' => 'int', 'required' => true, 'create_only' => true, 'min' => 1, 'description' => 'Graph template to create the graph from.'],
				'host_id'             => ['type' => 'int', 'required' => true, 'create_only' => true, 'min' => 0, 'description' => 'Device id, 0 for a graph not tied to a device.'],
				'snmp_query_id'       => ['type' => 'int', 'default' => 0, 'create_only' => true, 'min' => 0, 'description' => 'Data query id, for a data query graph.'],
				'snmp_query_graph_id' => ['type' => 'int', 'default' => 0, 'create_only' => true, 'min' => 0, 'description' => 'Data query graph type id, for a data query graph.'],
				'snmp_index'          => ['type' => 'string', 'max' => 255, 'create_only' => true, 'description' => 'Data query index, for a data query graph.'],
			],
			'create'        => 'rest_api_graph_create',
			'delete'        => 'rest_api_graph_delete',
			'delete_params' => ['keep_data_sources'],
		],
		'keys' => [
			'realm'  => ['rest_api.php'],
			'fields' => [
				'display_name'   => ['type' => 'string', 'required' => true, 'max' => 64, 'description' => 'Key name.'],
				'scopes'         => ['type' => 'string', 'default' => '*', 'create_only' => true, 'max' => 2048, 'description' => 'Collections the key may use, comma separated, or *. Never more than the key making the request.'],
				'allowed_cidrs'  => ['type' => 'string', 'create_only' => true, 'max' => 1024, 'description' => 'Networks the key may be used from, comma separated; empty for any. Never more than the key making the request, whose networks are the default.'],
				'lifetime_days'  => ['type' => 'int', 'create_only' => true, 'input_only' => true, 'min' => 1, 'description' => 'Lifetime in days, up to the administrator\'s maximum. Default: the configured default. Never past the expiry of the key making the request.'],
			],
			'create'  => 'rest_api_key_create_api',
			'update'  => 'rest_api_key_update_api',
			'delete'  => 'rest_api_key_revoke_api',
			'methods' => [
				'revoke' => ['handler' => 'rest_api_key_revoke_api', 'description' => 'Revoke the key at once.'],
			],
			// every request with a key counts its use, so these would make the caller's own guard stale at once
			'etag_ignore'  => ['last_used', 'last_ip', 'use_count'],
			'create_extra' => [
				'key' => ['type' => 'string', 'description' => 'The new API key. Shown this once; store it safely.'],
			],
		],
		'operations' => [
			'realm'   => ['rest_api.php'],
			'fields'  => [],
			'delete'  => 'rest_api_operation_delete_api',
			'methods' => [
				'cancel' => ['handler' => 'rest_api_operation_cancel_api', 'empty' => true, 'description' => 'Ask the operation to stop (AIP-151). A queued operation ends at once.'],
			],
		],
	];
}

/**
 * Write definition of a collection, or null when it cannot be changed.
 *
 * @param RestApiResource $res Resource.
 *
 * @return RestApiWrite|null
 */
function rest_api_write_definition(array $res) : ?array {
	if ($res['plugin'] !== '') {
		return null;
	}

	return rest_api_write_definitions()[$res['path']] ?? null;
}

/**
 * Writable fields for a Create or an Update.
 *
 * @param RestApiWrite $write  Write definition.
 * @param bool         $create Create.
 *
 * @return array<string,RestApiWriteField>
 */
function rest_api_write_fields(array $write, bool $create) : array {
	$out = [];

	foreach ($write['fields'] as $name => $field) {
		if ($create || empty($field['create_only'])) {
			$out[$name] = $field;
		}
	}

	return $out;
}

/**
 * Call a Cacti function that reports bad input through the session, as
 * Cacti's form helpers do, and turn that into an INVALID_ARGUMENT error.
 *
 * @param callable $fn Call.
 *
 * @return mixed
 *
 * @throws Rest_Api_Error
 */
function rest_api_cacti_call(callable $fn) : mixed {
	unset($_SESSION['sess_error_fields'], $_SESSION['sess_messages']);

	$result = $fn();
	$fields = array_keys((array) ($_SESSION['sess_error_fields'] ?? []));

	unset($_SESSION['sess_error_fields'], $_SESSION['sess_messages']);

	if (cacti_sizeof($fields)) {
		$names = rest_api_json_names($fields);

		throw new Rest_Api_Error(400, 'INVALID_VALUE', 'Cacti refused the value of ' . implode(', ', $names), ['fields' => $names], [], $names[0]);
	}

	return $result;
}

/**
 * Refuse a reference to an object that does not exist.
 *
 * @param string $table Table.
 * @param int    $id    Id; 0 passes when allowed.
 * @param string $field JSON name of the field.
 * @param bool   $zero  0 means "none" and is allowed.
 *
 * @return void
 *
 * @throws Rest_Api_Error
 */
function rest_api_write_reference(string $table, int $id, string $field, bool $zero = true) : void {
	if ($id === 0 && $zero) {
		return;
	}

	$found = db_fetch_cell_prepared('SELECT id FROM `' . $table . '` WHERE id = ?', [$id]);

	if (empty($found)) {
		throw new Rest_Api_Error(400, 'INVALID_REFERENCE', $field . ' ' . $id . ' does not exist', ['field' => $field], [], $field);
	}
}

/**
 * Refuse a reference to an object the caller cannot see.
 *
 * @param string $collection Collection path.
 * @param int    $id         Id.
 * @param int    $user_id    Caller.
 * @param string $field      JSON name of the field.
 *
 * @return void
 *
 * @throws Rest_Api_Error
 */
function rest_api_write_visible(string $collection, int $id, int $user_id, string $field) : void {
	$res = rest_api_resource($collection);

	if ($res === null || !rest_api_resource_allowed($res, $user_id)) {
		throw new Rest_Api_Error(400, 'INVALID_REFERENCE', $field . ' ' . $id . ' does not exist or you do not have access to it', ['field' => $field], [], $field);
	}

	try {
		rest_api_run_query($res, $user_id, ['read_mask' => 'id'], [['id', 'eq', [$id]]], true);
	} catch (Rest_Api_Error $e) {
		throw new Rest_Api_Error(400, 'INVALID_REFERENCE', $field . ' ' . $id . ' does not exist or you do not have access to it', ['field' => $field], [], $field);
	}
}

// ---------------------------------------------------------------- devices

/**
 * Cacti's defaults for a new device, as the Devices page fills them in.
 *
 * @return array<string,int|bool|string>
 */
function rest_api_device_defaults() : array {
	$int = function (string $name, int $default): int {
		$value = read_config_option($name);

		return is_numeric($value) ? (int) $value : $default;
	};

	return [
		'host_template_id'     => 0,
		'site_id'              => 0,
		'poller_id'            => 1,
		'location'             => '',
		'external_id'          => '',
		'notes'                => '',
		'disabled'             => false,
		'snmp_version'         => $int('snmp_version', 2),
		'snmp_community'       => rest_api_str(read_config_option('snmp_community')),
		'snmp_username'        => '',
		'snmp_password'        => '',
		'snmp_auth_protocol'   => '[None]',
		'snmp_priv_passphrase' => '',
		'snmp_priv_protocol'   => '[None]',
		'snmp_context'         => '',
		'snmp_engine_id'       => '',
		'snmp_port'            => $int('snmp_port', 161),
		'snmp_timeout'         => $int('snmp_timeout', 500),
		'availability_method'  => $int('availability_method', 2),
		'ping_method'          => $int('ping_method', 1),
		'ping_port'            => $int('ping_port', 23),
		'ping_timeout'         => $int('ping_timeout', 400),
		'ping_retries'         => $int('ping_retries', 1),
		'max_oids'             => $int('max_get_size', 10),
		'device_threads'       => $int('device_threads', 1),
		'bulk_walk_size'       => -1,
	];
}

/**
 * Validate device references for both previews and saves.
 *
 * @param array<string,mixed> $v Device configuration.
 *
 * @return void
 */
function rest_api_device_references(array $v) : void {
	rest_api_write_reference('host_template', rest_api_int($v['host_template_id']), 'hostTemplateId');
	rest_api_write_reference('sites', rest_api_int($v['site_id']), 'siteId');
	rest_api_write_reference('poller', rest_api_int($v['poller_id']), 'pollerId', false);
}

/**
 * Save a device through api_device_save().
 *
 * @param int                 $id Device id, 0 to create.
 * @param array<string,mixed> $v  Every device value.
 *
 * @return int Device id.
 *
 * @throws Rest_Api_Error
 */
function rest_api_device_save(int $id, array $v) : int {
	include_once(CACTI_PATH_LIBRARY . '/api_device.php');
	include_once(CACTI_PATH_LIBRARY . '/api_data_source.php');
	include_once(CACTI_PATH_LIBRARY . '/api_graph.php');
	include_once(CACTI_PATH_LIBRARY . '/utility.php');
	include_once(CACTI_PATH_LIBRARY . '/snmp.php');
	include_once(CACTI_PATH_LIBRARY . '/data_query.php');

	rest_api_device_references($v);

	$saved = rest_api_cacti_call(function () use ($id, $v): mixed {
		$str = function (string $name) use ($v): string {
			return rest_api_str($v[$name] ?? '');
		};
		$int = function (string $name) use ($v): int {
			return rest_api_int($v[$name] ?? 0);
		};

		return api_device_save($id, $int('host_template_id'), $str('description'), $str('hostname'), $str('snmp_community'), $int('snmp_version'),
			$str('snmp_username'), $str('snmp_password'), $int('snmp_port'), $int('snmp_timeout'),
			// Cacti's PHPDoc says bool, but api_device_save() compares $disabled to 'on'
			$v['disabled'] ? 'on' : '', // @phpstan-ignore argument.type
			$int('availability_method'), $int('ping_method'), $int('ping_port'), $int('ping_timeout'), $int('ping_retries'),
			// Cacti's PHPDoc types $notes as "strong", a typo for string
			$str('notes'), // @phpstan-ignore argument.type
			// Cacti's PHPDoc says int, but the SNMPv3 protocols are names such as SHA or [None]
			$str('snmp_auth_protocol'), // @phpstan-ignore argument.type
			$str('snmp_priv_passphrase'),
			$str('snmp_priv_protocol'), // @phpstan-ignore argument.type
			$str('snmp_context'), $str('snmp_engine_id'),
			$int('max_oids'), $int('device_threads'), $int('poller_id'), $int('site_id'), $str('external_id'), $str('location'), $int('bulk_walk_size'));
	});

	if (empty($saved) || !is_numeric($saved)) {
		throw new Rest_Api_Error(500, 'SAVE_FAILED', 'Cacti could not save the device. See the Cacti log for details.');
	}

	return (int) $saved;
}

/**
 * Create a device.
 *
 * @param array<string,mixed> $values Values.
 * @param array<string,mixed> $ctx    Caller.
 *
 * @return int
 *
 * @throws Rest_Api_Error
 */
function rest_api_device_create(array $values, array $ctx) : int {
	return rest_api_device_save(0, array_merge(rest_api_device_defaults(), $values));
}

/**
 * Update a device: the stored values, with the changed ones on top.
 *
 * @param int                 $id      Device id.
 * @param array<string,mixed> $values  Changed values.
 * @param array<string,mixed> $current Current resource.
 * @param array<string,mixed> $ctx     Caller.
 *
 * @return void
 *
 * @throws Rest_Api_Error
 */
function rest_api_device_update(int $id, array $values, array $current, array $ctx) : void {
	$row = rest_api_row(db_fetch_row_prepared('SELECT *
		FROM host
		WHERE id = ?',
		[$id]));

	$stored = [];

	foreach (array_keys(rest_api_device_defaults()) as $name) {
		$stored[$name] = $row[$name] ?? null;
	}

	$stored['description'] = $row['description'] ?? '';
	$stored['hostname']    = $row['hostname'] ?? '';
	$stored['disabled']    = ($row['disabled'] ?? '') === 'on';

	rest_api_device_save($id, array_merge($stored, $values));
}

/**
 * Delete a device. Its graphs and data sources go with it only with
 * force=true (AIP-135); otherwise a device that has any is refused.
 *
 * @param int                 $id      Device id.
 * @param array<string,mixed> $params  Query parameters.
 * @param array<string,mixed> $current Current resource.
 * @param array<string,mixed> $ctx     Caller.
 *
 * @return void
 *
 * @throws Rest_Api_Error
 */
function rest_api_device_delete(int $id, array $params, array $current, array $ctx) : void {
	include_once(CACTI_PATH_LIBRARY . '/utility.php');
	include_once(CACTI_PATH_LIBRARY . '/api_device.php');
	include_once(CACTI_PATH_LIBRARY . '/api_data_source.php');
	include_once(CACTI_PATH_LIBRARY . '/api_graph.php');

	$graphs = rest_api_int(db_fetch_cell_prepared('SELECT COUNT(*)
		FROM graph_local
		WHERE host_id = ?',
		[$id]));

	$force = filter_var($params['force'] ?? false, FILTER_VALIDATE_BOOLEAN);

	if ($graphs > 0 && !$force) {
		$e = new Rest_Api_Error(400, 'DEVICE_HAS_GRAPHS', 'The device has ' . $graphs . ' graphs; delete with force=true to remove them and their data sources too', ['graphs' => $graphs], [], 'force');

		$e->canonical = 'FAILED_PRECONDITION';

		throw $e;
	}

	// Without force Cacti would keep these, disabled and belonging to no device.
	$sources = rest_api_int(db_fetch_cell_prepared('SELECT COUNT(*)
		FROM data_local
		WHERE host_id = ?',
		[$id]));

	if ($sources > 0 && !$force) {
		$e = new Rest_Api_Error(400, 'DEVICE_HAS_DATA_SOURCES', 'The device has ' . $sources . ' data sources; delete with force=true to remove them too', ['dataSources' => $sources], [], 'force');

		$e->canonical = 'FAILED_PRECONDITION';

		throw $e;
	}

	api_device_remove_multi([$id], $force ? 2 : 1);
}

/**
 * Enable polling of a device.
 *
 * @param int                 $id      Device id.
 * @param array<string,mixed> $body    Request body.
 * @param array<string,mixed> $current Current resource.
 * @param array<string,mixed> $ctx     Caller.
 *
 * @return void
 */
function rest_api_device_enable(int $id, array $body, array $current, array $ctx) : void {
	include_once(CACTI_PATH_LIBRARY . '/api_device.php');
	include_once(CACTI_PATH_LIBRARY . '/utility.php');

	api_device_enable_devices([$id]);
}

/**
 * Disable polling of a device.
 *
 * @param int                 $id      Device id.
 * @param array<string,mixed> $body    Request body.
 * @param array<string,mixed> $current Current resource.
 * @param array<string,mixed> $ctx     Caller.
 *
 * @return void
 */
function rest_api_device_disable(int $id, array $body, array $current, array $ctx) : void {
	include_once(CACTI_PATH_LIBRARY . '/api_device.php');

	api_device_disable_devices([$id]);
}

/**
 * Mark every item of a device due, so the next cycle of its data collector
 * collects it, and record what device.poll later compares with: the
 * collector, the device's poll count and the database time of the request.
 *
 * @param int $id Device id.
 *
 * @return array<string,int> Operation parameters.
 *
 * @throws Rest_Api_Error When the device is disabled: no cycle would collect it.
 */
function rest_api_device_poll_prepare(int $id) : array {
	$host = rest_api_row(db_fetch_row_prepared('SELECT disabled, poller_id, total_polls, UNIX_TIMESTAMP() AS now
		FROM host
		WHERE id = ?',
		[$id]));

	if (($host['disabled'] ?? '') === 'on') {
		$e = new Rest_Api_Error(400, 'DEVICE_DISABLED', 'The device is disabled, so no poller cycle collects it; enable it first');

		$e->canonical = 'FAILED_PRECONDITION';

		throw $e;
	}

	db_execute_prepared('UPDATE poller_item
		SET rrd_next_step = 0
		WHERE host_id = ?',
		[$id]);

	return [
		'collector' => rest_api_int($host['poller_id'] ?? 1),
		'polls'     => rest_api_int($host['total_polls'] ?? 0),
		'requested' => rest_api_int($host['now'] ?? time()),
	];
}

// ------------------------------------------------------------------ sites

/**
 * Save a site, as sites.php does: title caches of its devices follow a
 * new name.
 *
 * @param int                 $id     Site id, 0 to create.
 * @param array<string,mixed> $values Values by protobuf name.
 *
 * @return int
 *
 * @throws Rest_Api_Error
 */
function rest_api_site_save(int $id, array $values) : int {
	include_once(CACTI_PATH_LIBRARY . '/utility.php');

	$save = ['id' => $id];

	foreach ($values as $name => $value) {
		$save[$name === 'display_name' ? 'name' : $name] = $value;
	}

	$previous = $id > 0 ? db_fetch_cell_prepared('SELECT name FROM sites WHERE id = ?', [$id]) : false;
	$site_id  = rest_api_int(sql_save($save, 'sites'));

	if ($site_id <= 0) {
		throw new Rest_Api_Error(500, 'SAVE_FAILED', 'Cacti could not save the site. See the Cacti log for details.');
	}

	if ($previous !== false && isset($save['name']) && $previous !== $save['name']) {
		foreach (rest_api_rows(db_fetch_assoc_prepared("SELECT id FROM host WHERE site_id = ? AND deleted = ''", [$site_id])) as $device) {
			update_data_source_title_cache_from_host(rest_api_int($device['id']));
			update_graph_title_cache_from_host(rest_api_int($device['id']));
		}
	}

	set_config_option('time_last_change_site', time());
	set_config_option('time_last_change_site_device', time());

	return $site_id;
}

/**
 * Create a site.
 *
 * @param array<string,mixed> $values Values.
 * @param array<string,mixed> $ctx    Caller.
 *
 * @return int
 *
 * @throws Rest_Api_Error
 */
function rest_api_site_create(array $values, array $ctx) : int {
	return rest_api_site_save(0, $values);
}

/**
 * Update a site.
 *
 * @param int                 $id      Site id.
 * @param array<string,mixed> $values  Changed values.
 * @param array<string,mixed> $current Current resource.
 * @param array<string,mixed> $ctx     Caller.
 *
 * @return void
 *
 * @throws Rest_Api_Error
 */
function rest_api_site_update(int $id, array $values, array $current, array $ctx) : void {
	rest_api_site_save($id, $values);
}

/**
 * Delete a site as sites.php does: its tree items go, its devices and
 * discovery networks are left without a site, and the title caches of
 * those devices follow.
 *
 * @param int                 $id      Site id.
 * @param array<string,mixed> $params  Query parameters.
 * @param array<string,mixed> $current Current resource.
 * @param array<string,mixed> $ctx     Caller.
 *
 * @return void
 */
function rest_api_site_delete(int $id, array $params, array $current, array $ctx) : void {
	include_once(CACTI_PATH_LIBRARY . '/api_tree.php');
	include_once(CACTI_PATH_LIBRARY . '/utility.php');

	$devices = rest_api_rows(db_fetch_assoc_prepared("SELECT id
		FROM host
		WHERE site_id = ?
		AND deleted = ''",
		[$id]));

	$items = rest_api_rows(db_fetch_assoc_prepared('SELECT id, graph_tree_id
		FROM graph_tree_items
		WHERE site_id = ?',
		[$id]));

	db_execute_prepared('DELETE FROM sites WHERE id = ?', [$id]);

	foreach ($items as $item) {
		api_tree_delete_node(rest_api_int($item['graph_tree_id']), 'tbranch:' . rest_api_int($item['id']) . '_tsite:' . $id);
	}

	db_execute_prepared('UPDATE host SET site_id = 0 WHERE site_id = ?', [$id]);

	if (db_table_exists('automation_networks')) {
		db_execute_prepared('UPDATE automation_networks SET site_id = 0 WHERE site_id = ?', [$id]);
	}

	foreach ($devices as $device) {
		update_data_source_title_cache_from_host(rest_api_int($device['id']));
		update_graph_title_cache_from_host(rest_api_int($device['id']));
	}

	set_config_option('time_last_change_site', time());
	set_config_option('time_last_change_site_device', time());
}

// ------------------------------------------------------------------ trees

/**
 * Cacti's per-tree authorization (tree.php), where this Cacti has it.
 *
 * @param int $tree_id Tree id.
 * @param int $user_id Caller.
 *
 * @return void
 *
 * @throws Rest_Api_Error
 */
function rest_api_tree_authorize(int $tree_id, int $user_id) : void {
	if (function_exists('cacti_authorize_resource') && !cacti_authorize_resource($user_id, $tree_id, 'graph_tree')) {
		throw new Rest_Api_Error(403, 'EDIT_PERMISSION_MISSING', 'You may not change this tree', ['name' => 'trees/' . $tree_id]);
	}
}

/**
 * Save a tree, as tree.php does.
 *
 * @param int                 $id      Tree id, 0 to create.
 * @param array<string,mixed> $values  Values.
 * @param int                 $user_id Caller.
 *
 * @return int
 *
 * @throws Rest_Api_Error
 */
function rest_api_tree_save(int $id, array $values, int $user_id) : int {
	$save = ['id' => $id, 'last_modified' => date('Y-m-d H:i:s'), 'modified_by' => $user_id];

	foreach ($values as $name => $value) {
		$save[$name === 'display_name' ? 'name' : $name] = $name === 'enabled' ? ($value ? 'on' : 'off') : $value;
	}

	if ($id === 0) {
		$save['user_id'] = $user_id;

		if (empty($save['sequence'])) {
			$save['sequence'] = rest_api_int(db_fetch_cell('SELECT MAX(sequence) FROM graph_tree')) + 1;
		}
	}

	$tree_id = rest_api_int(sql_save($save, 'graph_tree'));

	if ($tree_id <= 0) {
		throw new Rest_Api_Error(500, 'SAVE_FAILED', 'Cacti could not save the tree. See the Cacti log for details.');
	}

	set_config_option('time_last_change_branch', time());

	return $tree_id;
}

/**
 * Create a tree.
 *
 * @param array<string,mixed> $values Values.
 * @param array<string,mixed> $ctx    Caller.
 *
 * @return int
 *
 * @throws Rest_Api_Error
 */
function rest_api_tree_create(array $values, array $ctx) : int {
	return rest_api_tree_save(0, $values, rest_api_int($ctx['user_id']));
}

/**
 * Update a tree.
 *
 * @param int                 $id      Tree id.
 * @param array<string,mixed> $values  Changed values.
 * @param array<string,mixed> $current Current resource.
 * @param array<string,mixed> $ctx     Caller.
 *
 * @return void
 *
 * @throws Rest_Api_Error
 */
function rest_api_tree_update(int $id, array $values, array $current, array $ctx) : void {
	rest_api_tree_save($id, $values, rest_api_int($ctx['user_id']));

	// a new order applies to what is on the tree, as tree.php does; branches with their own order keep it
	if (isset($values['sort_type']) && $values['sort_type'] != ($current['sort_type'] ?? null) && $values['sort_type'] != TREE_ORDERING_NONE) {
		include_once(CACTI_PATH_LIBRARY . '/api_tree.php');

		api_tree_sort_branch(0, $id);
	}
}

/**
 * Delete a tree and its items, as tree.php does.
 *
 * @param int                 $id      Tree id.
 * @param array<string,mixed> $params  Query parameters.
 * @param array<string,mixed> $current Current resource.
 * @param array<string,mixed> $ctx     Caller.
 *
 * @return void
 */
function rest_api_tree_delete(int $id, array $params, array $current, array $ctx) : void {
	db_execute_prepared('DELETE FROM graph_tree WHERE id = ?', [$id]);
	db_execute_prepared('DELETE FROM graph_tree_items WHERE graph_tree_id = ?', [$id]);

	set_config_option('time_last_change_branch', time());
}

/**
 * Per-tree authorization of a tree item: the tree it is on.
 *
 * @param int $item_id Tree item id.
 * @param int $user_id Caller.
 *
 * @return void
 *
 * @throws Rest_Api_Error
 */
function rest_api_tree_item_authorize(int $item_id, int $user_id) : void {
	rest_api_tree_authorize(rest_api_int(db_fetch_cell_prepared('SELECT graph_tree_id FROM graph_tree_items WHERE id = ?', [$item_id])), $user_id);
}

/**
 * Create a tree item: a branch (title), or a graph, device or site.
 *
 * @param array<string,mixed> $values Values.
 * @param array<string,mixed> $ctx    Caller.
 *
 * @return int
 *
 * @throws Rest_Api_Error
 */
function rest_api_tree_item_create(array $values, array $ctx) : int {
	include_once(CACTI_PATH_LIBRARY . '/api_tree.php');

	$user_id = rest_api_int($ctx['user_id']);
	$tree_id = rest_api_int($values['tree_id']);
	$parent  = rest_api_int($values['parent_id'] ?? 0);
	$graph   = rest_api_int($values['local_graph_id'] ?? 0);
	$host    = rest_api_int($values['host_id'] ?? 0);
	$site    = rest_api_int($values['site_id'] ?? 0);
	$title   = rest_api_str($values['title'] ?? '');
	$kinds   = (int) ($graph > 0) + (int) ($host > 0) + (int) ($site > 0);

	rest_api_write_visible('trees', $tree_id, $user_id, 'treeId');
	rest_api_tree_authorize($tree_id, $user_id);

	if ($kinds > 1) {
		throw new Rest_Api_Error(400, 'INVALID_VALUE', 'A tree item holds one graph, device or site; set only one of localGraphId, hostId and siteId', [], [], 'localGraphId');
	}

	if ($kinds === 0 && $title === '') {
		throw new Rest_Api_Error(400, 'REQUIRED_FIELD', 'A branch needs a title', ['field' => 'title'], [], 'title');
	}

	if ($parent > 0 && empty(db_fetch_cell_prepared('SELECT id FROM graph_tree_items WHERE id = ? AND graph_tree_id = ? AND local_graph_id = 0 AND host_id = 0 AND site_id = 0', [$parent, $tree_id]))) {
		throw new Rest_Api_Error(400, 'INVALID_REFERENCE', 'parentId must be a branch of the same tree', ['field' => 'parentId'], [], 'parentId');
	}

	if ($graph > 0) {
		rest_api_write_visible('graphs', $graph, $user_id, 'localGraphId');
	} elseif ($host > 0) {
		rest_api_write_visible('devices', $host, $user_id, 'hostId');
	} elseif ($site > 0) {
		rest_api_write_visible('sites', $site, $user_id, 'siteId');
	}

	// the type only decides whether Cacti requires a title, which only a branch (header) does
	$type = $graph > 0 ? TREE_ITEM_TYPE_GRAPH : ($host > 0 || $site > 0 ? TREE_ITEM_TYPE_HOST : TREE_ITEM_TYPE_HEADER);

	$id = rest_api_cacti_call(function () use ($type, $tree_id, $parent, $title, $graph, $host, $site, $values): mixed {
		return api_tree_item_save(0, $tree_id, $type, $parent, $title, $graph, $host, $site, rest_api_int($values['host_grouping_type'] ?? 1), rest_api_int($values['sort_children_type'] ?? 0), false, reuse_existing: false);
	});

	if (empty($id)) {
		throw rest_api_tree_item_error($tree_id, $parent, $graph, $host, $site, $title);
	}

	return rest_api_int($id);
}

/**
 * Why Cacti did not add a tree item. It answers false for a duplicate and for
 * any failure to save, and only a duplicate is final. Nothing was added in
 * either case, so a failed request is not kept for retries.
 *
 * @param int    $tree_id Tree.
 * @param int    $parent  Parent branch, 0 for the tree itself.
 * @param int    $graph   Graph id, or 0.
 * @param int    $host    Device id, or 0.
 * @param int    $site    Site id, or 0.
 * @param string $title   Title of a branch.
 *
 * @return Rest_Api_Error
 */
function rest_api_tree_item_error(int $tree_id, int $parent, int $graph, int $host, int $site, string $title) : Rest_Api_Error {
	$column = $graph > 0 ? 'local_graph_id' : ($site > 0 ? 'site_id' : 'host_id');
	$item   = $graph > 0 ? $graph : ($site > 0 ? $site : $host);

	$exists = $item > 0 ? db_fetch_cell_prepared('SELECT id
		FROM graph_tree_items
		WHERE `' . $column . '` = ?
		AND parent = ?
		AND graph_tree_id = ?',
		[$item, $parent, $tree_id]) : db_fetch_cell_prepared('SELECT id
		FROM graph_tree_items
		WHERE title = ?
		AND local_graph_id = 0
		AND host_id = 0
		AND site_id = 0
		AND parent = ?
		AND graph_tree_id = ?',
			[$title, $parent, $tree_id]);

	if (empty($exists)) {
		rest_api_request_committed(false);

		return new Rest_Api_Error(409, 'CONCURRENT_UPDATE', 'The tree item was not added: the tree is being changed by another request, or Cacti could not save it; retry', [], ['Retry-After' => '1']);
	}

	$e = new Rest_Api_Error(409, 'ALREADY_EXISTS', 'That item is already on this branch');

	$e->canonical = 'ALREADY_EXISTS';

	return $e;
}

/**
 * Update a tree item: its title and sort and grouping settings.
 *
 * @param int                 $id      Tree item id.
 * @param array<string,mixed> $values  Changed values.
 * @param array<string,mixed> $current Current resource.
 * @param array<string,mixed> $ctx     Caller.
 *
 * @return void
 *
 * @throws Rest_Api_Error
 */
function rest_api_tree_item_update(int $id, array $values, array $current, array $ctx) : void {
	if (array_key_exists('title', $values) && trim(rest_api_str($values['title'])) === '' && ($current['type'] ?? '') === 'branch') {
		throw new Rest_Api_Error(400, 'REQUIRED_FIELD', 'A branch needs a title', ['field' => 'title'], [], 'title');
	}

	$sets   = [];
	$params = [];

	foreach ($values as $name => $value) {
		$sets[]   = '`' . $name . '` = ?';
		$params[] = $value;
	}

	if (!cacti_sizeof($sets)) {
		return;
	}

	$params[] = $id;

	db_execute_prepared('UPDATE graph_tree_items
		SET ' . implode(', ', $sets) . '
		WHERE id = ?',
		$params);

	include_once(CACTI_PATH_LIBRARY . '/api_tree.php');

	$tree_id = rest_api_int($current['tree_id'] ?? 0);

	// a new title moves the item among its siblings, a new child order reorders its children, as tree.php does
	if (array_key_exists('title', $values) && $values['title'] !== ($current['title'] ?? null)) {
		api_tree_sort_branch($id, $tree_id, true, false);
	}

	if (array_key_exists('sort_children_type', $values) && $values['sort_children_type'] != ($current['sort_children_type'] ?? null)) {
		$first_child = rest_api_int(db_fetch_cell_prepared('SELECT id
			FROM graph_tree_items
			WHERE parent = ?
			AND graph_tree_id = ?
			ORDER BY position
			LIMIT 1',
			[$id, $tree_id]));

		if ($first_child > 0) {
			api_tree_sort_branch($first_child, $tree_id);
		}
	}

	set_config_option('time_last_change_branch', time());
}

/**
 * Delete a tree item; a branch takes its contents with it.
 *
 * @param int                 $id      Tree item id.
 * @param array<string,mixed> $params  Query parameters.
 * @param array<string,mixed> $current Current resource.
 * @param array<string,mixed> $ctx     Caller.
 *
 * @return void
 */
function rest_api_tree_item_delete(int $id, array $params, array $current, array $ctx) : void {
	include_once(CACTI_PATH_LIBRARY . '/api_tree.php');

	$tree_id = rest_api_int($current['tree_id'] ?? 0);

	if (($current['type'] ?? '') === 'branch') {
		api_tree_delete_node_content($tree_id, $id, false);
	}

	db_execute_prepared('DELETE FROM graph_tree_items
		WHERE graph_tree_id = ?
		AND id = ?',
		[$tree_id, $id]);

	set_config_option('time_last_change_branch', time());
}

// ----------------------------------------------------------------- graphs

/**
 * Create a graph from a template, as Create Graphs does, for a device the
 * caller may see.
 *
 * @param array<string,mixed> $values Values.
 * @param array<string,mixed> $ctx    Caller.
 *
 * @return int Graph id.
 *
 * @throws Rest_Api_Error
 */
function rest_api_graph_create(array $values, array $ctx) : int {
	include_once(CACTI_PATH_LIBRARY . '/template.php');
	include_once(CACTI_PATH_LIBRARY . '/api_graph.php');
	include_once(CACTI_PATH_LIBRARY . '/api_data_source.php');
	include_once(CACTI_PATH_LIBRARY . '/data_query.php');
	include_once(CACTI_PATH_LIBRARY . '/utility.php');

	$template = rest_api_int($values['graph_template_id']);
	$host     = rest_api_int($values['host_id']);
	$query    = rest_api_int($values['snmp_query_id'] ?? 0);

	$multiple = db_fetch_cell_prepared('SELECT multiple FROM graph_templates WHERE id = ?', [$template]);

	if ($multiple === false || $multiple === null) {
		throw new Rest_Api_Error(400, 'INVALID_REFERENCE', 'graphTemplateId ' . $template . ' does not exist', ['field' => 'graphTemplateId'], [], 'graphTemplateId');
	}

	if ($host > 0) {
		rest_api_write_visible('devices', $host, rest_api_int($ctx['user_id']), 'hostId');
	}

	$snmp = [];

	// templates of a data query are created through it, as on Create Graphs
	$query_template = !empty(db_fetch_cell_prepared('SELECT id FROM snmp_query_graph WHERE graph_template_id = ? LIMIT 1', [$template]));

	if ($query === 0 && $query_template) {
		throw new Rest_Api_Error(400, 'REQUIRED_FIELD', 'Graph template ' . $template . ' belongs to a data query; set snmpQueryId, snmpQueryGraphId and snmpIndex', ['field' => 'snmpQueryId'], [], 'snmpQueryId');
	}

	if ($query > 0) {
		$index = rest_api_str($values['snmp_index'] ?? '');

		if ($index === '' || rest_api_int($values['snmp_query_graph_id'] ?? 0) <= 0) {
			throw new Rest_Api_Error(400, 'REQUIRED_FIELD', 'A data query graph needs snmpQueryGraphId and snmpIndex', ['field' => 'snmpIndex'], [], 'snmpIndex');
		}

		if (empty(db_fetch_cell_prepared('SELECT id FROM snmp_query_graph WHERE id = ? AND snmp_query_id = ? AND graph_template_id = ?', [rest_api_int($values['snmp_query_graph_id']), $query, $template]))) {
			throw new Rest_Api_Error(400, 'INVALID_REFERENCE', 'snmpQueryGraphId is not a graph type of data query ' . $query . ' using graph template ' . $template, ['field' => 'snmpQueryGraphId'], [], 'snmpQueryGraphId');
		}

		if (empty(db_fetch_cell_prepared('SELECT COUNT(*) FROM host_snmp_cache WHERE host_id = ? AND snmp_query_id = ? AND snmp_index = ?', [$host, $query, $index]))) {
			throw new Rest_Api_Error(400, 'INVALID_REFERENCE', 'The device has no such snmpIndex for data query ' . $query . '; reindex the device if it is new', ['field' => 'snmpIndex'], [], 'snmpIndex');
		}

		$snmp = [
			'snmp_query_id'       => $query,
			'snmp_index_on'       => get_best_data_query_index_type($host, $query),
			'snmp_query_graph_id' => rest_api_int($values['snmp_query_graph_id']),
			'snmp_index'          => $index,
		];
	} elseif ($multiple !== 'on' && !empty(db_fetch_cell_prepared('SELECT id FROM graph_local WHERE graph_template_id = ? AND host_id = ? LIMIT 1', [$template, $host]))) {
		$e = new Rest_Api_Error(409, 'ALREADY_EXISTS', 'The device already has a graph from this template, and the template allows only one');

		$e->canonical = 'ALREADY_EXISTS';

		throw $e;
	}

	$suggested = [];
	$created   = rest_api_cacti_call(function () use ($template, $host, $snmp, &$suggested): mixed {
		return create_complete_graph_from_template($template, $host, $snmp, $suggested);
	});

	$graph_id = is_array($created) ? rest_api_int($created['local_graph_id'] ?? 0) : 0;

	if ($graph_id <= 0) {
		throw new Rest_Api_Error(500, 'SAVE_FAILED', 'Cacti could not create the graph. See the Cacti log for details.');
	}

	// as on Create Graphs: copy the device's values to the new data sources and have the poller collect them
	foreach ((array) ($created['local_data_id'] ?? []) as $local_data_id) {
		push_out_host($host, rest_api_int($local_data_id));
	}

	return $graph_id;
}

/**
 * Delete a graph and, unless keepDataSources=true, the data sources only
 * it used, as the Graphs page offers.
 *
 * @param int                 $id      Graph id.
 * @param array<string,mixed> $params  Query parameters.
 * @param array<string,mixed> $current Current resource.
 * @param array<string,mixed> $ctx     Caller.
 *
 * @return void
 */
function rest_api_graph_delete(int $id, array $params, array $current, array $ctx) : void {
	include_once(CACTI_PATH_LIBRARY . '/utility.php');
	include_once(CACTI_PATH_LIBRARY . '/api_graph.php');
	include_once(CACTI_PATH_LIBRARY . '/api_data_source.php');

	$graphs = [$id];

	api_delete_graphs($graphs, filter_var($params['keep_data_sources'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 2);
}

// ------------------------------------------------------------------- keys

/**
 * Create a key for the caller. Its scopes and networks may not exceed those
 * of the key making the request, and it expires no later than that key; the
 * secret is returned this once.
 *
 * @param array<string,mixed> $values Values.
 * @param array<string,mixed> $ctx    Caller.
 *
 * @return array{id:int,extra:array<string,string>}
 *
 * @throws Rest_Api_Error
 */
function rest_api_key_create_api(array $values, array $ctx) : array {
	$user_id = rest_api_int($ctx['user_id']);
	$scopes  = rest_api_scopes_normalize(rest_api_str($values['scopes'] ?? '*'));

	if ($scopes === false) {
		throw new Rest_Api_Error(400, 'INVALID_VALUE', 'scopes must be * or a comma separated list of collections and plugin:<name> entries', ['field' => 'scopes'], [], 'scopes');
	}

	$mine    = rest_api_str($ctx['scopes'] ?? '*');

	if ($mine !== '*' && ($scopes === '*' || array_diff(explode(',', $scopes), explode(',', $mine)))) {
		throw new Rest_Api_Error(403, 'SCOPE_ESCALATION', 'A key can only create keys with the same or fewer scopes than its own: ' . $mine, ['allowed' => $mine], [], 'scopes');
	}

	$cidrs = rest_api_cidrs_normalize(rest_api_str($values['allowed_cidrs'] ?? ''));

	if ($cidrs === false) {
		throw new Rest_Api_Error(400, 'INVALID_VALUE', 'allowedCidrs must be IP addresses or CIDR ranges', ['field' => 'allowedCidrs'], [], 'allowedCidrs');
	}

	// a key made by another key is never usable from more networks, or for longer, than that key
	$expires_max = '';

	if (rest_api_int($ctx['key_id'] ?? 0) > 0) {
		$outer = rest_api_str($ctx['allowed_cidrs'] ?? '');

		if ($cidrs === '') {
			$cidrs = $outer;
		} elseif (!rest_api_cidrs_within($cidrs, $outer)) {
			throw new Rest_Api_Error(403, 'CIDR_ESCALATION', 'A key can only create keys limited to networks within its own: ' . $outer, ['allowed' => $outer], [], 'allowedCidrs');
		}

		// a renewed key stops working at the end of its grace period, before its expiry
		foreach (['grace_until', 'expires'] as $column) {
			$end = rest_api_str($ctx[$column] ?? '');

			if ($end !== '') {
				$expires_max = $end;

				break;
			}
		}
	}

	$days = rest_api_int($values['lifetime_days'] ?? 0);
	$days = $days > 0 ? $days : rest_api_setting_int('rest_api_key_default_days', 1, 3650);

	// until the key is made nothing has changed, so a refusal can be retried with the same retry key
	rest_api_request_committed(false);

	$key = rest_api_key_issue($user_id, 0, function () use ($user_id, $values, $days, $scopes, $cidrs, $expires_max) : array|false {
		rest_api_request_committed();

		return rest_api_key_create($user_id, rest_api_str($values['display_name']), $days, $scopes, $cidrs, $user_id, 0, $expires_max);
	});

	if ($key === null) {
		$max = rest_api_setting_int('rest_api_key_max_per_user', 0, 1000);
		$e   = new Rest_Api_Error(429, 'KEY_LIMIT_REACHED', 'You already have the maximum number of keys (' . $max . '); revoke one first', ['max' => $max]);

		$e->canonical = 'RESOURCE_EXHAUSTED';

		throw $e;
	}

	if ($key === false) {
		throw new Rest_Api_Error(500, 'SAVE_FAILED', 'The key could not be created. See the Cacti log for details.');
	}

	return ['id' => $key['id'], 'extra' => ['key' => $key['token']]];
}

/**
 * Rename one of the caller's keys.
 *
 * @param int                 $id      Key id.
 * @param array<string,mixed> $values  Changed values.
 * @param array<string,mixed> $current Current resource.
 * @param array<string,mixed> $ctx     Caller.
 *
 * @return void
 */
function rest_api_key_update_api(int $id, array $values, array $current, array $ctx) : void {
	if (isset($values['display_name'])) {
		db_execute_prepared('UPDATE rest_api_keys
			SET name = ?
			WHERE id = ?
			AND user_id = ?',
			[$values['display_name'], $id, rest_api_int($ctx['user_id'])]);
	}
}

/**
 * Revoke one of the caller's keys (Delete and :revoke).
 *
 * @param int                 $id      Key id.
 * @param array<string,mixed> $params  Query parameters or body.
 * @param array<string,mixed> $current Current resource.
 * @param array<string,mixed> $ctx     Caller.
 *
 * @return void
 */
function rest_api_key_revoke_api(int $id, array $params, array $current, array $ctx) : void {
	rest_api_key_revoke($id, rest_api_int($ctx['user_id']), 'Revoked through the API');
}

// ------------------------------------------------------------- operations

/**
 * Cancel an operation.
 *
 * @param int                 $id      Operation id.
 * @param array<string,mixed> $body    Request body.
 * @param array<string,mixed> $current Current resource.
 * @param array<string,mixed> $ctx     Caller.
 *
 * @return void
 */
function rest_api_operation_cancel_api(int $id, array $body, array $current, array $ctx) : void {
	rest_api_operation_cancel($id);
}

/**
 * Delete a finished operation (AIP-151 DeleteOperation).
 *
 * @param int                 $id      Operation id.
 * @param array<string,mixed> $params  Query parameters.
 * @param array<string,mixed> $current Current resource.
 * @param array<string,mixed> $ctx     Caller.
 *
 * @return void
 *
 * @throws Rest_Api_Error
 */
function rest_api_operation_delete_api(int $id, array $params, array $current, array $ctx) : void {
	if (empty($current['done'])) {
		$e = new Rest_Api_Error(400, 'OPERATION_RUNNING', 'Only a finished operation can be deleted; cancel it first');

		$e->canonical = 'FAILED_PRECONDITION';

		throw $e;
	}

	db_execute_prepared('DELETE FROM rest_api_operations WHERE id = ?', [$id]);
}

// ------------------------------------------------- operation handlers

/**
 * The resource an operation returns: the device as its owner sees it now.
 *
 * @param array<string,mixed> $row       Operation row.
 * @param int                 $device_id Device id.
 *
 * @return array<string,mixed>
 *
 * @throws Rest_Api_Error
 */
function rest_api_op_device_response(array $row, int $device_id) : array {
	$res = rest_api_resource('devices');

	if ($res === null) {
		return [];
	}

	// the work is done, also on a disabled device its owner hides
	$hide = rest_api_acl_hide_disabled();

	rest_api_acl_hide_disabled(false);

	try {
		$data = rest_api_run_query($res, rest_api_int($row['user_id'] ?? 0), [], [['id', 'eq', [$device_id]]], true)['data'];
	} finally {
		rest_api_acl_hide_disabled($hide);
	}

	return ['@type' => 'type.googleapis.com/cacti.restapi.v1.Device'] + (is_array($data) ? $data : []);
}

/**
 * device.reindex: run every data query of the device again, as Cacti's
 * Reindex action does.
 *
 * @param int                 $id     Operation id.
 * @param array<string,mixed> $row    Operation row.
 * @param array<string,mixed> $params Parameters: device_id.
 *
 * @return array<string,mixed>
 *
 * @throws Rest_Api_Error
 */
function rest_api_op_device_reindex(int $id, array $row, array $params) : array {
	include_once(CACTI_PATH_LIBRARY . '/data_query.php');

	$device_id = rest_api_int($params['device_id'] ?? 0);
	$queries   = array_map('rest_api_int', array_column(rest_api_rows(db_fetch_assoc_prepared('SELECT snmp_query_id
		FROM host_snmp_query
		WHERE host_id = ?
		ORDER BY snmp_query_id',
		[$device_id])), 'snmp_query_id'));

	foreach ($queries as $i => $query_id) {
		if (rest_api_operation_progress($id, (int) floor(100 * $i / max(1, count($queries))))) {
			throw new Rest_Api_Error(499, 'CANCELLED', 'The operation was cancelled after ' . $i . ' of ' . count($queries) . ' data queries');
		}

		run_data_query($device_id, $query_id);
	}

	return rest_api_op_device_response($row, $device_id);
}

/**
 * device.poll: done once the device was polled by a cycle of its data
 * collector that started after the request. A cycle already running when
 * the request came may have passed the device before its items were
 * marked due, so it does not count. Cacti records each collector's last
 * cycle in the poller table (last_update, total_time) before poller_bottom
 * runs, and counts each poll of a device in host.total_polls.
 *
 * Until then the operation stays queued (null). Whenever the last
 * finished cycle started before the request, the poll count is taken
 * again, so only a poll by a later cycle can complete it.
 *
 * @param int                 $id     Operation id.
 * @param array<string,mixed> $row    Operation row.
 * @param array<string,mixed> $params Parameters: device_id, collector, polls, requested.
 *
 * @return array<string,mixed>|null Null while the device has not been collected yet.
 *
 * @throws Rest_Api_Error
 */
function rest_api_op_device_poll(int $id, array $row, array $params) : ?array {
	$device_id = rest_api_int($params['device_id'] ?? 0);
	$host      = rest_api_row(db_fetch_row_prepared('SELECT disabled, poller_id, total_polls
		FROM host
		WHERE id = ?',
		[$device_id]));

	if ($host === []) {
		throw new Rest_Api_Error(404, 'RESOURCE_NOT_FOUND', 'The device was deleted before it was collected');
	}

	if ($host['disabled'] === 'on') {
		$e = new Rest_Api_Error(400, 'DEVICE_DISABLED', 'The device was disabled before it was collected');

		$e->canonical = 'FAILED_PRECONDITION';

		throw $e;
	}

	$collector = rest_api_int($host['poller_id']);
	$polls     = rest_api_int($host['total_polls']);

	// the start of the collector's last finished cycle; last_update is truncated, so this is never late
	$cycle = rest_api_int(db_fetch_cell_prepared("SELECT FLOOR(UNIX_TIMESTAMP(last_update) - total_time)
		FROM poller
		WHERE id = ?
		AND last_update > '1971-01-01'",
		[$collector]));

	$ready = $collector === rest_api_int($params['collector'] ?? 0)
		&& $cycle > rest_api_int($params['requested'] ?? 0);

	if (!$ready) {
		// a device moved to another collector starts over from now
		$params['polls'] = $polls;

		if ($collector !== rest_api_int($params['collector'] ?? 0)) {
			$params['collector'] = $collector;
			$params['requested'] = rest_api_int(db_fetch_cell('SELECT UNIX_TIMESTAMP()'));
		}

		db_execute_prepared('UPDATE rest_api_operations
			SET params = ?
			WHERE id = ?',
			[json_encode($params), $id]);

		return null;
	}

	if ($polls <= rest_api_int($params['polls'] ?? 0)) {
		return null;
	}

	return rest_api_op_device_response($row, $device_id);
}
