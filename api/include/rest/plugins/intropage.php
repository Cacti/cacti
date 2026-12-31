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
 * Built-in resources for the intropage plugin: the trend counters behind
 * the dashboard panels (devices down, thresholds triggered, poller time,
 * ...). Rows recorded for other users are not returned.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_intropage() : array {
	$r = [];

	$r['trends'] = [
		'title'        => 'Dashboard Trends',
		'description'  => 'Trend values the dashboard records over time. Filter on the trend name, for example filter=display_name=host.',
		'realm'        => ['intropage.php'],
		'item'         => false,
		'from'         => 'plugin_intropage_trends AS t',
		'id'           => 't.cur_timestamp',
		'key'          => ['t.name'],
		'acl_callback' => 'rest_api_builtin_intropage_acl',
		'fields'       => [
			'name'      => ['sql' => 't.name',          'type' => 'string',   'description' => 'Trend name.', 'search' => true],
			'value'     => ['sql' => 't.value',         'type' => 'string',   'description' => 'Recorded value.'],
			'timestamp' => ['sql' => 't.cur_timestamp', 'type' => 'datetime', 'description' => 'Time recorded.'],
			'user_id'   => ['sql' => 't.user_id',       'type' => 'int',      'description' => 'Owner (0 for global trends).'],
		],
		'default_sort' => '-timestamp',
	];

	return [
		'tag'       => 'Intropage',
		'resources' => $r,
	];
}

/**
 * Global trends plus the caller's own.
 *
 * @param int $user_id Caller.
 *
 * @return string
 */
function rest_api_builtin_intropage_acl(int $user_id) : string {
	return 't.user_id IN (0, ' . (int) $user_id . ')';
}
