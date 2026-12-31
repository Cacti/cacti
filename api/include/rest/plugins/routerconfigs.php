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
 * Built-in resources for the routerconfigs plugin. Only backup metadata is
 * published: login accounts, configuration contents and debug output are
 * never returned.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_routerconfigs() : array {
	$r = [];

	$r['devices'] = [
		'title'       => 'Router Config Devices',
		'description' => 'Devices whose configuration is backed up, with backup schedule and status.',
		'realm'       => ['router-devices.php'],
		'from'        => 'plugin_routerconfigs_devices AS d
			LEFT JOIN plugin_routerconfigs_devicetypes AS dt
			ON dt.id = d.devicetype',
		'id'          => 'd.id',
		'fields'      => [
			'id'              => ['sql' => 'd.id',                          'type' => 'int',      'description' => 'Device id.'],
			'hostname'        => ['sql' => 'd.hostname',                    'type' => 'string',   'description' => 'Hostname.', 'search' => true],
			'ipaddress'       => ['sql' => 'd.ipaddress',                   'type' => 'string',   'description' => 'Address.', 'search' => true],
			'enabled'         => ['sql' => "d.enabled = 'on'",              'type' => 'bool',     'description' => 'True when backups are enabled.'],
			'host_id'         => ['sql' => 'd.host_id',                     'type' => 'int',      'description' => 'Cacti device id (0 when not linked).', 'link' => 'devices'],
			'devicetype_id'   => ['sql' => 'd.devicetype',                  'type' => 'int',      'description' => 'Device type id.'],
			'devicetype'      => ['sql' => 'dt.name',                       'type' => 'string',   'description' => 'Device type.'],
			'connecttype'     => ['sql' => 'd.connecttype',                 'type' => 'string',   'description' => 'Connection method (ssh, telnet, scp, ...).'],
			'schedule'        => ['sql' => 'd.schedule',                    'type' => 'int',      'description' => 'Schedule code.'],
			'lastchange'      => ['sql' => 'FROM_UNIXTIME(NULLIF(d.lastchange, 0))',  'type' => 'datetime', 'description' => 'Last configuration change detected.'],
			'lastuser'        => ['sql' => 'd.lastuser',                    'type' => 'string',   'description' => 'User who made the last change, as reported by the device.'],
			'lastbackup'      => ['sql' => 'FROM_UNIXTIME(NULLIF(d.lastbackup, 0))',  'type' => 'datetime', 'description' => 'Last successful backup.'],
			'nextbackup'      => ['sql' => 'FROM_UNIXTIME(NULLIF(d.nextbackup, 0))',  'type' => 'datetime', 'description' => 'Next scheduled backup.'],
			'lastattempt'     => ['sql' => 'FROM_UNIXTIME(NULLIF(d.lastattempt, 0))', 'type' => 'datetime', 'description' => 'Last attempt.'],
			'lasterror'       => ['sql' => 'd.lasterror',                   'type' => 'string',   'description' => 'Last error.'],
			'ssh_fingerprint' => ['sql' => 'd.ssh_fingerprint',             'type' => 'string',   'description' => 'Pinned SSH host key fingerprint.'],
		],
		'default_fields' => ['id', 'hostname', 'ipaddress', 'enabled', 'devicetype', 'lastbackup', 'lastchange', 'lasterror'],
		'default_sort'   => 'hostname',
		'children'       => [
			'backups' => ['resource' => 'backups', 'field' => 'device_id'],
		],
	];

	$r['backups'] = [
		'title'       => 'Router Config Backups',
		'description' => 'Configuration backups (metadata only; the configuration itself is not published).',
		'realm'       => ['router-backups.php'],
		'from'        => 'plugin_routerconfigs_backups AS b
			LEFT JOIN plugin_routerconfigs_devices AS d
			ON d.id = b.device',
		'id'          => 'b.id',
		'fields'      => [
			'id'         => ['sql' => 'b.id',                                  'type' => 'int',      'description' => 'Backup id.'],
			'device_id'  => ['sql' => 'b.device',                              'type' => 'int',      'description' => 'Device id.', 'link' => 'plugins/routerconfigs/devices'],
			'hostname'   => ['sql' => 'd.hostname',                            'type' => 'string',   'description' => 'Device hostname.', 'search' => true],
			'btime'      => ['sql' => 'FROM_UNIXTIME(b.btime)',                'type' => 'datetime', 'description' => 'Backup time.'],
			'filename'   => ['sql' => 'b.filename',                            'type' => 'string',   'description' => 'Backup file name.'],
			'directory'  => ['sql' => 'b.directory',                           'type' => 'string',   'description' => 'Backup directory.'],
			'lastchange' => ['sql' => 'FROM_UNIXTIME(NULLIF(b.lastchange, 0))', 'type' => 'datetime', 'description' => 'Configuration change time.'],
			'lastuser'   => ['sql' => 'b.lastuser',                            'type' => 'string',   'description' => 'User who made the change.'],
		],
		'default_sort' => '-btime',
	];

	return [
		'tag'       => 'Router Configs',
		'resources' => $r,
	];
}
