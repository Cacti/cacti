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
 * Built-in resources for the mikrotik plugin. RouterOS API credentials are
 * never published.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_mikrotik() : array {
	$realm = ['mikrotik.php'];

	$r = [];

	$r['systems'] = [
		'title'       => 'MikroTik Systems',
		'description' => 'RouterOS system summary, one row per device. The id is the Cacti device id.',
		'realm'       => $realm,
		'from'        => rest_api_builtin_device_join('plugin_mikrotik_system', 'ms'),
		'id'          => 'ms.host_id',
		'acl'         => ['device' => 'ms.host_id'],
		'fields'      => [
			'id'                    => ['sql' => 'ms.host_id',               'type' => 'int',      'description' => 'Cacti device id.', 'link' => 'devices'],
			'device'                => ['sql' => 'h.description',            'type' => 'string',   'description' => 'Device description.', 'search' => true],
			'hostname'              => ['sql' => 'h.hostname',               'type' => 'string',   'description' => 'Hostname.', 'search' => true],
			'host_status'           => ['sql' => 'ms.host_status',           'type' => 'int',      'description' => 'Device status code at collection.'],
			'uptime'                => ['sql' => 'ms.uptime',                'type' => 'int',      'description' => 'Uptime, hundredths of a second.'],
			'date'                  => ['sql' => 'ms.date',                  'type' => 'datetime', 'description' => 'Device clock.'],
			'users'                 => ['sql' => 'ms.users',                 'type' => 'int',      'description' => 'Logged in users.'],
			'cpuPercent'            => ['sql' => 'ms.cpuPercent',            'type' => 'int',      'description' => 'CPU load, percent.'],
			'numCpus'               => ['sql' => 'ms.numCpus',               'type' => 'int',      'description' => 'Processors.'],
			'processes'             => ['sql' => 'ms.processes',             'type' => 'int',      'description' => 'Processes.'],
			'memSize'               => ['sql' => 'ms.memSize',               'type' => 'int',      'description' => 'Memory, KB.'],
			'memUsed'               => ['sql' => 'ms.memUsed',               'type' => 'float',    'description' => 'Memory used, percent.'],
			'diskSize'              => ['sql' => 'ms.diskSize',              'type' => 'int',      'description' => 'Disk, KB.'],
			'diskUsed'              => ['sql' => 'ms.diskUsed',              'type' => 'float',    'description' => 'Disk used, percent.'],
			'sysName'               => ['sql' => 'ms.sysName',               'type' => 'string',   'description' => 'SNMP sysName.', 'search' => true],
			'sysDescr'              => ['sql' => 'ms.sysDescr',              'type' => 'string',   'description' => 'SNMP sysDescr.'],
			'sysLocation'           => ['sql' => 'ms.sysLocation',           'type' => 'string',   'description' => 'SNMP sysLocation.'],
			'sysContact'            => ['sql' => 'ms.sysContact',            'type' => 'string',   'description' => 'SNMP sysContact.'],
			'firmwareVersion'       => ['sql' => 'ms.firmwareVersion',       'type' => 'string',   'description' => 'Firmware version.'],
			'firmwareVersionLatest' => ['sql' => 'ms.firmwareVersionLatest', 'type' => 'string',   'description' => 'Latest firmware available.'],
			'licVersion'            => ['sql' => 'ms.licVersion',            'type' => 'string',   'description' => 'License level.'],
			'serialNumber'          => ['sql' => 'ms.serialNumber',          'type' => 'string',   'description' => 'Serial number.'],
		],
		'default_fields' => ['id', 'device', 'uptime', 'cpuPercent', 'memUsed', 'diskUsed', 'firmwareVersion', 'firmwareVersionLatest', 'serialNumber'],
		'default_sort'   => 'device',
		'children'       => [
			'interfaces'             => ['resource' => 'interfaces', 'field' => 'host_id'],
			'queues'                 => ['resource' => 'queues', 'field' => 'host_id'],
			'users'                  => ['resource' => 'users', 'field' => 'host_id'],
			'wirelessAps'            => ['resource' => 'wirelessAps', 'field' => 'host_id'],
			'wirelessRegistrations'  => ['resource' => 'wirelessRegistrations', 'field' => 'host_id'],
			'dhcpLeases'             => ['resource' => 'dhcpLeases', 'field' => 'host_id'],
			'healthSensors'          => ['resource' => 'healthSensors', 'field' => 'host_id'],
		],
	];

	$r['interfaces'] = [
		'title'       => 'MikroTik Interfaces',
		'description' => 'Interface counters. cur* values are the change over the last collection.',
		'realm'       => $realm,
		'item'        => false,
		'from'        => rest_api_builtin_device_join('plugin_mikrotik_interfaces', 'i'),
		'where'       => 'i.present = 1',
		'id'          => 'i.host_id',
		'key'         => ['i.name'],
		'acl'         => ['device' => 'i.host_id'],
		'fields'      => rest_api_builtin_device_fields('i', 'plugins/mikrotik/systems') + [
			'index'           => ['sql' => 'i.`index`',      'type' => 'int',      'description' => 'Interface index.'],
			'name'            => ['sql' => 'i.name',         'type' => 'string',   'description' => 'Interface name.', 'search' => true],
			'rx_bytes'        => ['sql' => 'i.RxBytes',      'type' => 'int',      'description' => 'Received bytes.'],
			'tx_bytes'        => ['sql' => 'i.TxBytes',      'type' => 'int',      'description' => 'Transmitted bytes.'],
			'rx_packets'      => ['sql' => 'i.RxPackets',    'type' => 'int',      'description' => 'Received packets.'],
			'tx_packets'      => ['sql' => 'i.TxPackets',    'type' => 'int',      'description' => 'Transmitted packets.'],
			'rx_drop'         => ['sql' => 'i.RxDrop',       'type' => 'int',      'description' => 'Received packets dropped.'],
			'tx_drop'         => ['sql' => 'i.TxDrop',       'type' => 'int',      'description' => 'Transmitted packets dropped.'],
			'rx_fcs_errors'   => ['sql' => 'i.RxFCFSError',  'type' => 'int',      'description' => 'Receive FCS errors.'],
			'tx_collisions'   => ['sql' => 'i.TxCollision',  'type' => 'int',      'description' => 'Collisions.'],
			'cur_rx_bytes'    => ['sql' => 'i.curRxBytes',   'type' => 'int',      'description' => 'Received bytes since the last collection.'],
			'cur_tx_bytes'    => ['sql' => 'i.curTxBytes',   'type' => 'int',      'description' => 'Transmitted bytes since the last collection.'],
			'cur_rx_packets'  => ['sql' => 'i.curRxPackets', 'type' => 'int',      'description' => 'Received packets since the last collection.'],
			'cur_tx_packets'  => ['sql' => 'i.curTxPackets', 'type' => 'int',      'description' => 'Transmitted packets since the last collection.'],
			'last_seen'       => ['sql' => 'i.last_seen',    'type' => 'datetime', 'description' => 'Last collection.'],
		],
		'default_fields' => ['host_id', 'device', 'name', 'rx_bytes', 'tx_bytes', 'rx_drop', 'tx_drop', 'cur_rx_bytes', 'cur_tx_bytes', 'last_seen'],
		'default_sort'   => 'name',
	];

	$r['queues'] = [
		'title'       => 'MikroTik Simple Queues',
		'description' => 'Simple queue counters.',
		'realm'       => $realm,
		'item'        => false,
		'from'        => rest_api_builtin_device_join('plugin_mikrotik_queues', 'q'),
		'where'       => 'q.present = 1',
		'id'          => 'q.host_id',
		'key'         => ['q.`index`'],
		'acl'         => ['device' => 'q.host_id'],
		'fields'      => rest_api_builtin_device_fields('q', 'plugins/mikrotik/systems') + [
			'index'         => ['sql' => 'q.`index`',     'type' => 'int',      'description' => 'Queue index.'],
			'name'          => ['sql' => 'q.name',        'type' => 'string',   'description' => 'Queue name.', 'search' => true],
			'srcAddr'       => ['sql' => 'q.srcAddr',     'type' => 'string',   'description' => 'Source address.'],
			'dstAddr'       => ['sql' => 'q.dstAddr',     'type' => 'string',   'description' => 'Destination address.'],
			'iFace'         => ['sql' => 'q.iFace',       'type' => 'string',   'description' => 'Interface.'],
			'bytes_in'      => ['sql' => 'q.BytesIn',     'type' => 'int',      'description' => 'Bytes in.'],
			'bytes_out'     => ['sql' => 'q.BytesOut',    'type' => 'int',      'description' => 'Bytes out.'],
			'dropped_in'    => ['sql' => 'q.DroppedIn',   'type' => 'int',      'description' => 'Packets dropped in.'],
			'dropped_out'   => ['sql' => 'q.DroppedOut',  'type' => 'int',      'description' => 'Packets dropped out.'],
			'cur_bytes_in'  => ['sql' => 'q.curBytesIn',  'type' => 'int',      'description' => 'Bytes in since the last collection.'],
			'cur_bytes_out' => ['sql' => 'q.curBytesOut', 'type' => 'int',      'description' => 'Bytes out since the last collection.'],
			'last_seen'     => ['sql' => 'q.last_seen',   'type' => 'datetime', 'description' => 'Last collection.'],
		],
		'default_sort' => 'name',
	];

	$r['users'] = [
		'title'       => 'MikroTik Hotspot Users',
		'description' => 'Active hotspot and PPP users.',
		'realm'       => $realm,
		'item'        => false,
		'from'        => rest_api_builtin_device_join('plugin_mikrotik_users', 'u'),
		'where'       => 'u.present = 1',
		'id'          => 'u.host_id',
		'key'         => ['u.`index`'],
		'acl'         => ['device' => 'u.host_id'],
		'fields'      => rest_api_builtin_device_fields('u', 'plugins/mikrotik/systems') + [
			'index'         => ['sql' => 'u.`index`',      'type' => 'int',      'description' => 'Session index.'],
			'name'          => ['sql' => 'u.name',         'type' => 'string',   'description' => 'User name.', 'search' => true],
			'domain'        => ['sql' => 'u.domain',       'type' => 'string',   'description' => 'Domain.'],
			'ip'            => ['sql' => 'u.ip',           'type' => 'string',   'description' => 'IP address.', 'search' => true],
			'mac'           => ['sql' => 'u.mac',          'type' => 'string',   'description' => 'MAC address.', 'search' => true],
			'connectTime'   => ['sql' => 'u.connectTime',  'type' => 'int',      'description' => 'Seconds connected.'],
			'bytesIn'       => ['sql' => 'u.bytesIn',      'type' => 'int',      'description' => 'Bytes in.'],
			'bytesOut'      => ['sql' => 'u.bytesOut',     'type' => 'int',      'description' => 'Bytes out.'],
			'cur_bytes_in'  => ['sql' => 'u.curBytesIn',   'type' => 'int',      'description' => 'Bytes in since the last collection.'],
			'cur_bytes_out' => ['sql' => 'u.curBytesOut',  'type' => 'int',      'description' => 'Bytes out since the last collection.'],
			'radius'        => ['sql' => 'u.radius = 1',   'type' => 'bool',     'description' => 'True when authenticated by RADIUS.'],
			'last_seen'     => ['sql' => 'u.last_seen',    'type' => 'datetime', 'description' => 'Last collection.'],
		],
		'default_sort' => 'name',
	];

	$r['wirelessAps'] = [
		'title'       => 'MikroTik Wireless Access Points',
		'description' => 'Wireless interfaces in access point mode.',
		'realm'       => $realm,
		'item'        => false,
		'from'        => rest_api_builtin_device_join('plugin_mikrotik_wireless_aps', 'w'),
		'where'       => 'w.present = 1',
		'id'          => 'w.host_id',
		'key'         => ['w.`index`'],
		'acl'         => ['device' => 'w.host_id'],
		'fields'      => rest_api_builtin_device_fields('w', 'plugins/mikrotik/systems') + [
			'index'             => ['sql' => 'w.`index`',           'type' => 'int',      'description' => 'Interface index.'],
			'ssid'              => ['sql' => 'w.apSSID',            'type' => 'string',   'description' => 'SSID.', 'search' => true],
			'bssid'             => ['sql' => 'w.apBSSID',           'type' => 'string',   'description' => 'BSSID.'],
			'band'              => ['sql' => 'w.apBand',            'type' => 'string',   'description' => 'Band.'],
			'frequency'         => ['sql' => 'w.apFreq',            'type' => 'int',      'description' => 'Frequency, MHz.'],
			'tx_rate'           => ['sql' => 'w.apTxRate',          'type' => 'int',      'description' => 'Transmit rate.'],
			'rx_rate'           => ['sql' => 'w.apRxRate',          'type' => 'int',      'description' => 'Receive rate.'],
			'clients'           => ['sql' => 'w.apClientCount',     'type' => 'int',      'description' => 'Associated clients.'],
			'auth_clients'      => ['sql' => 'w.apAuthClientCount', 'type' => 'int',      'description' => 'Authenticated clients.'],
			'noise_floor'       => ['sql' => 'w.apNoiseFloor',      'type' => 'int',      'description' => 'Noise floor, dBm.'],
			'overall_tx_ccq'    => ['sql' => 'w.apOverallTxCCQ',    'type' => 'int',      'description' => 'Overall transmit CCQ, percent.'],
			'last_seen'         => ['sql' => 'w.last_seen',         'type' => 'datetime', 'description' => 'Last collection.'],
		],
		'default_sort' => 'ssid',
	];

	$r['wirelessRegistrations'] = [
		'title'       => 'MikroTik Wireless Registrations',
		'description' => 'Wireless clients registered to access points.',
		'realm'       => $realm,
		'item'        => false,
		'from'        => rest_api_builtin_device_join('plugin_mikrotik_wireless_registrations', 'wr'),
		'where'       => 'wr.present = 1',
		'id'          => 'wr.host_id',
		'key'         => ['wr.`index`'],
		'acl'         => ['device' => 'wr.host_id'],
		'fields'      => rest_api_builtin_device_fields('wr', 'plugins/mikrotik/systems') + [
			'index'           => ['sql' => 'wr.`index`',          'type' => 'string',   'description' => 'Registration index (client MAC and interface).', 'search' => true],
			'strength'        => ['sql' => 'wr.Strength',         'type' => 'int',      'description' => 'Signal strength, dBm.'],
			'signal_to_noise' => ['sql' => 'wr.SignalToNoise',    'type' => 'int',      'description' => 'Signal to noise, dB.'],
			'tx_rate'         => ['sql' => 'wr.TxRate',           'type' => 'int',      'description' => 'Transmit rate.'],
			'rx_rate'         => ['sql' => 'wr.RxRate',           'type' => 'int',      'description' => 'Receive rate.'],
			'tx_bytes'        => ['sql' => 'wr.TxBytes',          'type' => 'int',      'description' => 'Bytes transmitted.'],
			'rx_bytes'        => ['sql' => 'wr.RxBytes',          'type' => 'int',      'description' => 'Bytes received.'],
			'routeros'        => ['sql' => 'wr.RouterOSVersion',  'type' => 'string',   'description' => 'Client RouterOS version.'],
			'uptime'          => ['sql' => 'wr.Uptime',           'type' => 'string',   'description' => 'Registration uptime.'],
			'last_seen'       => ['sql' => 'wr.last_seen',        'type' => 'datetime', 'description' => 'Last collection.'],
		],
		'default_sort' => 'index',
	];

	$r['dhcpLeases'] = [
		'title'       => 'MikroTik DHCP Leases',
		'description' => 'DHCP server leases.',
		'realm'       => $realm,
		'item'        => false,
		'from'        => rest_api_builtin_device_join('plugin_mikrotik_dhcp', 'd'),
		'where'       => 'd.present = 1',
		'id'          => 'd.host_id',
		'key'         => ['d.address', 'd.mac_address'],
		'acl'         => ['device' => 'd.host_id'],
		'fields'      => rest_api_builtin_device_fields('d', 'plugins/mikrotik/systems') + [
			'address'       => ['sql' => 'd.address',       'type' => 'string', 'description' => 'Leased address.', 'search' => true],
			'mac_address'   => ['sql' => 'd.mac_address',   'type' => 'string', 'description' => 'Client MAC address.', 'search' => true],
			'hostname'      => ['sql' => 'd.hostname',      'type' => 'string', 'description' => 'Client host name.', 'search' => true],
			'server'        => ['sql' => 'd.server',        'type' => 'string', 'description' => 'DHCP server.'],
			'status'        => ['sql' => 'd.status',        'type' => 'string', 'description' => 'Lease status.'],
			'expires_after' => ['sql' => 'd.expires_after', 'type' => 'int',    'description' => 'Seconds until the lease expires.'],
			'last_seen'     => ['sql' => 'd.last_seen',     'type' => 'int',    'description' => 'Seconds since the client was last seen.'],
			'dynamic'       => ['sql' => 'd.dynamic = 1',   'type' => 'bool',   'description' => 'True for dynamic leases.'],
			'blocked'       => ['sql' => 'd.blocked = 1',   'type' => 'bool',   'description' => 'True when blocked.'],
			'disabled'      => ['sql' => 'd.disabled = 1',  'type' => 'bool',   'description' => 'True when disabled.'],
		],
		'default_sort' => 'address',
	];

	$r['healthSensors'] = [
		'title'       => 'MikroTik Health Sensors',
		'description' => 'Voltage, temperature, fan and power sensors.',
		'realm'       => $realm,
		'item'        => false,
		'from'        => rest_api_builtin_device_join('plugin_mikrotik_health_sensors', 'hs'),
		'where'       => 'hs.present = 1',
		'id'          => 'hs.host_id',
		'key'         => ['hs.name'],
		'acl'         => ['device' => 'hs.host_id'],
		'fields'      => rest_api_builtin_device_fields('hs', 'plugins/mikrotik/systems') + [
			'name'      => ['sql' => 'hs.name',      'type' => 'string',   'description' => 'Sensor name.', 'search' => true],
			'value'     => ['sql' => 'hs.value',     'type' => 'float',    'description' => 'Reading.'],
			'unit'      => ['sql' => 'hs.unit',      'type' => 'string',   'description' => 'Unit.'],
			'last_seen' => ['sql' => 'hs.last_seen', 'type' => 'datetime', 'description' => 'Last collection.'],
		],
		'default_sort' => 'name',
	];

	return [
		'tag'       => 'MikroTik',
		'resources' => $r,
	];
}
