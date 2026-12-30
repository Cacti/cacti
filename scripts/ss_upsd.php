#!/usr/bin/env php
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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

error_reporting(0);

if (!isset($called_by_script_server)) {
	include(__DIR__ . '/../include/cli_check.php');

	array_shift($_SERVER['argv']);

	print call_user_func_array(ss_upsd(...), $_SERVER['argv']);
}

/**
 * Return a stats value for the script output, U when the UPS does not report it.
 *
 * @param mixed $value The apcupsd_ups_stats column value
 *
 * @return mixed The value, or 'U' for NULL
 */
function ss_upsd_check_null($value) {
	if ($value === null) {
		return 'U';
	} else {
		return $value;
	}
}

/**
 * Estimate the load in watts, as the apcupsd dashboard does: nominal power x load percent.
 *
 * @param mixed $nominal_power The UPS nominal power rating in watts
 * @param mixed $load_percent  The UPS load percentage
 *
 * @return float|string The estimated watts, or 'U' when either value is missing or invalid
 */
function ss_upsd_load_watts($nominal_power, $load_percent) {
	if (!is_numeric($nominal_power) || !is_numeric($load_percent) || $nominal_power <= 0 || $load_percent < 0) {
		return 'U';
	}

	return round($nominal_power * $load_percent / 100, 2);
}

/**
 * Whether the UPS is running on battery. apcupsd and NUT both store an apcupsd-style
 * STATUS, for example 'ONLINE' or 'ONBATT LOWBATT'.
 *
 * @param mixed $status The UPS status string
 *
 * @return int|string 1 on battery, 0 otherwise, or 'U' when there is no status
 */
function ss_upsd_on_battery($status) {
	if ($status === null || trim($status) == '') {
		return 'U';
	}

	return in_array('ONBATT', explode(' ', strtoupper(trim($status))), true) ? 1 : 0;
}

/**
 * The time on battery for the script output. NUT does not report it, so it is
 * 0 while the UPS is known to be on line power.
 *
 * @param mixed      $tonbatt    The apcupsd_ups_stats time on battery in seconds
 * @param int|string $on_battery The ss_upsd_on_battery() result
 *
 * @return mixed The seconds on battery, 0 on line power, or 'U' when unknown
 */
function ss_upsd_time_on_battery($tonbatt, $on_battery) {
	if ($tonbatt !== null) {
		return $tonbatt;
	}

	return $on_battery === 0 ? 0 : 'U';
}

/**
 * Clear the SNMP values that the UPS did not give in the last poll. UPS Monitor lists
 * their names in snmp_skipped but keeps the old values, and 1.x never asks for a listed
 * value again. A name can start with ?, and the last one can be cut when the list fills
 * its 255 character column.
 *
 * @param array<string, mixed> $row The apcupsd_ups_stats row with snmp_skipped
 *
 * @return array<string, mixed> The row with null for each listed value
 */
function ss_upsd_clear_skipped($row) {
	$columns = [
		'AMBTEMP'  => 'ups_ambtemp',
		'BATTV'    => 'ups_battery_voltage',
		'BCHARGE'  => 'ups_battery_charge',
		'HITRANS'  => 'ups_hitrans',
		'ITEMP'    => 'ups_internal_temp',
		'LINEFREQ' => 'ups_line_frequency',
		'LINEV'    => 'ups_line_voltage',
		'LOADPCT'  => 'ups_load_percent',
		'LOTRANS'  => 'ups_lowtrans',
		'MAXLINEV' => 'ups_max_line_voltage',
		'MINLINEV' => 'ups_min_line_voltage',
		'NOMBATTV' => 'ups_nominal_batt_voltage',
		'NOMINV'   => 'ups_nominal_voltage',
		'NOMPOWER' => 'ups_nominal_power',
		'OUTPUTV'  => 'ups_output_voltage',
		'STATUS'   => 'ups_status',
		'TIMELEFT' => 'ups_timeleft',
		'TONBATT'  => 'ups_tonbatt'
	];

	$skipped = explode(',', str_replace('?', '', (string) $row['snmp_skipped']));
	$cut     = strlen((string) $row['snmp_skipped']) >= 255 ? (string) end($skipped) : '';

	foreach ($columns as $name => $column) {
		if (in_array($name, $skipped, true) || ($cut !== '' && strpos($name, $cut) === 0)) {
			$row[$column] = null;
		}
	}

	return $row;
}

