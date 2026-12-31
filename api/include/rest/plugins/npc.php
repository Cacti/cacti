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
 * Built-in resources for the npc (Nagios Plugin for Cacti) plugin. Check
 * commands and their arguments are never published because they can hold
 * credentials.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_npc() : array {
	$realm   = ['npc.php'];
	$hstate  = "CASE hs.current_state WHEN 0 THEN 'up' WHEN 1 THEN 'down' WHEN 2 THEN 'unreachable' ELSE 'unknown' END";
	$sstate  = "CASE ss.current_state WHEN 0 THEN 'ok' WHEN 1 THEN 'warning' WHEN 2 THEN 'critical' ELSE 'unknown' END";
	$hstype  = "CASE hs.state_type WHEN 1 THEN 'hard' ELSE 'soft' END";
	$sstype  = "CASE ss.state_type WHEN 1 THEN 'hard' ELSE 'soft' END";

	$r = [];

	$r['hosts'] = [
		'title'       => 'Nagios Hosts',
		'description' => 'Nagios host status. The id is the Nagios host object id.',
		'realm'       => $realm,
		'from'        => 'npc_hoststatus AS hs
			INNER JOIN npc_objects AS o
			ON o.object_id = hs.host_object_id
			LEFT JOIN npc_hosts AS nh
			ON nh.host_object_id = hs.host_object_id
			LEFT JOIN host AS h
			ON h.npc_host_object_id = hs.host_object_id',
		'id'          => 'hs.host_object_id',
		'fields'      => [
			'id'                   => ['sql' => 'hs.host_object_id',               'type' => 'int',      'description' => 'Nagios host object id.'],
			'name'                 => ['sql' => 'o.name1',                         'type' => 'string',   'description' => 'Host name.', 'search' => true],
			'alias'                => ['sql' => 'nh.alias',                        'type' => 'string',   'description' => 'Alias.', 'search' => true],
			'address'              => ['sql' => 'nh.address',                      'type' => 'string',   'description' => 'Address.', 'search' => true],
			'cacti_host_id'        => ['sql' => 'h.id',                            'type' => 'int',      'description' => 'Linked Cacti device id.', 'link' => 'devices'],
			'current_state'        => ['sql' => 'hs.current_state',                'type' => 'int',      'description' => 'State: 0 up, 1 down, 2 unreachable.', 'enum' => [0, 1, 2]],
			'state_text'           => ['sql' => $hstate,                           'type' => 'string',   'description' => 'State as text.', 'enum' => ['up', 'down', 'unreachable'], 'ops' => ['eq', 'in']],
			'state_type'           => ['sql' => $hstype,                           'type' => 'string',   'description' => 'soft or hard.', 'ops' => ['eq']],
			'output'               => ['sql' => 'hs.output',                       'type' => 'string',   'description' => 'Last check output.', 'search' => true],
			'perfdata'             => ['sql' => 'hs.perfdata',                     'type' => 'string',   'description' => 'Performance data.'],
			'current_attempt'      => ['sql' => 'hs.current_check_attempt',        'type' => 'int',      'description' => 'Current check attempt.'],
			'max_attempts'         => ['sql' => 'hs.max_check_attempts',           'type' => 'int',      'description' => 'Maximum check attempts.'],
			'last_check'           => ['sql' => 'hs.last_check',                   'type' => 'datetime', 'description' => 'Last check.'],
			'next_check'           => ['sql' => 'hs.next_check',                   'type' => 'datetime', 'description' => 'Next check.'],
			'last_state_change'    => ['sql' => 'hs.last_state_change',            'type' => 'datetime', 'description' => 'Last state change.'],
			'acknowledged'         => ['sql' => 'hs.problem_has_been_acknowledged = 1', 'type' => 'bool',  'description' => 'True when the problem is acknowledged.'],
			'flapping'             => ['sql' => 'hs.is_flapping = 1',              'type' => 'bool',     'description' => 'True when flapping.'],
			'in_downtime'          => ['sql' => 'hs.scheduled_downtime_depth > 0', 'type' => 'bool',     'description' => 'True during scheduled downtime.'],
			'notifications'        => ['sql' => 'hs.notifications_enabled = 1',    'type' => 'bool',     'description' => 'True when notifications are enabled.'],
			'active_checks'        => ['sql' => 'hs.active_checks_enabled = 1',    'type' => 'bool',     'description' => 'True when active checks are enabled.'],
			'latency'              => ['sql' => 'hs.latency',                      'type' => 'float',    'description' => 'Check latency, seconds.'],
			'execution_time'       => ['sql' => 'hs.execution_time',               'type' => 'float',    'description' => 'Check execution time, seconds.'],
		],
		'default_fields' => ['id', 'name', 'address', 'cacti_host_id', 'state_text', 'state_type', 'output', 'last_check', 'acknowledged', 'in_downtime'],
		'default_sort'   => 'name',
		'children'       => [
			'services' => ['resource' => 'services', 'field' => 'host_object_id'],
		],
	];

	$r['services'] = [
		'title'       => 'Nagios Services',
		'description' => 'Nagios service status. The id is the Nagios service object id.',
		'realm'       => $realm,
		'from'        => 'npc_servicestatus AS ss
			INNER JOIN npc_objects AS o
			ON o.object_id = ss.service_object_id
			LEFT JOIN npc_services AS sv
			ON sv.service_object_id = ss.service_object_id',
		'id'          => 'ss.service_object_id',
		'fields'      => [
			'id'                => ['sql' => 'ss.service_object_id',            'type' => 'int',      'description' => 'Nagios service object id.'],
			'host_object_id'    => ['sql' => 'sv.host_object_id',               'type' => 'int',      'description' => 'Nagios host object id.', 'link' => 'plugins/npc/hosts'],
			'host'              => ['sql' => 'o.name1',                         'type' => 'string',   'description' => 'Host name.', 'search' => true],
			'service'           => ['sql' => 'o.name2',                         'type' => 'string',   'description' => 'Service description.', 'search' => true],
			'display_name'      => ['sql' => 'sv.display_name',                 'type' => 'string',   'description' => 'Display name.'],
			'current_state'     => ['sql' => 'ss.current_state',                'type' => 'int',      'description' => 'State: 0 ok, 1 warning, 2 critical, 3 unknown.', 'enum' => [0, 1, 2, 3]],
			'state_text'        => ['sql' => $sstate,                           'type' => 'string',   'description' => 'State as text.', 'enum' => ['ok', 'warning', 'critical', 'unknown'], 'ops' => ['eq', 'in']],
			'state_type'        => ['sql' => $sstype,                           'type' => 'string',   'description' => 'soft or hard.', 'ops' => ['eq']],
			'output'            => ['sql' => 'ss.output',                       'type' => 'string',   'description' => 'Last check output.', 'search' => true],
			'perfdata'          => ['sql' => 'ss.perfdata',                     'type' => 'string',   'description' => 'Performance data.'],
			'current_attempt'   => ['sql' => 'ss.current_check_attempt',        'type' => 'int',      'description' => 'Current check attempt.'],
			'max_attempts'      => ['sql' => 'ss.max_check_attempts',           'type' => 'int',      'description' => 'Maximum check attempts.'],
			'last_check'        => ['sql' => 'ss.last_check',                   'type' => 'datetime', 'description' => 'Last check.'],
			'next_check'        => ['sql' => 'ss.next_check',                   'type' => 'datetime', 'description' => 'Next check.'],
			'last_state_change' => ['sql' => 'ss.last_state_change',            'type' => 'datetime', 'description' => 'Last state change.'],
			'acknowledged'      => ['sql' => 'ss.problem_has_been_acknowledged = 1', 'type' => 'bool',  'description' => 'True when the problem is acknowledged.'],
			'flapping'          => ['sql' => 'ss.is_flapping = 1',              'type' => 'bool',     'description' => 'True when flapping.'],
			'in_downtime'       => ['sql' => 'ss.scheduled_downtime_depth > 0', 'type' => 'bool',     'description' => 'True during scheduled downtime.'],
			'notifications'     => ['sql' => 'ss.notifications_enabled = 1',    'type' => 'bool',     'description' => 'True when notifications are enabled.'],
			'latency'           => ['sql' => 'ss.latency',                      'type' => 'float',    'description' => 'Check latency, seconds.'],
			'execution_time'    => ['sql' => 'ss.execution_time',               'type' => 'float',    'description' => 'Check execution time, seconds.'],
		],
		'default_fields' => ['id', 'host', 'service', 'state_text', 'state_type', 'output', 'last_check', 'acknowledged', 'in_downtime'],
		'default_sort'   => 'host,service',
	];

	$r['stateHistory'] = [
		'title'       => 'Nagios State History',
		'description' => 'Host and service state changes.',
		'realm'       => $realm,
		'from'        => 'npc_statehistory AS sh
			INNER JOIN npc_objects AS o
			ON o.object_id = sh.object_id',
		'id'          => 'sh.statehistory_id',
		'cost'        => 2,
		'fields'      => [
			'id'         => ['sql' => 'sh.statehistory_id', 'type' => 'int',      'description' => 'History id.'],
			'state_time' => ['sql' => 'sh.state_time',      'type' => 'datetime', 'description' => 'Time of the change.'],
			'object_id'  => ['sql' => 'sh.object_id',       'type' => 'int',      'description' => 'Nagios host or service object id.'],
			'host'       => ['sql' => 'o.name1',            'type' => 'string',   'description' => 'Host name.', 'search' => true],
			'service'    => ['sql' => 'o.name2',            'type' => 'string',   'description' => 'Service description (blank for host changes).', 'search' => true],
			'state'      => ['sql' => 'sh.state',           'type' => 'int',      'description' => 'New state code.'],
			'last_state' => ['sql' => 'sh.last_state',      'type' => 'int',      'description' => 'Previous state code.'],
			'hard'       => ['sql' => 'sh.state_type = 1',  'type' => 'bool',     'description' => 'True for hard state changes.'],
			'attempt'    => ['sql' => 'sh.current_check_attempt', 'type' => 'int', 'description' => 'Check attempt.'],
			'output'     => ['sql' => 'sh.output',          'type' => 'string',   'description' => 'Check output.'],
		],
		'default_sort' => '-state_time',
	];

	return [
		'tag'       => 'NPC',
		'resources' => $r,
	];
}
