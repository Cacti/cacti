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

require_once __DIR__ . '/snmp.php';

/**
 * Build a table-column reader using the device's existing credential handling.
 * Indexed poller calls issue a GET for that component; only discovery walks a
 * column. Composite indices and numeric strings are retained without coercion.
 *
 * @param  array<string,mixed>                    $host Device configuration.
 * @return callable(string): array<string,string>
 */
function cacti_snmp_table_reader_from_host(array $host, string $index = '', ?object $session = null): callable {
	$session ??= cacti_snmp_session_from_host($host);

	return static function (string $oid) use ($session, $index): array {
		if (!is_object($session) || ($index !== '' && !preg_match('/^(0|[1-9][0-9]*)(\.(0|[1-9][0-9]*))*$/D', $index))) {
			return [];
		}
		$values = $index === '' ? cacti_snmp_session_walk($session, $oid)
			: cacti_snmp_session_get($session, [$oid . '.' . $index]);
		$prefix = trim($oid, '.') . '.';
		$out    = [];

		foreach (is_array($values) ? $values : [] as $key => $value) {
			$key = ltrim((string) $key, '.');

			if (str_starts_with($key, $prefix) && is_scalar($value)) {
				$suffix = substr($key, strlen($prefix));

				if (preg_match('/^(0|[1-9][0-9]*)(\.(0|[1-9][0-9]*))*$/D', $suffix)) {
					$out[$suffix] = (string) $value;
				}
			}
		}

		return $out;
	};
}
