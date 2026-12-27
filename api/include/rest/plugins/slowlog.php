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
 * Built-in resources for the slowlog plugin. The original statement text,
 * which can contain literal values, is never published; the normalized
 * query needs the Slow Log Management realm.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_slowlog() : array {
	$realm = ['slowlog.php'];

	$r = [];

	$r['logs'] = [
		'title'       => 'Slow Logs',
		'description' => 'Imported MySQL/MariaDB slow query logs.',
		'realm'       => $realm,
		'from'        => 'plugin_slowlog AS l',
		'id'          => 'l.logid',
		'fields'      => [
			'id'           => ['sql' => 'l.logid',              'type' => 'int',      'description' => 'Log id.'],
			'description'  => ['sql' => 'l.description',        'type' => 'string',   'description' => 'Description.', 'search' => true],
			'import_date'  => ['sql' => 'l.import_date',        'type' => 'datetime', 'description' => 'Import time.'],
			'import_lines' => ['sql' => 'l.import_lines',       'type' => 'int',      'description' => 'Lines imported.'],
			'status'       => ['sql' => 'l.import_text_status', 'type' => 'string',   'description' => 'Import status.'],
			'start_time'   => ['sql' => 'l.start_time',         'type' => 'datetime', 'description' => 'First entry.'],
			'end_time'     => ['sql' => 'l.end_time',           'type' => 'datetime', 'description' => 'Last entry.'],
		],
		'default_sort' => '-import_date',
		'children'     => [
			'queries' => ['resource' => 'queries', 'field' => 'log_id'],
		],
	];

	$r['queries'] = [
		'title'       => 'Slow Queries',
		'description' => 'Slow query log entries with their timing and row counts.',
		'realm'       => $realm,
		'from'        => 'plugin_slowlog_details AS d',
		'id'          => 'd.logentry',
		'cost'        => 2,
		'fields'      => [
			'id'            => ['sql' => 'd.logentry',      'type' => 'int',      'description' => 'Entry id.'],
			'log_id'        => ['sql' => 'd.logid',         'type' => 'int',      'description' => 'Log id.', 'link' => 'plugins/slowlog/logs'],
			'date'          => ['sql' => 'd.date',          'type' => 'datetime', 'description' => 'Execution time.'],
			'db_account'    => ['sql' => 'd.user',          'type' => 'string',   'description' => 'Database account that ran the query.'],
			'client_host'   => ['sql' => 'd.host',          'type' => 'string',   'description' => 'Client host.'],
			'ip_address'    => ['sql' => 'd.ip_address',    'type' => 'string',   'description' => 'Client address.'],
			'db_schema'     => ['sql' => 'd.`schema`',      'type' => 'string',   'description' => 'Default schema.'],
			'query_time'    => ['sql' => 'd.query_time',    'type' => 'float',    'description' => 'Query time, seconds.'],
			'lock_time'     => ['sql' => 'd.lock_time',     'type' => 'float',    'description' => 'Lock time, seconds.'],
			'rows_sent'     => ['sql' => 'd.rows_sent',     'type' => 'int',      'description' => 'Rows sent.'],
			'rows_examined' => ['sql' => 'd.rows_examined', 'type' => 'int',      'description' => 'Rows examined.'],
			'rows_affected' => ['sql' => 'd.rows_affected', 'type' => 'int',      'description' => 'Rows affected.'],
			'bytes_sent'    => ['sql' => 'd.bytes_sent',    'type' => 'int',      'description' => 'Bytes sent.'],
			'query'         => ['sql' => 'd.query',         'type' => 'string',   'description' => 'Normalized query text. Requires the Slow Log Management realm.', 'realm' => ['slowlog_manage.php'], 'ops' => ['like']],
		],
		'default_fields' => ['id', 'log_id', 'date', 'db_account', 'db_schema', 'query_time', 'lock_time', 'rows_sent', 'rows_examined'],
		'default_sort'   => '-query_time',
	];

	return [
		'tag'       => 'Slowlog',
		'resources' => $r,
	];
}
