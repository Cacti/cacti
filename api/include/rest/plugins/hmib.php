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
 * Built-in resources for the hmib (Host MIB) plugin. Process command line
 * parameters are not published because they can contain secrets.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_hmib() : array {
	$realm  = ['hmib.php'];
	$run    = "CASE r.status WHEN 1 THEN 'running' WHEN 2 THEN 'runnable' WHEN 3 THEN 'not_runnable' WHEN 4 THEN 'invalid' ELSE 'unknown' END";
	$swtype = "CASE r.type WHEN 1 THEN 'unknown' WHEN 2 THEN 'operating_system' WHEN 3 THEN 'device_driver' WHEN 4 THEN 'application' ELSE 'unknown' END";
	$dstat  = "CASE d.status WHEN 1 THEN 'unknown' WHEN 2 THEN 'running' WHEN 3 THEN 'warning' WHEN 4 THEN 'testing' WHEN 5 THEN 'down' ELSE 'unknown' END";

	$host = function (string $alias): array {
		return [
			'host_id' => ['sql' => $alias . '.host_id', 'type' => 'int',    'description' => 'Device id.', 'link' => 'plugins/hmib/systems'],
			'device'  => ['sql' => 'h.description',     'type' => 'string', 'description' => 'Device description.', 'search' => true],
		];
	};

	$r = [];

	$r['systems'] = [
		'title'       => 'Host MIB Systems',
		'description' => 'HOST-RESOURCES-MIB system summary, one row per device. The id is the Cacti device id.',
		'realm'       => $realm,
		'from'        => 'plugin_hmib_hrSystem AS hs
			INNER JOIN host AS h
			ON h.id = hs.host_id
			LEFT JOIN plugin_hmib_hrSystemTypes AS ht
			ON ht.id = hs.host_type',
		'id'          => 'hs.host_id',
		'acl'         => ['device' => 'hs.host_id'],
		'fields'      => [
			'id'           => ['sql' => 'hs.host_id',      'type' => 'int',      'description' => 'Cacti device id.', 'link' => 'devices'],
			'device'       => ['sql' => 'h.description',   'type' => 'string',   'description' => 'Device description.', 'search' => true],
			'hostname'     => ['sql' => 'h.hostname',      'type' => 'string',   'description' => 'Hostname.', 'search' => true],
			'host_type'    => ['sql' => 'hs.host_type',    'type' => 'int',      'description' => 'Operating system type id.'],
			'os'           => ['sql' => 'ht.name',         'type' => 'string',   'description' => 'Operating system.'],
			'os_version'   => ['sql' => 'ht.version',      'type' => 'string',   'description' => 'Operating system version.'],
			'host_status'  => ['sql' => 'hs.host_status',  'type' => 'int',      'description' => 'Device status code at collection.'],
			'uptime'       => ['sql' => 'hs.uptime',       'type' => 'int',      'description' => 'hrSystemUptime, hundredths of a second.'],
			'sysUptime'    => ['sql' => 'hs.sysUptime',    'type' => 'int',      'description' => 'sysUpTime, hundredths of a second.'],
			'date'         => ['sql' => 'hs.date',         'type' => 'datetime', 'description' => 'Device clock.'],
			'users'        => ['sql' => 'hs.users',        'type' => 'int',      'description' => 'Logged in users.'],
			'cpuPercent'   => ['sql' => 'hs.cpuPercent',   'type' => 'int',      'description' => 'Average CPU load, percent.'],
			'numCpus'      => ['sql' => 'hs.numCpus',      'type' => 'int',      'description' => 'Processors.'],
			'processes'    => ['sql' => 'hs.processes',    'type' => 'int',      'description' => 'Running processes.'],
			'maxProcesses' => ['sql' => 'hs.maxProcesses', 'type' => 'int',      'description' => 'Process limit.'],
			'memSize'      => ['sql' => 'hs.memSize',      'type' => 'int',      'description' => 'Physical memory, KB.'],
			'memUsed'      => ['sql' => 'hs.memUsed',      'type' => 'float',    'description' => 'Physical memory used, percent.'],
			'swapSize'     => ['sql' => 'hs.swapSize',     'type' => 'int',      'description' => 'Swap, KB.'],
			'swapUsed'     => ['sql' => 'hs.swapUsed',     'type' => 'float',    'description' => 'Swap used, percent.'],
			'sysName'      => ['sql' => 'hs.sysName',      'type' => 'string',   'description' => 'SNMP sysName.', 'search' => true],
			'sysDescr'     => ['sql' => 'hs.sysDescr',     'type' => 'string',   'description' => 'SNMP sysDescr.'],
			'sysObjectID'  => ['sql' => 'hs.sysObjectID',  'type' => 'string',   'description' => 'SNMP sysObjectID.'],
			'sysLocation'  => ['sql' => 'hs.sysLocation',  'type' => 'string',   'description' => 'SNMP sysLocation.'],
			'sysContact'   => ['sql' => 'hs.sysContact',   'type' => 'string',   'description' => 'SNMP sysContact.'],
		],
		'default_fields' => ['id', 'device', 'os', 'uptime', 'users', 'cpuPercent', 'numCpus', 'processes', 'memSize', 'memUsed', 'swapUsed'],
		'default_sort'   => 'device',
		'children'       => [
			'processes'  => ['resource' => 'processes', 'field' => 'host_id'],
			'storage'    => ['resource' => 'storage', 'field' => 'host_id'],
			'hardware'   => ['resource' => 'hardware', 'field' => 'host_id'],
			'software'   => ['resource' => 'software', 'field' => 'host_id'],
			'processors' => ['resource' => 'processors', 'field' => 'host_id'],
		],
	];

	$r['processes'] = [
		'title'       => 'Host MIB Processes',
		'description' => 'Running processes (hrSWRunTable). Command line parameters are not published.',
		'realm'       => $realm,
		'item'        => false,
		'cost'        => 2,
		'from'        => 'plugin_hmib_hrSWRun AS r
			INNER JOIN host AS h
			ON h.id = r.host_id',
		'where'       => 'r.present = 1',
		'id'          => 'r.host_id',
		'key'         => ['r.`index`'],
		'acl'         => ['device' => 'r.host_id'],
		'fields'      => $host('r') + [
			'index'       => ['sql' => 'r.`index`',    'type' => 'int',    'description' => 'hrSWRunIndex (process id).'],
			'name'        => ['sql' => 'r.name',       'type' => 'string', 'description' => 'Process name.', 'search' => true],
			'path'        => ['sql' => 'r.path',       'type' => 'string', 'description' => 'Executable path.'],
			'type'        => ['sql' => 'r.type',       'type' => 'int',    'description' => 'hrSWRunType code.'],
			'type_text'   => ['sql' => $swtype,        'type' => 'string', 'description' => 'Type as text.', 'ops' => ['eq', 'in']],
			'status'      => ['sql' => 'r.status',     'type' => 'int',    'description' => 'hrSWRunStatus code.'],
			'status_text' => ['sql' => $run,           'type' => 'string', 'description' => 'Status as text.', 'ops' => ['eq', 'in']],
			'perfCPU'     => ['sql' => 'r.perfCPU',    'type' => 'int',    'description' => 'CPU time consumed, centiseconds.'],
			'perfMemory'  => ['sql' => 'r.perfMemory', 'type' => 'int',    'description' => 'Memory allocated, KB.'],
		],
		'default_sort' => 'name',
	];

	$r['storage'] = [
		'title'       => 'Host MIB Storage',
		'description' => 'Disks, memory and other storage (hrStorageTable). Sizes are converted to bytes.',
		'realm'       => $realm,
		'item'        => false,
		'from'        => 'plugin_hmib_hrStorage AS s
			INNER JOIN host AS h
			ON h.id = s.host_id
			LEFT JOIN plugin_hmib_types AS t
			ON t.id = s.type',
		'where'       => 's.present = 1',
		'id'          => 's.host_id',
		'key'         => ['s.`index`'],
		'acl'         => ['device' => 's.host_id'],
		'fields'      => $host('s') + [
			'index'        => ['sql' => 's.`index`',                                  'type' => 'int',    'description' => 'hrStorageIndex.'],
			'description'  => ['sql' => 's.description',                              'type' => 'string', 'description' => 'Storage description (mount point, memory type).', 'search' => true],
			'type'         => ['sql' => 's.type',                                     'type' => 'int',    'description' => 'Storage type id.'],
			'type_text'    => ['sql' => 't.description',                              'type' => 'string', 'description' => 'Storage type.'],
			'size_bytes'   => ['sql' => 's.size * s.allocationUnits',                 'type' => 'int',    'description' => 'Size, bytes.'],
			'used_bytes'   => ['sql' => 's.used * s.allocationUnits',                 'type' => 'int',    'description' => 'Used, bytes.'],
			'used_percent' => ['sql' => 'ROUND(100 * s.used / NULLIF(s.size, 0), 2)', 'type' => 'float',  'description' => 'Used, percent.'],
			'failures'     => ['sql' => 's.failures',                                 'type' => 'int',    'description' => 'Allocation failures.'],
		],
		'default_sort' => 'description',
	];

	$r['hardware'] = [
		'title'       => 'Host MIB Hardware',
		'description' => 'Hardware devices (hrDeviceTable).',
		'realm'       => $realm,
		'item'        => false,
		'from'        => 'plugin_hmib_hrDevices AS d
			INNER JOIN host AS h
			ON h.id = d.host_id
			LEFT JOIN plugin_hmib_types AS t
			ON t.id = d.type',
		'where'       => 'd.present = 1',
		'id'          => 'd.host_id',
		'key'         => ['d.`index`'],
		'acl'         => ['device' => 'd.host_id'],
		'fields'      => $host('d') + [
			'index'       => ['sql' => 'd.`index`',     'type' => 'int',    'description' => 'hrDeviceIndex.'],
			'description' => ['sql' => 'd.description', 'type' => 'string', 'description' => 'Device description.', 'search' => true],
			'type'        => ['sql' => 'd.type',        'type' => 'int',    'description' => 'Device type id.'],
			'type_text'   => ['sql' => 't.description', 'type' => 'string', 'description' => 'Device type.'],
			'status'      => ['sql' => 'd.status',      'type' => 'int',    'description' => 'hrDeviceStatus code.'],
			'status_text' => ['sql' => $dstat,          'type' => 'string', 'description' => 'Status as text.', 'ops' => ['eq', 'in']],
			'errors'      => ['sql' => 'd.errors',      'type' => 'int',    'description' => 'Errors.'],
		],
		'default_sort' => 'description',
	];

	$r['software'] = [
		'title'       => 'Host MIB Software',
		'description' => 'Installed software (hrSWInstalledTable).',
		'realm'       => $realm,
		'item'        => false,
		'cost'        => 2,
		'from'        => 'plugin_hmib_hrSWInstalled AS sw
			INNER JOIN host AS h
			ON h.id = sw.host_id',
		'where'       => 'sw.present = 1',
		'id'          => 'sw.host_id',
		'key'         => ['sw.`index`'],
		'acl'         => ['device' => 'sw.host_id'],
		'fields'      => $host('sw') + [
			'index' => ['sql' => 'sw.`index`', 'type' => 'int',      'description' => 'hrSWInstalledIndex.'],
			'name'  => ['sql' => 'sw.name',    'type' => 'string',   'description' => 'Package name and version.', 'search' => true],
			'type'  => ['sql' => 'sw.type',    'type' => 'int',      'description' => 'hrSWInstalledType code.'],
			'date'  => ['sql' => 'sw.date',    'type' => 'datetime', 'description' => 'Install date.'],
		],
		'default_sort' => 'name',
	];

	$r['processors'] = [
		'title'       => 'Host MIB Processors',
		'description' => 'Processor load (hrProcessorTable).',
		'realm'       => $realm,
		'item'        => false,
		'from'        => 'plugin_hmib_hrProcessor AS p
			INNER JOIN host AS h
			ON h.id = p.host_id',
		'where'       => 'p.present = 1',
		'id'          => 'p.host_id',
		'key'         => ['p.`index`'],
		'acl'         => ['device' => 'p.host_id'],
		'fields'      => $host('p') + [
			'index' => ['sql' => 'p.`index`', 'type' => 'int', 'description' => 'hrDeviceIndex of the processor.'],
			'load'  => ['sql' => 'p.load',    'type' => 'int', 'description' => 'Load over the last minute, percent.'],
		],
		'default_sort' => 'index',
	];

	return [
		'tag'       => 'HMIB',
		'resources' => $r,
	];
}
