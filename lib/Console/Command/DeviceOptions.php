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

declare(strict_types = 1);

namespace Cacti\Console\Command;

use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

final class DeviceOptions {
	/** @return list<Setting> */
	public static function settings(): array {
		return [
			new Setting('description', Text::__('Device description.'), 'DESC', ''),
			new Setting('ip', Text::__('Hostname or IP address.'), 'HOST', ''),
			new Setting('template', Text::__('Device template ID.'), 'ID', ''),
			new Setting('community', Text::__('SNMP community string.'), 'COMM', ''),
			new Setting('notes', Text::__('Device notes.'), 'NOTES', ''),
			new Setting('location', Text::__('Device physical location.'), 'LOC', ''),
			new Setting('site', Text::__('Site ID.'), 'ID', ''),
			new Setting('poller', Text::__('Poller ID.'), 'ID', ''),
			new Setting('disable', Text::__('Disable checks (1 or 0).'), 'VAL', ''),
			new Setting('external-id', Text::__('External ID.'), 'ID', ''),
			new Setting('snmp-version', Text::__('SNMP version: 0, 1, 2, or 3.'), 'VER', ''),
			new Setting('security-level', Text::__('SNMPv3 security level: noAuthNoPriv, authNoPriv, authPriv.'), 'LEVEL', ''),
			...self::connectionSettings(),
			new Setting('avail', Text::__('Availability method: none, ping, snmp, pingsnmp, pingorsnmp.'), 'METHOD', ''),
			new Setting('ping_method', Text::__('Ping method: icmp, tcp, udp.'), 'METHOD', ''),
			new Setting('ping_port', Text::__('Ping port (1-65534).'), 'PORT', ''),
			new Setting('ping_retries', Text::__('Ping retries.'), 'N', ''),
			new Setting('max_oids', Text::__('Max OIDs per SNMP Get request.'), 'N', ''),
			new Setting('bulk_walk', Text::__('Bulk walk chunk size (-1 or 1-60).'), 'N', ''),
		];
	}

	/** @return list<Setting> */
	private static function connectionSettings(): array {
		return [
			new Setting('username', Text::__('SNMPv3 username.'), 'USER', ''),
			new Setting('password', Text::__('SNMPv3 auth password.'), 'PASS', ''),
			new Setting('authproto', Text::__('SNMPv3 auth protocol.'), 'PROTO', ''),
			new Setting('privproto', Text::__('SNMPv3 privacy protocol.'), 'PROTO', ''),
			new Setting('privpass', Text::__('SNMPv3 privacy passphrase.'), 'PASS', ''),
			new Setting('context', Text::__('SNMPv3 context.'), 'CTX', ''),
			new Setting('engineid', Text::__('SNMPv3 engine ID.'), 'ID', ''),
			new Setting('port', Text::__('SNMP port.'), 'PORT', ''),
			new Setting('timeout', Text::__('SNMP timeout (ms).'), 'MS', ''),
			new Setting('retries', Text::__('SNMP retries.'), 'N', ''),
			new Setting('options', Text::__('SNMP options set ID.'), 'ID', ''),
			new Setting('ping_timeout', Text::__('Ping timeout (ms).'), 'MS', ''),
			new Setting('threads', Text::__('Device threads.'), 'N', ''),
		];
	}
}
