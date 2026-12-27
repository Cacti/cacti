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
 * Built-in resources for the mactrack plugin. Device login credentials,
 * key paths and SNMP credentials are never published.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_mactrack() : array {
	$view = ['mactrack_view_devices.php', 'mactrack_devices.php'];

	$r = [];

	$r['sites'] = [
		'title'       => 'MacTrack Sites',
		'description' => 'MacTrack sites with device, MAC and port totals.',
		'realm'       => ['mactrack_view_sites.php', 'mactrack_sites.php'],
		'from'        => 'mac_track_sites AS ms',
		'id'          => 'ms.site_id',
		'fields'      => [
			'id'                  => ['sql' => 'ms.site_id',             'type' => 'int',    'description' => 'Site id.'],
			'name'                => ['sql' => 'ms.site_name',           'type' => 'string', 'description' => 'Site name.', 'search' => true],
			'total_devices'       => ['sql' => 'ms.total_devices',       'type' => 'int',    'description' => 'Devices.'],
			'total_device_errors' => ['sql' => 'ms.total_device_errors', 'type' => 'int',    'description' => 'Devices with scan errors.'],
			'total_macs'          => ['sql' => 'ms.total_macs',          'type' => 'int',    'description' => 'MAC addresses.'],
			'total_ips'           => ['sql' => 'ms.total_ips',           'type' => 'int',    'description' => 'IP addresses.'],
			'total_user_ports'    => ['sql' => 'ms.total_user_ports',    'type' => 'int',    'description' => 'User ports.'],
			'total_oper_ports'    => ['sql' => 'ms.total_oper_ports',    'type' => 'int',    'description' => 'Operational ports.'],
			'total_trunk_ports'   => ['sql' => 'ms.total_trunk_ports',   'type' => 'int',    'description' => 'Trunk ports.'],
			'site_info'           => ['sql' => 'ms.site_info',           'type' => 'string', 'description' => 'Site information.', 'ops' => []],
		],
		'default_sort' => 'name',
		'children'     => [
			'devices' => ['resource' => 'devices', 'field' => 'site_id'],
		],
	];

	$r['devices'] = [
		'title'       => 'MacTrack Devices',
		'description' => 'Switches, routers and other devices MacTrack scans.',
		'realm'       => $view,
		'from'        => 'mac_track_devices AS md
			LEFT JOIN mac_track_sites AS ms
			ON ms.site_id = md.site_id
			LEFT JOIN mac_track_device_types AS mt
			ON mt.device_type_id = md.device_type_id',
		'id'          => 'md.device_id',
		'fields'      => [
			'id'               => ['sql' => 'md.device_id',        'type' => 'int',      'description' => 'MacTrack device id.'],
			'device_name'      => ['sql' => 'md.device_name',      'type' => 'string',   'description' => 'Device name.', 'search' => true],
			'hostname'         => ['sql' => 'md.hostname',         'type' => 'string',   'description' => 'Hostname.', 'search' => true],
			'site_id'          => ['sql' => 'md.site_id',          'type' => 'int',      'description' => 'MacTrack site id.', 'link' => 'plugins/mactrack/sites'],
			'site'             => ['sql' => 'ms.site_name',        'type' => 'string',   'description' => 'MacTrack site name.'],
			'host_id'          => ['sql' => 'md.host_id',          'type' => 'int',      'description' => 'Cacti device id (0 when not linked).', 'link' => 'devices'],
			'device_type_id'   => ['sql' => 'md.device_type_id',   'type' => 'int',      'description' => 'Device type id.'],
			'device_type'      => ['sql' => 'mt.description',      'type' => 'string',   'description' => 'Device type.'],
			'vendor'           => ['sql' => 'mt.vendor',           'type' => 'string',   'description' => 'Vendor.'],
			'disabled'         => ['sql' => "md.disabled = 'on'",  'type' => 'bool',     'description' => 'True when scanning is disabled.'],
			'scan_type'        => ['sql' => 'md.scan_type',        'type' => 'int',      'description' => 'Scan type: 1 switch, 2 switch/router, 3 router.'],
			'snmp_status'      => ['sql' => 'md.snmp_status',      'type' => 'int',      'description' => 'SNMP status: 0 unknown, 1 down, 2 recovering, 3 up.'],
			'snmp_sysName'     => ['sql' => 'md.snmp_sysName',     'type' => 'string',   'description' => 'SNMP sysName.', 'search' => true],
			'snmp_sysDescr'    => ['sql' => 'md.snmp_sysDescr',    'type' => 'string',   'description' => 'SNMP sysDescr.'],
			'snmp_sysLocation' => ['sql' => 'md.snmp_sysLocation', 'type' => 'string',   'description' => 'SNMP sysLocation.'],
			'snmp_sysContact'  => ['sql' => 'md.snmp_sysContact',  'type' => 'string',   'description' => 'SNMP sysContact.'],
			'snmp_sysObjectID' => ['sql' => 'md.snmp_sysObjectID', 'type' => 'string',   'description' => 'SNMP sysObjectID.'],
			'ips_total'        => ['sql' => 'md.ips_total',        'type' => 'int',      'description' => 'IP addresses found.'],
			'vlans_total'      => ['sql' => 'md.vlans_total',      'type' => 'int',      'description' => 'VLANs found.'],
			'ports_total'      => ['sql' => 'md.ports_total',      'type' => 'int',      'description' => 'Ports.'],
			'ports_active'     => ['sql' => 'md.ports_active',     'type' => 'int',      'description' => 'Active ports.'],
			'ports_trunk'      => ['sql' => 'md.ports_trunk',      'type' => 'int',      'description' => 'Trunk ports.'],
			'macs_active'      => ['sql' => 'md.macs_active',      'type' => 'int',      'description' => 'Active MAC addresses.'],
			'last_rundate'     => ['sql' => 'md.last_rundate',     'type' => 'datetime', 'description' => 'Last scan time.'],
			'last_runduration' => ['sql' => 'md.last_runduration', 'type' => 'float',    'description' => 'Last scan duration, seconds.'],
			'last_runmessage'  => ['sql' => 'md.last_runmessage',  'type' => 'string',   'description' => 'Last scan message.'],
			'notes'            => ['sql' => 'md.notes',            'type' => 'string',   'description' => 'Notes.', 'ops' => []],
		],
		'default_fields' => ['id', 'device_name', 'hostname', 'site', 'device_type', 'snmp_status', 'ports_active', 'macs_active', 'last_rundate'],
		'default_sort'   => 'device_name',
		'children'       => [
			'macs' => ['resource' => 'macs', 'field' => 'device_id'],
			'ips'  => ['resource' => 'ips', 'field' => 'device_id'],
		],
	];

	$r['macs'] = [
		'title'       => 'MacTrack MAC Addresses',
		'description' => 'MAC addresses seen on switch ports, one row per scan. Filter on mac_address, ip_address, device_id or scan_date.',
		'realm'       => ['mactrack_view_macs.php'],
		'item'        => false,
		'cost'        => 2,
		'from'        => 'mac_track_ports AS mp',
		'id'          => 'mp.device_id',
		'key'         => ['mp.port_number', 'mp.mac_address', 'mp.scan_date'],
		'fields'      => [
			'mac_address'  => ['sql' => 'mp.mac_address',  'type' => 'string',   'description' => 'MAC address.', 'search' => true],
			'vendor_mac'   => ['sql' => 'mp.vendor_mac',   'type' => 'string',   'description' => 'Vendor OUI.'],
			'ip_address'   => ['sql' => 'mp.ip_address',   'type' => 'string',   'description' => 'IP address.', 'search' => true],
			'dns_hostname' => ['sql' => 'mp.dns_hostname', 'type' => 'string',   'description' => 'Resolved host name.', 'search' => true],
			'site_id'      => ['sql' => 'mp.site_id',      'type' => 'int',      'description' => 'MacTrack site id.', 'link' => 'plugins/mactrack/sites'],
			'device_id'    => ['sql' => 'mp.device_id',    'type' => 'int',      'description' => 'MacTrack device id.', 'link' => 'plugins/mactrack/devices'],
			'device_name'  => ['sql' => 'mp.device_name',  'type' => 'string',   'description' => 'Device name.'],
			'hostname'     => ['sql' => 'mp.hostname',     'type' => 'string',   'description' => 'Device hostname.'],
			'port_number'  => ['sql' => 'mp.port_number',  'type' => 'string',   'description' => 'Port number.'],
			'port_name'    => ['sql' => 'mp.port_name',    'type' => 'string',   'description' => 'Port name.', 'search' => true],
			'vlan_id'      => ['sql' => 'mp.vlan_id',      'type' => 'string',   'description' => 'VLAN id.'],
			'vlan_name'    => ['sql' => 'mp.vlan_name',    'type' => 'string',   'description' => 'VLAN name.'],
			'authorized'   => ['sql' => 'mp.authorized = 1', 'type' => 'bool',   'description' => 'True when the MAC is authorized.'],
			'scan_date'    => ['sql' => 'mp.scan_date',    'type' => 'datetime', 'description' => 'Scan time.'],
		],
		'default_sort' => '-scan_date',
	];

	$r['ips'] = [
		'title'       => 'MacTrack IP Addresses',
		'description' => 'IP to MAC address mappings from router ARP tables.',
		'realm'       => ['mactrack_view_ips.php'],
		'item'        => false,
		'cost'        => 2,
		'from'        => 'mac_track_ips AS mi',
		'id'          => 'mi.device_id',
		'key'         => ['mi.ip_address', 'mi.mac_address', 'mi.scan_date'],
		'fields'      => [
			'ip_address'   => ['sql' => 'mi.ip_address',   'type' => 'string',   'description' => 'IP address.', 'search' => true],
			'mac_address'  => ['sql' => 'mi.mac_address',  'type' => 'string',   'description' => 'MAC address.', 'search' => true],
			'dns_hostname' => ['sql' => 'mi.dns_hostname', 'type' => 'string',   'description' => 'Resolved host name.', 'search' => true],
			'site_id'      => ['sql' => 'mi.site_id',      'type' => 'int',      'description' => 'MacTrack site id.', 'link' => 'plugins/mactrack/sites'],
			'device_id'    => ['sql' => 'mi.device_id',    'type' => 'int',      'description' => 'MacTrack device id.', 'link' => 'plugins/mactrack/devices'],
			'device_name'  => ['sql' => 'mi.device_name',  'type' => 'string',   'description' => 'Device name.'],
			'hostname'     => ['sql' => 'mi.hostname',     'type' => 'string',   'description' => 'Device hostname.'],
			'port_number'  => ['sql' => 'mi.port_number',  'type' => 'string',   'description' => 'Port number.'],
			'scan_date'    => ['sql' => 'mi.scan_date',    'type' => 'datetime', 'description' => 'Scan time.'],
		],
		'default_sort' => '-scan_date',
	];

	return [
		'tag'       => 'MacTrack',
		'resources' => $r,
	];
}
