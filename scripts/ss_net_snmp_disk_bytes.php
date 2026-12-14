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

global $config;

if (!isset($called_by_script_server)) {
	include_once(__DIR__ . '/../include/cli_check.php');
}

include_once(__DIR__ . '/../lib/snmp.php');
require_once(__DIR__ . '/../lib/SnmpStateStore.php');

if (!function_exists('ss_counter_step')) {
	/**
	 * Apply a Counter32/Counter64 wrap-corrected delta to a running total.
	 *
	 * The Counter64 modulus (2^64) exceeds PHP_INT_MAX on every supported
	 * runtime, so a plain `$current + $modulus - $previous` is silently
	 * promoted to float and loses ~3 decimal digits per wrap. ext-gmp is a
	 * Cacti dependency, so prefer arbitrary-precision arithmetic and fall
	 * back to float (with documented precision loss) only when gmp is
	 * unavailable.
	 *
	 * Returns a numeric string ('U' is sticky once set).
	 * @param mixed $running
	 */
	function ss_counter_step($running, string $current, string $previous, string $modulus) : string {
		if (!function_exists('gmp_init')) {
			$cur   = (float) $current;
			$prev  = (float) $previous;
			$delta = ($cur >= $prev) ? ($cur - $prev) : ($cur + (float) $modulus - $prev);

			if ($running === 'U' || !is_numeric($running)) {
				return (string) $delta;
			}

			return (string) ((float) $running + $delta);
		}

		$cur  = gmp_init($current);
		$prev = gmp_init($previous);

		if (gmp_cmp($cur, $prev) >= 0) {
			$delta = gmp_sub($cur, $prev);
		} else {
			$delta = gmp_sub(gmp_add($cur, gmp_init($modulus)), $prev);
		}

		if ($running === 'U' || !is_numeric((string) $running)) {
			return gmp_strval($delta);
		}

		return gmp_strval(gmp_add(gmp_init((string) $running), $delta));
	}
}

