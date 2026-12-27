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
 * Built-in resources for the evidence plugin (hardware and software
 * inventory collected over SNMP). Each scan is kept, so filter on
 * scan_date or sort by -scan_date for the latest values.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_evidence() : array {
	$realm = ['evidence.php'];

	$base = function (string $table, string $alias, array $fields, array $key, string $description, string $title, string $sort = '-scan_date'): array {
		return [
			'title'       => $title,
			'description' => $description,
			'realm'       => ['evidence.php'],
			'item'        => false,
			'from'        => $table . ' AS ' . $alias . '
				INNER JOIN host AS h
				ON h.id = ' . $alias . '.host_id',
			'id'          => $alias . '.host_id',
			'key'         => $key,
			'acl'         => ['device' => $alias . '.host_id'],
			'fields'      => [
				'host_id' => ['sql' => $alias . '.host_id', 'type' => 'int',    'description' => 'Device id.', 'link' => 'devices'],
				'device'  => ['sql' => 'h.description',     'type' => 'string', 'description' => 'Device description.', 'search' => true],
			] + $fields + [
				'scan_date' => ['sql' => $alias . '.scan_date', 'type' => 'datetime', 'description' => 'Scan time.'],
			],
			'default_sort' => $sort,
		];
	};

	$r = [];

	$r['snmpInfo'] = $base('plugin_evidence_snmp_info', 'si', [
		'sysname'     => ['sql' => 'si.sysname',     'type' => 'string', 'description' => 'sysName.', 'search' => true],
		'sysdescr'    => ['sql' => 'si.sysdescr',    'type' => 'string', 'description' => 'sysDescr.', 'search' => true],
		'syslocation' => ['sql' => 'si.syslocation', 'type' => 'string', 'description' => 'sysLocation.'],
		'syscontact'  => ['sql' => 'si.syscontact',  'type' => 'string', 'description' => 'sysContact.'],
	], ['si.scan_date'], 'SNMP system information per scan.', 'Evidence SNMP Info');

	$r['entities'] = $base('plugin_evidence_entity', 'e', [
		'index'             => ['sql' => 'e.`index`',           'type' => 'int',    'description' => 'entPhysicalIndex.'],
		'name'              => ['sql' => 'e.name',              'type' => 'string', 'description' => 'Entity name.', 'search' => true],
		'descr'             => ['sql' => 'e.descr',             'type' => 'string', 'description' => 'Entity description.', 'search' => true],
		'serial_num'        => ['sql' => 'e.serial_num',        'type' => 'string', 'description' => 'Serial number.', 'search' => true],
		'model_name'        => ['sql' => 'e.model_name',        'type' => 'string', 'description' => 'Model.', 'search' => true],
		'mfg_name'          => ['sql' => 'e.mfg_name',          'type' => 'string', 'description' => 'Manufacturer.'],
		'mfg_date'          => ['sql' => 'e.mfg_date',          'type' => 'string', 'description' => 'Manufacturing date.'],
		'hardware_rev'      => ['sql' => 'e.hardware_rev',      'type' => 'string', 'description' => 'Hardware revision.'],
		'firmware_rev'      => ['sql' => 'e.firmware_rev',      'type' => 'string', 'description' => 'Firmware revision.'],
		'software_rev'      => ['sql' => 'e.software_rev',      'type' => 'string', 'description' => 'Software revision.'],
		'alias'             => ['sql' => 'e.alias',             'type' => 'string', 'description' => 'Alias.'],
		'asset_id'          => ['sql' => 'e.asset_id',          'type' => 'string', 'description' => 'Asset id.', 'search' => true],
		'uuid'              => ['sql' => 'e.uuid',              'type' => 'string', 'description' => 'UUID.'],
		'organization_name' => ['sql' => 'e.organization_name', 'type' => 'string', 'description' => 'Vendor (IANA enterprise).'],
	], ['e.`index`', 'e.scan_date'], 'Physical entities (chassis, modules, power supplies, ...) from ENTITY-MIB per scan.', 'Evidence Entities');

	$r['macs'] = $base('plugin_evidence_mac', 'm', [
		'mac' => ['sql' => 'm.mac', 'type' => 'string', 'description' => 'MAC address.', 'search' => true],
	], ['m.mac', 'm.scan_date'], 'MAC addresses of the device per scan.', 'Evidence MAC Addresses');

	$r['ips'] = $base('plugin_evidence_ip', 'i', [
		'ip_mask' => ['sql' => 'i.ip_mask', 'type' => 'string', 'description' => 'Address and mask.', 'search' => true],
	], ['i.ip_mask', 'i.scan_date'], 'IP addresses of the device per scan.', 'Evidence IP Addresses');

	$r['vendorSpecific'] = $base('plugin_evidence_vendor_specific', 'v', [
		'oid'         => ['sql' => 'v.oid',         'type' => 'string', 'description' => 'OID queried.'],
		'description' => ['sql' => 'v.description', 'type' => 'string', 'description' => 'What the value is.', 'search' => true],
		'value'       => ['sql' => 'v.value',       'type' => 'string', 'description' => 'Value.', 'search' => true],
		'mandatory'   => ['sql' => "v.mandatory = 'yes'", 'type' => 'bool', 'description' => 'True for mandatory queries.'],
	], ['v.oid', 'v.scan_date'], 'Vendor specific values (serial numbers, licenses, versions) per scan.', 'Evidence Vendor Specific');

	return [
		'tag'       => 'Evidence',
		'realm'     => $realm,
		'resources' => $r,
	];
}
