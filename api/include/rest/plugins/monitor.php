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
 * Built-in resources for the monitor plugin.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_monitor() : array {
	$status   = "CASE h.status WHEN 0 THEN 'unknown' WHEN 1 THEN 'down' WHEN 2 THEN 'recovering' WHEN 3 THEN 'up' ELSE 'unknown' END";
	$critical = "CASE h.monitor_criticality WHEN 1 THEN 'low' WHEN 2 THEN 'medium' WHEN 3 THEN 'high' WHEN 4 THEN 'mission_critical' ELSE 'none' END";
	$notify   = "CASE n.notify_type WHEN 0 THEN 'warning' WHEN 1 THEN 'alert' WHEN 3 THEN 'down' ELSE 'unknown' END";

	$r = [];

	$r['devices'] = [
		'title'       => 'Monitored Devices',
		'description' => 'Devices shown on the Monitor dashboard, with criticality, latency thresholds and uptime.',
		'realm'       => ['monitor.php'],
		'from'        => 'host AS h
			LEFT JOIN plugin_monitor_uptime AS mu
			ON mu.host_id = h.id',
		'where'       => "h.monitor = 'on' AND h.deleted = ''",
		'id'          => 'h.id',
		'acl'         => ['device' => 'h.id'],
		'fields'      => [
			'id'                => ['sql' => 'h.id',                  'type' => 'int',      'description' => 'Device id.', 'link' => 'devices'],
			'description'       => ['sql' => 'h.description',         'type' => 'string',   'description' => 'Device description.', 'search' => true],
			'hostname'          => ['sql' => 'h.hostname',            'type' => 'string',   'description' => 'Hostname.', 'search' => true],
			'status'            => ['sql' => 'h.status',              'type' => 'int',      'description' => 'Status code: 0 unknown, 1 down, 2 recovering, 3 up.', 'enum' => [0, 1, 2, 3]],
			'status_text'       => ['sql' => $status,                 'type' => 'string',   'description' => 'Status as text.', 'enum' => ['unknown', 'down', 'recovering', 'up'], 'ops' => ['eq', 'in']],
			'criticality'       => ['sql' => 'h.monitor_criticality', 'type' => 'int',      'description' => 'Criticality: 0 none, 1 low, 2 medium, 3 high, 4 mission critical.', 'enum' => [0, 1, 2, 3, 4]],
			'criticality_text'  => ['sql' => $critical,               'type' => 'string',   'description' => 'Criticality as text.', 'ops' => ['eq', 'in']],
			'warn_ms'           => ['sql' => 'h.monitor_warn',        'type' => 'float',    'description' => 'Ping warning threshold, ms.'],
			'alert_ms'          => ['sql' => 'h.monitor_alert',       'type' => 'float',    'description' => 'Ping alert threshold, ms.'],
			'monitor_text'      => ['sql' => 'h.monitor_text',        'type' => 'string',   'description' => 'Text shown when the device is down.'],
			'cur_time'          => ['sql' => 'h.cur_time',            'type' => 'float',    'description' => 'Last response time, ms.'],
			'avg_time'          => ['sql' => 'h.avg_time',            'type' => 'float',    'description' => 'Average response time, ms.'],
			'availability'      => ['sql' => 'h.availability',        'type' => 'float',    'description' => 'Availability, percent.'],
			'uptime'            => ['sql' => 'mu.uptime',             'type' => 'int',      'description' => 'SNMP uptime, hundredths of a second.'],
			'status_fail_date'  => ['sql' => 'h.status_fail_date',    'type' => 'datetime', 'description' => 'Last failure.'],
			'status_rec_date'   => ['sql' => 'h.status_rec_date',     'type' => 'datetime', 'description' => 'Last recovery.'],
		],
		'default_fields' => ['id', 'description', 'hostname', 'status_text', 'criticality_text', 'cur_time', 'warn_ms', 'alert_ms', 'availability'],
		'default_sort'   => 'description',
		'children'       => [
			'notifications' => ['resource' => 'notifications', 'field' => 'host_id'],
			'reboots'       => ['resource' => 'reboots', 'field' => 'host_id'],
		],
	];

	$r['notifications'] = [
		'title'       => 'Monitor Notifications',
		'description' => 'Latency warnings, alerts and down events the Monitor plugin recorded.',
		'realm'       => ['monitor.php'],
		'from'        => 'plugin_monitor_notify_history AS n
			LEFT JOIN host AS h
			ON h.id = n.host_id',
		'id'          => 'n.id',
		'acl'         => ['device' => 'n.host_id'],
		'fields'      => [
			'id'                => ['sql' => 'n.id',                'type' => 'int',      'description' => 'Notification id.'],
			'host_id'           => ['sql' => 'n.host_id',           'type' => 'int',      'description' => 'Device id.', 'link' => 'devices'],
			'device'            => ['sql' => 'h.description',       'type' => 'string',   'description' => 'Device description.', 'search' => true],
			'notify_type'       => ['sql' => 'n.notify_type',       'type' => 'int',      'description' => 'Type: 0 warning, 1 alert, 3 down.', 'enum' => [0, 1, 3]],
			'type_text'         => ['sql' => $notify,               'type' => 'string',   'description' => 'Type as text.', 'enum' => ['warning', 'alert', 'down'], 'ops' => ['eq', 'in']],
			'ping_time'         => ['sql' => 'n.ping_time',         'type' => 'float',    'description' => 'Measured response time, ms.'],
			'ping_threshold'    => ['sql' => 'n.ping_threshold',    'type' => 'int',      'description' => 'Threshold that was crossed, ms.'],
			'notification_time' => ['sql' => 'n.notification_time', 'type' => 'datetime', 'description' => 'Event time.'],
			'notes'             => ['sql' => 'n.notes',             'type' => 'string',   'description' => 'Notes (last error for down events).'],
		],
		'default_sort' => '-notification_time',
	];

	$r['reboots'] = [
		'title'       => 'Monitor Reboots',
		'description' => 'Device reboots detected from SNMP uptime.',
		'realm'       => ['monitor.php'],
		'from'        => 'plugin_monitor_reboot_history AS rb
			LEFT JOIN host AS h
			ON h.id = rb.host_id',
		'id'          => 'rb.id',
		'acl'         => ['device' => 'rb.host_id'],
		'fields'      => [
			'id'          => ['sql' => 'rb.id',          'type' => 'int',      'description' => 'Reboot id.'],
			'host_id'     => ['sql' => 'rb.host_id',     'type' => 'int',      'description' => 'Device id.', 'link' => 'devices'],
			'device'      => ['sql' => 'h.description',  'type' => 'string',   'description' => 'Device description.', 'search' => true],
			'reboot_time' => ['sql' => 'rb.reboot_time', 'type' => 'datetime', 'description' => 'Time the device rebooted.'],
			'log_time'    => ['sql' => 'rb.log_time',    'type' => 'datetime', 'description' => 'Time the reboot was detected.'],
		],
		'default_sort' => '-reboot_time',
	];

	return [
		'tag'       => 'Monitor',
		'resources' => $r,
	];
}
