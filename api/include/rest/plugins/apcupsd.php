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
 * Built-in resources for the apcupsd plugin. SNMP and NUT credentials are
 * never published.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_apcupsd() : array {
	$status = "CASE u.status WHEN 3 THEN 'up' WHEN 1 THEN 'down' ELSE 'unknown' END";

	$r = [];

	$r['ups'] = [
		'title'       => 'UPS Devices',
		'description' => 'Monitored UPS devices with their latest status and readings.',
		'realm'       => ['apcupsd.php', 'upses.php'],
		'from'        => 'apcupsd_ups AS u
			LEFT JOIN apcupsd_ups_stats AS s
			ON s.ups_id = u.id
			LEFT JOIN sites AS si
			ON si.id = u.site_id',
		'id'          => 'u.id',
		'fields'      => [
			'id'                => ['sql' => 'u.id',                      'type' => 'int',      'description' => 'UPS id.'],
			'name'              => ['sql' => 'u.name',                    'type' => 'string',   'description' => 'UPS name.', 'search' => true],
			'description'       => ['sql' => 'u.description',             'type' => 'string',   'description' => 'Description.', 'search' => true],
			'hostname'          => ['sql' => 'u.hostname',                'type' => 'string',   'description' => 'Host polled for the UPS.', 'search' => true],
			'port'              => ['sql' => 'u.port',                    'type' => 'int',      'description' => 'apcupsd/NUT port.'],
			'type_id'           => ['sql' => 'u.type_id',                 'type' => 'int',      'description' => 'Collection type code.'],
			'enabled'           => ['sql' => "u.enabled = 'on'",          'type' => 'bool',     'description' => 'True when collection is enabled.'],
			'status'            => ['sql' => 'u.status',                  'type' => 'int',      'description' => 'Collection status: 1 down, 3 up.'],
			'status_text'       => ['sql' => $status,                     'type' => 'string',   'description' => 'Collection status as text.', 'enum' => ['up', 'down', 'unknown'], 'ops' => ['eq', 'in']],
			'host_id'           => ['sql' => 'u.host_id',                 'type' => 'int',      'description' => 'Cacti device id (0 when not linked).', 'link' => 'devices'],
			'site_id'           => ['sql' => 'u.site_id',                 'type' => 'int',      'description' => 'Site id.', 'link' => 'sites'],
			'site'              => ['sql' => 'si.name',                   'type' => 'string',   'description' => 'Site name.'],
			'poller_id'         => ['sql' => 'u.poller_id',               'type' => 'int',      'description' => 'Data collector id.', 'link' => 'pollers'],
			'error_message'     => ['sql' => 'u.error_message',           'type' => 'string',   'description' => 'Last collection error.'],
			'last_updated'      => ['sql' => 'u.last_updated',            'type' => 'datetime', 'description' => 'Last collection time.'],
			'ups_status'        => ['sql' => 's.ups_status',              'type' => 'string',   'description' => 'UPS status (ONLINE, ONBATT, ...).'],
			'model'             => ['sql' => 's.ups_model',               'type' => 'string',   'description' => 'Model.'],
			'serial_number'     => ['sql' => 's.ups_serialno',            'type' => 'string',   'description' => 'Serial number.'],
			'firmware'          => ['sql' => 's.ups_firmware',            'type' => 'string',   'description' => 'Firmware.'],
			'load_percent'      => ['sql' => 's.ups_load_percent',        'type' => 'float',    'description' => 'Load, percent.'],
			'battery_charge'    => ['sql' => 's.ups_battery_charge',      'type' => 'float',    'description' => 'Battery charge, percent.'],
			'battery_voltage'   => ['sql' => 's.ups_battery_voltage',     'type' => 'float',    'description' => 'Battery voltage.'],
			'battery_date'      => ['sql' => 's.ups_battery_date',        'type' => 'string',   'description' => 'Battery replacement date.'],
			'time_left'         => ['sql' => 's.ups_timeleft',            'type' => 'float',    'description' => 'Estimated runtime, minutes.'],
			'line_voltage'      => ['sql' => 's.ups_line_voltage',        'type' => 'float',    'description' => 'Input line voltage.'],
			'line_frequency'    => ['sql' => 's.ups_line_frequency',      'type' => 'float',    'description' => 'Input line frequency.'],
			'output_voltage'    => ['sql' => 's.ups_output_voltage',      'type' => 'float',    'description' => 'Output voltage.'],
			'nominal_power'     => ['sql' => 's.ups_nominal_power',       'type' => 'float',    'description' => 'Nominal power, watts.'],
			'internal_temp'     => ['sql' => 's.ups_internal_temp',       'type' => 'float',    'description' => 'Internal temperature.'],
			'ambient_temp'      => ['sql' => 's.ups_ambtemp',             'type' => 'float',    'description' => 'Ambient temperature.'],
			'humidity'          => ['sql' => 's.ups_humidity',            'type' => 'float',    'description' => 'Ambient humidity.'],
			'last_transfer'     => ['sql' => 's.ups_lastxfer',            'type' => 'string',   'description' => 'Reason for the last transfer to battery.'],
			'transfers'         => ['sql' => 's.ups_numxfers',            'type' => 'int',      'description' => 'Transfers to battery.'],
			'time_on_battery'   => ['sql' => 's.ups_tonbatt',             'type' => 'int',      'description' => 'Seconds on battery now.'],
			'total_on_battery'  => ['sql' => 's.ups_cumonbatt',           'type' => 'int',      'description' => 'Cumulative seconds on battery.'],
			'self_test'         => ['sql' => 's.ups_selftest',            'type' => 'string',   'description' => 'Last self test result.'],
			'stats_time'        => ['sql' => 's.ups_date',                'type' => 'datetime', 'description' => 'Time of the readings.'],
		],
		'default_fields' => ['id', 'name', 'hostname', 'status_text', 'ups_status', 'model', 'load_percent', 'battery_charge', 'time_left', 'line_voltage', 'last_updated'],
		'default_sort'   => 'name',
	];

	return [
		'tag'       => 'Apcupsd',
		'resources' => $r,
	];
}