function ss_net_snmp_disk_bytes(mixed $host_id_or_hostname = '') : string {
	global $environ, $poller_id, $config;

	if (empty($host_id_or_hostname) || $host_id_or_hostname === null) {
		return 'reads:0 writes:0';
	}

	if (!is_numeric($host_id_or_hostname)) {
		$host_id = db_fetch_cell_prepared('SELECT id
			FROM host
			WHERE hostname = ?',
			[$host_id_or_hostname]);
	} else {
		$host_id = $host_id_or_hostname;
	}

	$host_id = (int) $host_id;

	if ($host_id <= 0) {
		return 'bytesread:0 byteswritten:0';
	}

	$use_state_files  = !db_table_exists('host_value_cache');
	$tmpdir           = sys_get_temp_dir();
	$tmpfile          = '';
	$dimension        = '';
	$ttl              = 0;

	if ($use_state_files) {
		if ($environ != 'realtime') {
			$tmpdir .= '/cacti/net-snmp-devio';
			$tmpfile = $host_id . '_bytes';
		} else {
			$tmpdir .= '/cacti-rt/net-snmp-devio';
			$state_id = CactiSnmpStateStore::realtimeId($poller_id);

			if ($state_id === false) {
				return 'bytesread:U byteswritten:U';
			}

			$tmpfile = $host_id . '_' . $state_id . '_bytes_rt';
		}

		$tmpdir = CactiSnmpStateStore::directory($tmpdir);
	} else {
		if ($environ != 'realtime') {
			$dimension = $host_id . '_bytes';
			$ttl       = -1;
		} else {
			$dimension = $host_id . '_' . $poller_id . '_bytes_rt';
			$ttl       = 300;
		}
	}

	$found    = false;
	$previous = [];

	if ($use_state_files) {
		if ($tmpdir !== false) {
			$previous = CactiSnmpStateStore::read("$tmpdir/$tmpfile");
			$found    = $previous !== false;

			if (!$found) {
				$previous = [];
			}
		}
	} else {
		$previous = json_decode(
			db_fetch_cell_prepared('SELECT value
				FROM host_value_cache
				WHERE host_id = ?
				AND dimension = ?
				LIMIT 1',
				[$host_id, $dimension]), true
		);

		// remove the old entry or entries
		db_execute_prepared('DELETE FROM host_value_cache
			WHERE host_id = ?
			AND dimension = ?
			AND time_to_live = ?',
			[$host_id, $dimension, $ttl]);

		if (!empty($previous)) {
			$found = true;
		} else {
			$found = false;
		}
	}

	$indexes = [];

	$host = db_fetch_row_prepared('SELECT *
		FROM host
		WHERE id = ?',
		[$host_id]);

	if (!is_array($host) || !cacti_sizeof($host)) {
		return 'reads:0 writes:0';
	}

	$uptime  = cacti_snmp_get($host['hostname'],
		$host['snmp_community'],
		'.1.3.6.1.2.1.1.3.0',
		$host['snmp_version'],
		$host['snmp_username'],
		$host['snmp_password'],
		$host['snmp_auth_protocol'],
		$host['snmp_priv_passphrase'],
		$host['snmp_priv_protocol'],
		$host['snmp_context'],
		$host['snmp_port'],
		$host['snmp_timeout'],
		$host['snmp_retries'],
		SNMP_POLLER,
		$host['snmp_engine_id']);

	$current['uptime'] = $uptime;

	$names  = cacti_snmp_walk($host['hostname'],
		$host['snmp_community'],
		'.1.3.6.1.4.1.2021.13.15.1.1.2',
		$host['snmp_version'],
		$host['snmp_username'],
		$host['snmp_password'],
		$host['snmp_auth_protocol'],
		$host['snmp_priv_passphrase'],
		$host['snmp_priv_protocol'],
		$host['snmp_context'],
		$host['snmp_port'],
		$host['snmp_timeout'],
		$host['snmp_retries'],
		$host['max_oids'],
		SNMP_POLLER,
		$host['snmp_engine_id']);

	foreach ($names as $measure) {
		if (preg_match('/^(?:sd|nvme|xvd|vd|vm|hd|md|dm-)/', $measure['value'])) {
			if (preg_match('/(?:p\d+|\d+)$/', $measure['value']) && !preg_match('/^nvme\d+n\d+$/', $measure['value'])) {
				continue;
			}

			$parts = explode('.', $measure['oid']);

			$indexes[$parts[cacti_sizeof($parts) - 1]] = $parts[cacti_sizeof($parts) - 1];
		}
	}

	$bytesread = $byteswritten = 0;

	$bytesread_invalid = $byteswritten_invalid = false;

	if (cacti_sizeof($indexes)) {
		$bytes = cacti_snmp_walk($host['hostname'],
			$host['snmp_community'],
			'.1.3.6.1.4.1.2021.13.15.1.1.12',
			$host['snmp_version'],
			$host['snmp_username'],
			$host['snmp_password'],
			$host['snmp_auth_protocol'],
			$host['snmp_priv_passphrase'],
			$host['snmp_priv_protocol'],
			$host['snmp_context'],
			$host['snmp_port'],
			$host['snmp_timeout'],
			$host['snmp_retries'],
			$host['max_oids'],
			SNMP_POLLER,
			$host['snmp_engine_id']);

		foreach ($bytes as $measure) {
			$parts = explode('.', $measure['oid']);
			$index = $parts[cacti_sizeof($parts) - 1];

			if (array_key_exists($index, $indexes)) {
				if (!isset($previous['uptime'])) {
					$bytesread = 'U';
				} elseif ($current['uptime'] < $previous['uptime']) {
					$bytesread = 'U';
				} elseif (!isset($previous["br$index"])) {
					$bytesread = 'U';
				} elseif (!ctype_digit((string) $measure['value']) || !ctype_digit((string) $previous["br$index"])) {
					// a non-counter value from the device fails this measure rather than gmp_init()
					$bytesread_invalid = true;
				} else {
					$bytesread = ss_counter_step($bytesread, (string) $measure['value'], (string) $previous["br$index"], '18446744073709551616');
				}

				$current["br$index"] = $measure['value'];
			}
		}

		if ($bytesread_invalid) {
			$bytesread = 'U';
		}

		$bytes = cacti_snmp_walk($host['hostname'],
			$host['snmp_community'],
			'.1.3.6.1.4.1.2021.13.15.1.1.13',
			$host['snmp_version'],
			$host['snmp_username'],
			$host['snmp_password'],
			$host['snmp_auth_protocol'],
			$host['snmp_priv_passphrase'],
			$host['snmp_priv_protocol'],
			$host['snmp_context'],
			$host['snmp_port'],
			$host['snmp_timeout'],
			$host['snmp_retries'],
			$host['max_oids'],
			SNMP_POLLER,
			$host['snmp_engine_id']);

		foreach ($bytes as $measure) {
			$parts = explode('.', $measure['oid']);
			$index = $parts[cacti_sizeof($parts) - 1];

			if (array_key_exists($index, $indexes)) {
				if (!isset($previous['uptime'])) {
					$byteswritten = 'U';
				} elseif ($current['uptime'] < $previous['uptime']) {
					$byteswritten = 'U';
				} elseif (!isset($previous["bw$index"])) {
					$byteswritten = 'U';
				} elseif (!ctype_digit((string) $measure['value']) || !ctype_digit((string) $previous["bw$index"])) {
					// a non-counter value from the device fails this measure rather than gmp_init()
					$byteswritten_invalid = true;
				} else {
					$byteswritten = ss_counter_step($byteswritten, (string) $measure['value'], (string) $previous["bw$index"], '18446744073709551616');
				}

				$current["bw$index"] = $measure['value'];
			}
		}

		if ($byteswritten_invalid) {
			$byteswritten = 'U';
		}

		$data = json_encode($current);

		if ($data !== false) {
			if ($use_state_files) {
				if ($tmpdir !== false) {
					CactiSnmpStateStore::write($tmpdir, "$tmpdir/$tmpfile", $data);
				}
			} else {
				db_execute_prepared('REPLACE INTO host_value_cache (host_id, dimension, value, time_to_live)
				VALUES (?, ?, ?, ?)',
					[$host_id, $dimension, $data, $ttl]);
			}
		}
	}

	if ($found) {
		return "bytesread:$bytesread byteswritten:$byteswritten";
	} else {
		return 'bytesread:0 byteswritten:0';
	}
}

if (!isset($called_by_script_server)) {
	array_shift($_SERVER['argv']);

	print call_user_func_array(ss_net_snmp_disk_bytes(...), $_SERVER['argv']);
}