/**
 * Return the values for one apcupsd graph template.
 *
 * @param string     $function The upsd_* metric group to return
 * @param int|string $host_id  The Cacti host id of the UPS
 *
 * @return string 'name:value' pairs, with U for values the UPS does not report
 */
function ss_upsd($function, $host_id) {
	$output = [];

	// the tables only exist when the apcupsd plugin is installed; no row cache, it would go stale in the script server
	if (db_table_exists('apcupsd_ups', false) && db_table_exists('apcupsd_ups_stats', false)) {
		// Count owners before testing freshness. A failed or never-polled
		// second UPS still makes this host ambiguous. Do not cache live rows.
		$rows = db_fetch_assoc_prepared("SELECT stats.*, ups.type_id, ups.status, ups.error_message, ups.snmp_skipped,
			UNIX_TIMESTAMP() - UNIX_TIMESTAMP(ups.last_updated) AS sample_age
			FROM apcupsd_ups AS ups
			LEFT JOIN apcupsd_ups_stats AS stats ON stats.ups_id = ups.id
			WHERE ups.host_id = ? AND ups.host_id > 0 AND ups.enabled = 'on'
			LIMIT 2", [(int) $host_id]);

		if (cacti_sizeof($rows) === 1) {
			$row      = $rows[0];
			$interval = (int) read_config_option('poller_interval') ?: 300;

			// UPS Monitor 1.x, known by its ups_dispsw column, never clears an error
			// and keeps no update time for an SNMP UPS. It dates every SNMP poll in
			// ups_end_rec, and leaves status 3 when it found the UPS up.
			if (array_key_exists('ups_dispsw', $row)) {
				$row['error_message'] = '';

				if ($row['type_id'] == 2) {
					$row['sample_age'] = $row['status'] == 3 ? time() - strtotime((string) $row['ups_end_rec']) : null;
				} elseif ($row['status'] != 3 && in_array($row['ups_status'], ['ONLINE', 'ONLINE SLAVE'], true)) {
					// a good poll with this text sets status 3, so the last poll failed
					$row['sample_age'] = null;
				}
			}

			if ($row['type_id'] == 2) {
				$row = ss_upsd_clear_skipped($row);
			}

			// Status 1 also describes a valid on-battery observation.
			if (isset($row['ups_id'], $row['sample_age']) && $row['status'] > 0 && ($row['status'] == 3 || (string) $row['error_message'] === '')
				&& $row['sample_age'] >= 0 && $row['sample_age'] <= 2 * $interval) {
				$output = $row;
			}
		}
	}

	switch ($function) {
		case 'upsd_voltages':
			if (cacti_sizeof($output)) {
				return 'high_transfer:' . ss_upsd_check_null($output['ups_hitrans']) .
					' line_volts:' . ss_upsd_check_null($output['ups_line_voltage']) .
					' low_transfer:' . ss_upsd_check_null($output['ups_lowtrans']) .
					' max_line_volts:' . ss_upsd_check_null($output['ups_max_line_voltage']) .
					' min_line_volts:' . ss_upsd_check_null($output['ups_min_line_voltage']) .
					' output_volts:' . ss_upsd_check_null($output['ups_output_voltage']);
			} else {
				return 'high_transfer:U line_volts:U low_transfer:U max_line_volts:U min_line_volts:U output_volts:U';
			}

		case 'upsd_bvoltages':
			if (cacti_sizeof($output)) {
				return 'high_transfer:' . ss_upsd_check_null($output['ups_hitrans']) .
					' line_volts:' . ss_upsd_check_null($output['ups_line_voltage']) .
					' low_transfer:' . ss_upsd_check_null($output['ups_lowtrans']);
			} else {
				return 'high_transfer:U line_volts:U low_transfer:U';
			}

		case 'upsd_timeleft':
			if (cacti_sizeof($output)) {
				$value = ss_upsd_check_null($output['ups_timeleft']);

				return 'timeleft:' . $value;
			} else {
				return 'timeleft:U';
			}

		case 'upsd_load':
			if (cacti_sizeof($output)) {
				$value = ss_upsd_check_null($output['ups_load_percent']);

				return 'loadpct:' . $value;
			} else {
				return 'loadpct:U';
			}

		case 'upsd_frequency':
			if (cacti_sizeof($output)) {
				$value = ss_upsd_check_null($output['ups_line_frequency']);

				return 'frequency:' . $value;
			} else {
				return 'frequency:U';
			}

		case 'upsd_temp':
			if (cacti_sizeof($output)) {
				$value = ss_upsd_check_null($output['ups_internal_temp']);

				return 'internal_temp:' . $value;
			} else {
				return 'internal_temp:U';
			}

		case 'upsd_battvolts':
			if (cacti_sizeof($output)) {
				$value = ss_upsd_check_null($output['ups_battery_voltage']);

				return 'batt_volts:' . $value;
			} else {
				return 'batt_volts:U';
			}

		case 'upsd_batttimes':
			if (cacti_sizeof($output)) {
				$value1 = ss_upsd_check_null($output['ups_cumonbatt']);
				$value2 = ss_upsd_check_null($output['ups_numxfers']);

				return 'cumonbatt:' . $value1 . ' numxfers:' . $value2;
			} else {
				return 'cumonbatt:U numxfers:U';
			}

		case 'upsd_bcharge':
			if (cacti_sizeof($output)) {
				$value = ss_upsd_check_null($output['ups_battery_charge']);

				return 'batt_charge:' . $value;
			} else {
				return 'batt_charge:U';
			}

		case 'upsd_watts':
			if (cacti_sizeof($output)) {
				return 'load_watts:' . ss_upsd_load_watts($output['ups_nominal_power'], $output['ups_load_percent']) .
					' nominal_power:' . ss_upsd_check_null($output['ups_nominal_power']);
			} else {
				return 'load_watts:U nominal_power:U';
			}

		case 'upsd_environment':
			if (cacti_sizeof($output)) {
				return 'ambient_temp:' . ss_upsd_check_null($output['ups_ambtemp']) .
					' humidity:' . ss_upsd_check_null($output['ups_humidity']);
			} else {
				return 'ambient_temp:U humidity:U';
			}

		case 'upsd_power_status':
			if (cacti_sizeof($output)) {
				$on_battery = ss_upsd_on_battery($output['ups_status']);

				return 'on_battery:' . $on_battery .
					' time_on_batt:' . ss_upsd_time_on_battery($output['ups_tonbatt'], $on_battery);
			} else {
				return 'on_battery:U time_on_batt:U';
			}

		case 'upsd_bcharge_thold':
			if (cacti_sizeof($output)) {
				return 'batt_charge:' . ss_upsd_check_null($output['ups_battery_charge']) .
					' min_batt_charge:' . ss_upsd_check_null($output['ups_mbattchg']);
			} else {
				return 'batt_charge:U min_batt_charge:U';
			}

		case 'upsd_timeleft_thold':
			if (cacti_sizeof($output)) {
				return 'timeleft:' . ss_upsd_check_null($output['ups_timeleft']) .
					' min_timeleft:' . ss_upsd_check_null($output['ups_mintimel']);
			} else {
				return 'timeleft:U min_timeleft:U';
			}

		case 'upsd_battvolts_thold':
			if (cacti_sizeof($output)) {
				return 'batt_volts:' . ss_upsd_check_null($output['ups_battery_voltage']) .
					' nominal_batt_volts:' . ss_upsd_check_null($output['ups_nominal_batt_voltage']);
			} else {
				return 'batt_volts:U nominal_batt_volts:U';
			}

		case 'upsd_bvoltages_thold':
			if (cacti_sizeof($output)) {
				return 'high_transfer:' . ss_upsd_check_null($output['ups_hitrans']) .
					' line_volts:' . ss_upsd_check_null($output['ups_line_voltage']) .
					' low_transfer:' . ss_upsd_check_null($output['ups_lowtrans']) .
					' nominal_volts:' . ss_upsd_check_null($output['ups_nominal_voltage']);
			} else {
				return 'high_transfer:U line_volts:U low_transfer:U nominal_volts:U';
			}

		default:
			return 'U';
	}
}
