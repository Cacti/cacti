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
 * Built-in resources for the audit plugin. Only event metadata is
 * published: the posted form data, object snapshots and event details can
 * contain secrets and are never returned.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_audit() : array {
	$r = [];

	$r['events'] = [
		'title'       => 'Audit Events',
		'description' => 'Audit trail of changes made in Cacti (metadata only; posted data and object snapshots are not published).',
		'realm'       => ['audit.php', 'audit_manage.php'],
		'from'        => 'audit_log AS al
			LEFT JOIN user_auth AS ua
			ON ua.id = al.user_id',
		'id'          => 'al.id',
		'cost'        => 2,
		'fields'      => [
			'id'                => ['sql' => 'al.id',                'type' => 'int',      'description' => 'Event id.'],
			'event_time'        => ['sql' => 'al.event_time',        'type' => 'datetime', 'description' => 'Event time.'],
			'user_id'           => ['sql' => 'al.user_id',           'type' => 'int',      'description' => 'User id.'],
			'username'          => ['sql' => 'ua.username',          'type' => 'string',   'description' => 'User name.', 'search' => true],
			'page'              => ['sql' => 'al.page',              'type' => 'string',   'description' => 'Page.', 'search' => true],
			'action'            => ['sql' => 'al.action',            'type' => 'string',   'description' => 'Action.', 'search' => true],
			'request_status'    => ['sql' => 'al.request_status',    'type' => 'string',   'description' => 'Request status.'],
			'ip_address'        => ['sql' => 'al.ip_address',        'type' => 'string',   'description' => 'Client address.'],
			'user_agent'        => ['sql' => 'al.user_agent',        'type' => 'string',   'description' => 'Client user agent.'],
			'event_type'        => ['sql' => 'al.event_type',        'type' => 'string',   'description' => 'Event type.'],
			'event_category'    => ['sql' => 'al.event_category',    'type' => 'string',   'description' => 'Event category.'],
			'severity'          => ['sql' => 'al.severity',          'type' => 'string',   'description' => 'Severity.'],
			'actor_type'        => ['sql' => 'al.actor_type',        'type' => 'string',   'description' => 'Actor type.'],
			'target_type'       => ['sql' => 'al.target_type',       'type' => 'string',   'description' => 'Target object type.'],
			'target_id'         => ['sql' => 'al.target_id',         'type' => 'string',   'description' => 'Target object id.'],
			'operation_outcome' => ['sql' => 'al.operation_outcome', 'type' => 'string',   'description' => 'Outcome.'],
			'outcome_reason'    => ['sql' => 'al.outcome_reason',    'type' => 'string',   'description' => 'Outcome reason.'],
			'http_method'       => ['sql' => 'al.http_method',       'type' => 'string',   'description' => 'HTTP method.'],
			'http_status'       => ['sql' => 'al.http_status',       'type' => 'int',      'description' => 'HTTP status.'],
			'duration_ms'       => ['sql' => 'al.duration_ms',       'type' => 'int',      'description' => 'Duration, ms.'],
			'event_uuid'        => ['sql' => 'al.event_uuid',        'type' => 'string',   'description' => 'Event UUID.'],
			'correlation_id'    => ['sql' => 'al.correlation_id',    'type' => 'string',   'description' => 'Correlation id.'],
		],
		'default_fields' => ['id', 'event_time', 'username', 'page', 'action', 'ip_address', 'event_type', 'operation_outcome'],
		'default_sort'   => '-id',
	];

	return [
		'tag'       => 'Audit',
		'resources' => $r,
	];
}
