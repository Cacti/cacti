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
 |                                                                         |
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 |                                                                         |
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Cacti-native raw/numeric SNMP GET helper for script-server and CLI scripts.
 * Returns 'U' on error or missing data instead of '0' or shelling out.
 */
class SnmpRawApi {
	/**
	 * Fetch a single SNMP OID using Cacti's native SNMP configuration,
	 * optionally forcing plain/numeric value retrieval and restoring the
	 * previous retrieval mode in a finally block.
	 *
	 * @param array<string, mixed> $host       Host row with hostname and SNMP credentials.
	 * @param string               $oid        Numeric OID to query.
	 * @param array<string, mixed> $options    Optional keys: numeric (bool), expect_numeric (bool),
	 *                                         timeout_ms (int), retries (int).
	 * @param callable|null        $snmpGetter Optional callback(array $host, string $oid, array $options): mixed.
	 *
	 * @return string Raw string value, or 'U' on error/missing/invalid value.
	 */
	public static function get(array $host, string $oid, array $options = [], ?callable $snmpGetter = null) : string {
		$hostname = isset($host['hostname']) && is_string($host['hostname']) ? trim($host['hostname']) : '';
		$oid      = trim($oid);

		if ($hostname === '' || !self::isValidOid($oid)) {
			return 'U';
		}

		$numeric       = (bool) ($options['numeric'] ?? false);
		$expectNumeric = (bool) ($options['expect_numeric'] ?? false);
		$prevRetrieval = null;

		if ($numeric && function_exists('snmp_get_valueretrieval') && function_exists('snmp_set_valueretrieval') && defined('SNMP_VALUE_PLAIN')) {
			$prevRetrieval = snmp_get_valueretrieval();
			snmp_set_valueretrieval(SNMP_VALUE_PLAIN);
		}

		try {
			if ($snmpGetter !== null) {
				$raw = $snmpGetter($host, $oid, $options);
			} elseif (function_exists('cacti_snmp_get')) {
				$raw = cacti_snmp_get(
					$hostname,
					(string) ($host['snmp_community'] ?? ''),
					$oid,
					(int) ($host['snmp_version'] ?? 2),
					(string) ($host['snmp_username'] ?? ''),
					(string) ($host['snmp_password'] ?? ''),
					(string) ($host['snmp_auth_protocol'] ?? ''),
					(string) ($host['snmp_priv_passphrase'] ?? ''),
					(string) ($host['snmp_priv_protocol'] ?? ''),
					(string) ($host['snmp_context'] ?? ''),
					(int) ($host['snmp_port'] ?? 161),
					(int) ($options['timeout_ms'] ?? ($host['snmp_timeout'] ?? 500)),
					(int) ($options['retries'] ?? ($host['snmp_retries'] ?? 3))
				);
			} else {
				return 'U';
			}
		} catch (Throwable) {
			return 'U';
		} finally {
			if ($prevRetrieval !== null) {
				snmp_set_valueretrieval($prevRetrieval);
			}
		}

		if ($raw === false || $raw === null) {
			return 'U';
		}

		$val = trim((string) $raw);

		if ($val === '' || $val === 'U') {
			return 'U';
		}

		if ($expectNumeric && (!is_numeric($val) || !is_finite((float) $val))) {
			return 'U';
		}

		return $val;
	}

	/**
	 * @param string $oid Candidate numeric OID.
	 */
	public static function isValidOid(string $oid) : bool {
		return (bool) preg_match('/^\.?[0-9]+(?:\.[0-9]+)*$/', $oid);
	}
}
