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
 * Built-in resources for the flowview plugin. Queries run on the flowview
 * database connection, which may be a separate database. Report e-mail
 * recipients are never published.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_flowview() : array {
	$r = [];

	$r['listeners'] = [
		'title'       => 'Flow Listeners',
		'description' => 'NetFlow, sFlow and IPFIX listeners.',
		'realm'       => ['flowview_devices.php'],
		'from'        => 'plugin_flowview_devices AS d',
		'id'          => 'd.id',
		'fields'      => [
			'id'           => ['sql' => 'd.id',             'type' => 'int',      'description' => 'Listener id.'],
			'name'         => ['sql' => 'd.name',           'type' => 'string',   'description' => 'Listener name.', 'search' => true],
			'enabled'      => ['sql' => "d.enabled = 'on'", 'type' => 'bool',     'description' => 'True when enabled.'],
			'cmethod'      => ['sql' => 'd.cmethod',        'type' => 'int',      'description' => 'Collection method code.'],
			'bind_address' => ['sql' => 'd.bind_address',   'type' => 'string',   'description' => 'Bind address.'],
			'port'         => ['sql' => 'd.port',           'type' => 'int',      'description' => 'Listening port.'],
			'protocol'     => ['sql' => 'd.protocol',       'type' => 'string',   'description' => 'UDP or TCP.'],
			'allowfrom'    => ['sql' => 'd.allowfrom',      'type' => 'string',   'description' => 'Allowed sender address.'],
			'last_updated' => ['sql' => 'd.last_updated',   'type' => 'datetime', 'description' => 'Last change.'],
		],
		'default_sort' => 'name',
		'children'     => [
			'streams' => ['resource' => 'streams', 'field' => 'device_id'],
		],
	];

	$r['streams'] = [
		'title'       => 'Flow Streams',
		'description' => 'Exporters seen by each listener.',
		'realm'       => ['flowview_devices.php'],
		'item'        => false,
		'from'        => 'plugin_flowview_device_streams AS s',
		'id'          => 's.device_id',
		'key'         => ['s.ex_addr'],
		'fields'      => [
			'device_id'    => ['sql' => 's.device_id',            'type' => 'int',      'description' => 'Listener id.', 'link' => 'plugins/flowview/listeners'],
			'ex_addr'      => ['sql' => 's.ex_addr',              'type' => 'string',   'description' => 'Exporter address.', 'search' => true],
			'name'         => ['sql' => 's.name',                 'type' => 'string',   'description' => 'Exporter name.', 'search' => true],
			'version'      => ['sql' => 's.version',              'type' => 'string',   'description' => 'Flow protocol version.'],
			'app_profile'  => ['sql' => 's.app_profile_detected', 'type' => 'string',   'description' => 'Detected application profile.'],
			'last_updated' => ['sql' => 's.last_updated',         'type' => 'datetime', 'description' => 'Last flow received.'],
		],
		'default_sort' => 'ex_addr',
	];

	$r['queries'] = [
		'title'       => 'Flow Filters',
		'description' => 'Saved flow filters (queries).',
		'realm'       => ['flowview.php'],
		'from'        => 'plugin_flowview_queries AS q',
		'id'          => 'q.id',
		'fields'      => [
			'id'         => ['sql' => 'q.id',             'type' => 'int',    'description' => 'Filter id.'],
			'name'       => ['sql' => 'q.name',           'type' => 'string', 'description' => 'Filter name.', 'search' => true],
			'enabled'    => ['sql' => "q.enabled = 'on'", 'type' => 'bool',   'description' => 'True when enabled.'],
			'device_id'  => ['sql' => 'q.device_id',      'type' => 'int',    'description' => 'Listener id.', 'link' => 'plugins/flowview/listeners'],
			'ex_addr'    => ['sql' => 'q.ex_addr',        'type' => 'string', 'description' => 'Exporter address filter.'],
			'timespan'   => ['sql' => 'q.timespan',       'type' => 'int',    'description' => 'Cacti time span id (0 for custom dates).'],
			'startdate'  => ['sql' => 'q.startdate',      'type' => 'string', 'description' => 'Custom start.'],
			'enddate'    => ['sql' => 'q.enddate',        'type' => 'string', 'description' => 'Custom end.'],
			'statistics' => ['sql' => 'q.statistics',     'type' => 'int',    'description' => 'Statistics report code.'],
			'printed'    => ['sql' => 'q.printed',        'type' => 'int',    'description' => 'Printed report code.'],
			'sortfield'  => ['sql' => 'q.sortfield',      'type' => 'string', 'description' => 'Sort field.'],
			'graph_type' => ['sql' => 'q.graph_type',     'type' => 'string', 'description' => 'Chart type.'],
		],
		'default_fields' => ['id', 'name', 'enabled', 'device_id', 'timespan', 'statistics', 'printed'],
		'default_sort'   => 'name',
	];

	$r['schedules'] = [
		'title'       => 'Flow Report Schedules',
		'description' => 'Scheduled flow reports. E-mail recipients are not published.',
		'realm'       => ['flowview_schedules.php'],
		'from'        => 'plugin_flowview_schedules AS s
			LEFT JOIN plugin_flowview_queries AS q
			ON q.id = s.query_id',
		'id'          => 's.id',
		'fields'      => [
			'id'           => ['sql' => 's.id',                     'type' => 'int',      'description' => 'Schedule id.'],
			'title'        => ['sql' => 's.title',                  'type' => 'string',   'description' => 'Report title.', 'search' => true],
			'enabled'      => ['sql' => "s.enabled = 'on'",         'type' => 'bool',     'description' => 'True when enabled.'],
			'query_id'     => ['sql' => 's.query_id',               'type' => 'int',      'description' => 'Filter id.', 'link' => 'plugins/flowview/queries'],
			'query'        => ['sql' => 'q.name',                   'type' => 'string',   'description' => 'Filter name.'],
			'sendinterval' => ['sql' => 's.sendinterval',           'type' => 'int',      'description' => 'Interval, seconds.'],
			'start'        => ['sql' => 's.start',                  'type' => 'datetime', 'description' => 'First run.'],
			'lastsent'     => ['sql' => 'FROM_UNIXTIME(s.lastsent)', 'type' => 'datetime', 'description' => 'Last run.'],
		],
		'default_sort' => 'title',
	];

	return [
		'tag'        => 'Flowview',
		'connection' => 'flowview',
		'resources'  => $r,
	];
}
