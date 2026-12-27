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
 * Built-in resources for the gexport plugin. Remote login details (user,
 * password, private key) are never published.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_gexport() : array {
	$status = "CASE ge.status WHEN 0 THEN 'idle' WHEN 1 THEN 'running' WHEN 2 THEN 'error' ELSE 'unknown' END";

	$r = [];

	$r['exports'] = [
		'title'       => 'Graph Exports',
		'description' => 'Graph export definitions and their last run.',
		'realm'       => ['gexport.php'],
		'from'        => 'graph_exports AS ge',
		'id'          => 'ge.id',
		'fields'      => [
			'id'                  => ['sql' => 'ge.id',                  'type' => 'int',      'description' => 'Export id.'],
			'name'                => ['sql' => 'ge.name',                'type' => 'string',   'description' => 'Export name.', 'search' => true],
			'enabled'             => ['sql' => "ge.enabled = 'on'",      'type' => 'bool',     'description' => 'True when enabled.'],
			'export_type'         => ['sql' => 'ge.export_type',         'type' => 'string',   'description' => 'Destination type (local, ftp, sftp, scp, rsync, ...).'],
			'export_presentation' => ['sql' => 'ge.export_presentation', 'type' => 'string',   'description' => 'Presentation (tree, preview).'],
			'export_timing'       => ['sql' => 'ge.export_timing',       'type' => 'string',   'description' => 'Schedule (periodic, hourly, daily, disabled).'],
			'export_directory'    => ['sql' => 'ge.export_directory',    'type' => 'string',   'description' => 'Destination directory.'],
			'export_host'         => ['sql' => 'ge.export_host',         'type' => 'string',   'description' => 'Remote host for remote destinations.'],
			'graph_tree'          => ['sql' => 'ge.graph_tree',          'type' => 'string',   'description' => 'Trees exported.'],
			'graph_site'          => ['sql' => 'ge.graph_site',          'type' => 'string',   'description' => 'Sites exported.'],
			'status'              => ['sql' => 'ge.status',              'type' => 'int',      'description' => 'Status code.'],
			'status_text'         => ['sql' => $status,                  'type' => 'string',   'description' => 'Status as text.', 'ops' => ['eq', 'in']],
			'next_start'          => ['sql' => 'ge.next_start',          'type' => 'datetime', 'description' => 'Next run.'],
			'last_started'        => ['sql' => 'ge.last_started',        'type' => 'datetime', 'description' => 'Last start.'],
			'last_ended'          => ['sql' => 'ge.last_ended',          'type' => 'datetime', 'description' => 'Last end.'],
			'last_errored'        => ['sql' => 'ge.last_errored',        'type' => 'datetime', 'description' => 'Last error time.'],
			'last_error'          => ['sql' => 'ge.last_error',          'type' => 'string',   'description' => 'Last error.'],
			'last_runtime'        => ['sql' => 'ge.last_runtime',        'type' => 'float',    'description' => 'Last run time, seconds.'],
			'total_graphs'        => ['sql' => 'ge.total_graphs',        'type' => 'int',      'description' => 'Graphs exported in the last run.'],
		],
		'default_fields' => ['id', 'name', 'enabled', 'export_type', 'export_timing', 'status_text', 'last_started', 'last_runtime', 'total_graphs', 'last_error'],
		'default_sort'   => 'name',
	];

	return [
		'tag'       => 'Gexport',
		'resources' => $r,
	];
}
