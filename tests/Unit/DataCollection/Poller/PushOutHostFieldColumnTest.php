<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * push_out_host() copies device values into host fields such as <ip>. The
 * packaged 'Unix - Ping Host' template marks <ip> as 'Use Per-Data Source Value'
 * but leaves it empty, and those fields were skipped, so the poller ran
 * ping.pl '' instead of pinging the device.
 */

if (!defined('VALID_HOST_FIELDS')) {
	define('VALID_HOST_FIELDS', '(hostname|host_id|location|snmp_community|snmp_username|snmp_password|snmp_auth_protocol|snmp_priv_passphrase|snmp_priv_protocol|snmp_context|snmp_engine_id|snmp_version|snmp_port|snmp_timeout|snmp_retries|external_id)');
}

require_once dirname(__DIR__, 4) . '/lib/utility.php';

test('a templated host field follows the device', function () {
	expect(push_out_host_field_column(['type_code' => 'hostname', 't_value' => '', 'value' => '']))->toBe('hostname');
	expect(push_out_host_field_column(['type_code' => 'hostname', 't_value' => null, 'value' => null]))->toBe('hostname');
	expect(push_out_host_field_column(['type_code' => 'Hostname']))->toBe('hostname');
	expect(push_out_host_field_column(['type_code' => 'snmp_retries', 't_value' => '', 'value' => '']))->toBe('snmp_retries');
});

test('a per-data source host field the template leaves empty follows the device', function () {
	expect(push_out_host_field_column(['type_code' => 'hostname', 't_value' => 'on', 'value' => '']))->toBe('hostname');
	expect(push_out_host_field_column(['type_code' => 'snmp_community', 't_value' => 'on', 'value' => null]))->toBe('snmp_community');
});

test('a per-data source host field the template fills in is left alone', function () {
	expect(push_out_host_field_column(['type_code' => 'hostname', 't_value' => 'on', 'value' => '192.0.2.10']))->toBe('');
	expect(push_out_host_field_column(['type_code' => 'snmp_port', 't_value' => 'on', 'value' => '0']))->toBe('');
});

test('host_id maps to the host id column regardless of case or template value', function () {
	expect(push_out_host_field_column(['type_code' => 'host_id', 't_value' => 'on', 'value' => '']))->toBe('id');
	expect(push_out_host_field_column(['type_code' => 'HOST_ID', 't_value' => 'on', 'value' => '42']))->toBe('id');
});

test('fields without a host type code are never pushed', function () {
	expect(push_out_host_field_column(['type_code' => '', 't_value' => '', 'value' => '']))->toBe('');
	expect(push_out_host_field_column(['type_code' => 'index_value', 't_value' => 'on', 'value' => '']))->toBe('');
	expect(push_out_host_field_column([]))->toBe('');
});
