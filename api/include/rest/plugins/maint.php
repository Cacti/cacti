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
 * Built-in resources for the maint plugin.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_maint() : array {
	$type   = "CASE ms.mtype WHEN 1 THEN 'one_time' WHEN 2 THEN 'recurring' ELSE 'unknown' END";
	$active = "(ms.enabled = 'on' AND ms.stime <= UNIX_TIMESTAMP() AND ms.etime >= UNIX_TIMESTAMP())";
	$member = "CASE mh.type WHEN 1 THEN 'device' WHEN 3 THEN 'webseer' ELSE 'other' END";

	$r = [];

	$r['schedules'] = [
		'title'       => 'Maintenance Schedules',
		'description' => 'Maintenance windows. For recurring schedules start and end are the current or next window.',
		'realm'       => ['maint.php'],
		'from'        => 'plugin_maint_schedules AS ms',
		'id'          => 'ms.id',
		'fields'      => [
			'id'        => ['sql' => 'ms.id',                    'type' => 'int',      'description' => 'Schedule id.'],
			'name'      => ['sql' => 'ms.name',                  'type' => 'string',   'description' => 'Schedule name.', 'search' => true],
			'enabled'   => ['sql' => "ms.enabled = 'on'",        'type' => 'bool',     'description' => 'True when enabled.'],
			'mtype'     => ['sql' => 'ms.mtype',                 'type' => 'int',      'description' => 'Type: 1 one time, 2 recurring.', 'enum' => [1, 2]],
			'type_text' => ['sql' => $type,                      'type' => 'string',   'description' => 'Type as text.', 'enum' => ['one_time', 'recurring'], 'ops' => ['eq', 'in']],
			'start'     => ['sql' => 'FROM_UNIXTIME(ms.stime)',  'type' => 'datetime', 'description' => 'Window start.'],
			'end'       => ['sql' => 'FROM_UNIXTIME(ms.etime)',  'type' => 'datetime', 'description' => 'Window end.'],
			'interval'  => ['sql' => 'ms.minterval',             'type' => 'int',      'description' => 'Repeat interval in seconds (recurring schedules).'],
			'active'    => ['sql' => $active,                    'type' => 'bool',     'description' => 'True when the window is in effect now.'],
		],
		'default_sort' => 'name',
		'children'     => [
			'members' => ['resource' => 'members', 'field' => 'schedule_id'],
		],
	];

	$r['members'] = [
		'title'       => 'Maintenance Members',
		'description' => 'Devices and other objects covered by a maintenance schedule.',
		'realm'       => ['maint.php'],
		'item'        => false,
		'from'        => 'plugin_maint_hosts AS mh
			LEFT JOIN host AS h
			ON h.id = mh.host
			AND mh.type = 1',
		'id'          => 'mh.schedule',
		'key'         => ['mh.type', 'mh.host'],
		'fields'      => [
			'schedule_id' => ['sql' => 'mh.schedule',   'type' => 'int',    'description' => 'Schedule id.', 'link' => 'plugins/maint/schedules'],
			'type'        => ['sql' => 'mh.type',       'type' => 'int',    'description' => 'Member type: 1 device, 3 webseer URL.'],
			'type_text'   => ['sql' => $member,         'type' => 'string', 'description' => 'Member type as text.', 'ops' => ['eq', 'in']],
			'member_id'   => ['sql' => 'mh.host',       'type' => 'int',    'description' => 'Device id (type 1) or URL id (type 3).'],
			'device'      => ['sql' => 'h.description', 'type' => 'string', 'description' => 'Device description for device members.', 'search' => true],
		],
		'default_sort' => 'schedule_id',
	];

	return [
		'tag'       => 'Maint',
		'resources' => $r,
	];
}
