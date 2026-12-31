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
 * Built-in resources for the syslog plugin. Queries run on the syslog
 * database connection, which may be a separate database. Alert commands
 * and e-mail recipients are never published.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_syslog() : array {
	$r = [];

	$r['messages'] = [
		'title'       => 'Syslog Messages',
		'description' => 'Syslog messages. The table can be very large: filter on logtime, host or priority, and keep page_size small.',
		'realm'       => ['syslog.php'],
		'from'        => 'syslog AS s
			LEFT JOIN syslog_hosts AS sh
			ON sh.host_id = s.host_id
			LEFT JOIN syslog_facilities AS sf
			ON sf.facility_id = s.facility_id
			LEFT JOIN syslog_priorities AS sp
			ON sp.priority_id = s.priority_id
			LEFT JOIN syslog_programs AS sg
			ON sg.program_id = s.program_id',
		'id'          => 's.seq',
		'cost'        => 3,
		'fields'      => [
			'id'          => ['sql' => 's.seq',         'type' => 'int',      'description' => 'Message sequence number.'],
			'logtime'     => ['sql' => 's.logtime',     'type' => 'datetime', 'description' => 'Time the message was logged.'],
			'host'        => ['sql' => 'sh.host',       'type' => 'string',   'description' => 'Sending host.', 'search' => true],
			'host_id'     => ['sql' => 's.host_id',     'type' => 'int',      'description' => 'Syslog host id.', 'link' => 'plugins/syslog/hosts'],
			'facility'    => ['sql' => 'sf.facility',   'type' => 'string',   'description' => 'Facility name.'],
			'facility_id' => ['sql' => 's.facility_id', 'type' => 'int',      'description' => 'Facility id.'],
			'priority'    => ['sql' => 'sp.priority',   'type' => 'string',   'description' => 'Priority name.'],
			'priority_id' => ['sql' => 's.priority_id', 'type' => 'int',      'description' => 'Priority id (lower is more severe).'],
			'program'     => ['sql' => 'sg.program',    'type' => 'string',   'description' => 'Program name.', 'search' => true],
			'program_id'  => ['sql' => 's.program_id',  'type' => 'int',      'description' => 'Program id.'],
			'message'     => ['sql' => 's.message',     'type' => 'string',   'description' => 'Message text.', 'search' => true, 'ops' => ['like']],
		],
		'default_fields' => ['id', 'logtime', 'host', 'facility', 'priority', 'program', 'message'],
		'default_sort'   => '-id',
	];

	$r['hosts'] = [
		'title'       => 'Syslog Hosts',
		'description' => 'Hosts that have sent syslog messages.',
		'realm'       => ['syslog.php'],
		'from'        => 'syslog_hosts AS sh',
		'id'          => 'sh.host_id',
		'fields'      => [
			'id'           => ['sql' => 'sh.host_id',      'type' => 'int',      'description' => 'Syslog host id.'],
			'host'         => ['sql' => 'sh.host',         'type' => 'string',   'description' => 'Host name or address.', 'search' => true],
			'last_updated' => ['sql' => 'sh.last_updated', 'type' => 'datetime', 'description' => 'Last message time.'],
		],
		'default_sort' => 'host',
		'children'     => [
			'messages' => ['resource' => 'messages', 'field' => 'host_id'],
		],
	];

	$r['alertLog'] = [
		'title'       => 'Syslog Alert Log',
		'description' => 'Messages that matched an alert rule.',
		'realm'       => ['syslog.php'],
		'from'        => 'syslog_logs AS sl
			LEFT JOIN syslog_alert AS sa
			ON sa.id = sl.alert_id',
		'id'          => 'sl.seq',
		'cost'        => 2,
		'fields'      => [
			'id'       => ['sql' => 'sl.seq',      'type' => 'int',      'description' => 'Alert log id.'],
			'alert_id' => ['sql' => 'sl.alert_id', 'type' => 'int',      'description' => 'Alert rule id.', 'link' => 'plugins/syslog/alertRules'],
			'alert'    => ['sql' => 'sa.name',     'type' => 'string',   'description' => 'Alert rule name.'],
			'logtime'  => ['sql' => 'sl.logtime',  'type' => 'datetime', 'description' => 'Time of the matching message.'],
			'host'     => ['sql' => 'sl.host',     'type' => 'string',   'description' => 'Sending host.', 'search' => true],
			'count'    => ['sql' => 'sl.count',    'type' => 'int',      'description' => 'Number of messages in this alert.'],
			'message'  => ['sql' => 'sl.logmsg',   'type' => 'string',   'description' => 'Message text.', 'search' => true, 'ops' => ['like']],
		],
		'default_sort' => '-logtime',
	];

	$r['alertRules'] = [
		'title'       => 'Syslog Alert Rules',
		'description' => 'Alert rules. Commands and e-mail recipients are not published.',
		'realm'       => ['syslog_alerts.php'],
		'from'        => 'syslog_alert AS sa',
		'id'          => 'sa.id',
		'fields'      => [
			'id'        => ['sql' => 'sa.id',              'type' => 'int',    'description' => 'Rule id.'],
			'name'      => ['sql' => 'sa.name',            'type' => 'string', 'description' => 'Rule name.', 'search' => true],
			'enabled'   => ['sql' => "sa.enabled = 'on'",  'type' => 'bool',   'description' => 'True when enabled.'],
			'severity'  => ['sql' => 'sa.severity',        'type' => 'int',    'description' => 'Severity: 0 notice, 1 warning, 2 critical.', 'enum' => [0, 1, 2]],
			'method'    => ['sql' => 'sa.method',          'type' => 'int',    'description' => 'Method: 0 individual, 1 threshold.'],
			'num'       => ['sql' => 'sa.num',             'type' => 'int',    'description' => 'Threshold message count.'],
			'type'      => ['sql' => 'sa.type',            'type' => 'string', 'description' => 'Match type (messageb, messagec, messagee, host, facility, sql).'],
			'match'     => ['sql' => 'sa.message',         'type' => 'string', 'description' => 'Match string.', 'ops' => ['like']],
			'notes'     => ['sql' => 'sa.notes',           'type' => 'string', 'description' => 'Notes.', 'ops' => []],
		],
		'default_sort' => 'name',
		'children'     => [
			'log' => ['resource' => 'alertLog', 'field' => 'alert_id'],
		],
	];

	$r['removalRules'] = [
		'title'       => 'Syslog Removal Rules',
		'description' => 'Rules that delete or move matching messages.',
		'realm'       => ['syslog_removal.php'],
		'from'        => 'syslog_remove AS sr',
		'id'          => 'sr.id',
		'fields'      => [
			'id'      => ['sql' => 'sr.id',             'type' => 'int',    'description' => 'Rule id.'],
			'name'    => ['sql' => 'sr.name',           'type' => 'string', 'description' => 'Rule name.', 'search' => true],
			'enabled' => ['sql' => "sr.enabled = 'on'", 'type' => 'bool',   'description' => 'True when enabled.'],
			'type'    => ['sql' => 'sr.type',           'type' => 'string', 'description' => 'Match type.'],
			'method'  => ['sql' => 'sr.method',         'type' => 'string', 'description' => 'Method: del (delete) or trans (move to the removed table).'],
			'match'   => ['sql' => 'sr.message',        'type' => 'string', 'description' => 'Match string.', 'ops' => ['like']],
			'notes'   => ['sql' => 'sr.notes',          'type' => 'string', 'description' => 'Notes.', 'ops' => []],
		],
		'default_sort' => 'name',
	];

	return [
		'tag'        => 'Syslog',
		'connection' => 'syslog',
		'resources'  => $r,
	];
}
