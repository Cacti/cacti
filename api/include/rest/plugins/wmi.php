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
 * Built-in resources for the wmi plugin. WMI accounts are never published.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_wmi() : array {
	$r = [];

	$r['queries'] = [
		'title'       => 'WMI Queries',
		'description' => 'WQL queries the WMI plugin runs against Windows devices.',
		'realm'       => ['wmi_queries.php'],
		'from'        => 'wmi_wql_queries AS q',
		'id'          => 'q.id',
		'fields'      => [
			'id'          => ['sql' => 'q.id',             'type' => 'int',    'description' => 'Query id.'],
			'name'        => ['sql' => 'q.name',           'type' => 'string', 'description' => 'Query name.', 'search' => true],
			'enabled'     => ['sql' => "q.enabled = 'on'", 'type' => 'bool',   'description' => 'True when enabled.'],
			'frequency'   => ['sql' => 'q.frequency',      'type' => 'int',    'description' => 'Run frequency, seconds.'],
			'namespace'   => ['sql' => 'q.namespace',      'type' => 'string', 'description' => 'WMI namespace.'],
			'query'       => ['sql' => 'q.query',          'type' => 'string', 'description' => 'WQL query.', 'search' => true],
			'primary_key' => ['sql' => 'q.primary_key',    'type' => 'string', 'description' => 'Column that identifies each result row.'],
		],
		'default_sort' => 'name',
	];

	return [
		'tag'       => 'WMI',
		'resources' => $r,
	];
}
