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
 * Built-in resources for the gpsmap plugin: device coordinates for maps.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_gpsmap() : array {
	$status = "CASE h.status WHEN 0 THEN 'unknown' WHEN 1 THEN 'down' WHEN 2 THEN 'recovering' WHEN 3 THEN 'up' ELSE 'unknown' END";

	$r = [];

	$r['devices'] = [
		'title'       => 'Map Devices',
		'description' => 'Devices with GPS coordinates and coverage radius, ready to plot on a map.',
		'realm'       => ['gpsmap.php'],
		'from'        => 'host AS h
			LEFT JOIN sites AS s
			ON s.id = h.site_id',
		'where'       => "h.deleted = '' AND h.latitude <> '' AND h.longitude <> ''",
		'id'          => 'h.id',
		'acl'         => ['device' => 'h.id'],
		'fields'      => [
			'id'          => ['sql' => 'h.id',          'type' => 'int',    'description' => 'Device id.', 'link' => 'devices'],
			'description' => ['sql' => 'h.description', 'type' => 'string', 'description' => 'Device description.', 'search' => true],
			'hostname'    => ['sql' => 'h.hostname',    'type' => 'string', 'description' => 'Hostname.', 'search' => true],
			'site_id'     => ['sql' => 'h.site_id',     'type' => 'int',    'description' => 'Site id.', 'link' => 'sites'],
			'site'        => ['sql' => 's.name',        'type' => 'string', 'description' => 'Site name.'],
			'latitude'    => ['sql' => 'h.latitude',    'type' => 'float',  'description' => 'Latitude.'],
			'longitude'   => ['sql' => 'h.longitude',   'type' => 'float',  'description' => 'Longitude.'],
			'coverage'    => ['sql' => 'h.GPScoverage', 'type' => 'int',    'description' => 'Coverage radius drawn on the map.'],
			'status'      => ['sql' => 'h.status',      'type' => 'int',    'description' => 'Status code: 0 unknown, 1 down, 2 recovering, 3 up.', 'enum' => [0, 1, 2, 3]],
			'status_text' => ['sql' => $status,         'type' => 'string', 'description' => 'Status as text.', 'enum' => ['unknown', 'down', 'recovering', 'up'], 'ops' => ['eq', 'in']],
		],
		'default_sort' => 'description',
	];

	return [
		'tag'       => 'GPS Map',
		'resources' => $r,
	];
}
