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
 * Built-in resources for the weathermap plugin. Map permissions from the
 * weathermap Map Permissions page are honored; the raw map configuration
 * is not published.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_weathermap() : array {
	$r = [];

	$r['maps'] = [
		'title'        => 'Weathermaps',
		'description'  => 'Network weathermaps the caller may view.',
		'realm'        => ['weathermap-cacti-plugin.php'],
		'from'         => 'weathermap_maps AS m
			LEFT JOIN weathermap_groups AS g
			ON g.id = m.group_id',
		'id'           => 'm.id',
		'acl_callback' => 'rest_api_builtin_weathermap_acl',
		'fields'       => [
			'id'           => ['sql' => 'm.id',                                     'type' => 'int',      'description' => 'Map id.'],
			'title'        => ['sql' => 'm.titlecache',                             'type' => 'string',   'description' => 'Map title.', 'search' => true],
			'configfile'   => ['sql' => 'm.configfile',                             'type' => 'string',   'description' => 'Configuration file name.', 'search' => true],
			'group_id'     => ['sql' => 'm.group_id',                               'type' => 'int',      'description' => 'Group id.'],
			'group'        => ['sql' => 'g.name',                                   'type' => 'string',   'description' => 'Group name.'],
			'active'       => ['sql' => "m.active = 'on'",                          'type' => 'bool',     'description' => 'True when the map is drawn.'],
			'warncount'    => ['sql' => 'm.warncount',                              'type' => 'int',      'description' => 'Warnings from the last run.'],
			'duration'     => ['sql' => 'm.duration',                               'type' => 'float',    'description' => 'Last draw time, seconds.'],
			'last_runtime' => ['sql' => 'FROM_UNIXTIME(NULLIF(m.last_runtime, 0))', 'type' => 'datetime', 'description' => 'Last draw.'],
			'schedule'     => ['sql' => 'm.schedule',                               'type' => 'string',   'description' => 'Schedule (* for every poll).'],
			'sortorder'    => ['sql' => 'm.sortorder',                              'type' => 'int',      'description' => 'Display order.'],
		],
		'default_fields' => ['id', 'title', 'group', 'active', 'warncount', 'last_runtime'],
		'default_sort'   => 'sortorder',
	];

	return [
		'tag'       => 'Weathermap',
		'resources' => $r,
	];
}

/**
 * Maps granted to everyone (user 0) or to the caller.
 *
 * @param int $user_id Caller.
 *
 * @return string
 */
function rest_api_builtin_weathermap_acl(int $user_id) : string {
	return 'm.id IN (SELECT wa.mapid FROM weathermap_auth AS wa WHERE wa.userid IN (0, ' . (int) $user_id . '))';
}
