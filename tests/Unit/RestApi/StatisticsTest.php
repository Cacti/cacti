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
 */

$called_by_script_server = true;

require_once(dirname(__DIR__, 3) . '/scripts/ss_rest_api_stats.php');

beforeEach(function (): void {
	rest_api_test_reset();
});

describe('script server statistics', function () {
	it('reports unknown values until the plugin tables exist', function () {
		$GLOBALS['rest_api_test_tables'] = false;

		expect(ss_rest_api_stats())->toBe('requests:U errors:U throttled:U kbytes:U avg_ms:U callers:U active_keys:U expiring_keys:U');
	});

	it('averages the last full poller interval per minute', function () {
		$GLOBALS['rest_api_test_settings']['poller_interval']           = '300';
		$GLOBALS['rest_api_test_settings']['rest_api_key_reminder_days'] = '30';
		$GLOBALS['rest_api_test_db']['row']                             = function (string $sql, array $params): array {
			return str_contains($sql, 'rest_api_usage')
				? ['requests' => 600, 'errors' => 15, 'throttled' => 5, 'bytes' => 5242880, 'msecs' => 12000, 'callers' => 3]
				: ['active' => 4, 'expiring' => 1];
		};

		$now = mktime(10, 7, 30, 12, 8, 2026);

		expect(ss_rest_api_stats($now))->toBe('requests:120 errors:3 throttled:1 kbytes:1024 avg_ms:20 callers:3 active_keys:4 expiring_keys:1');

		$usage = array_values(array_filter($GLOBALS['rest_api_test_sql'], fn (array $q): bool => str_contains($q[0], 'rest_api_usage')));
		$keys  = array_values(array_filter($GLOBALS['rest_api_test_sql'], fn (array $q): bool => str_contains($q[0], 'rest_api_keys')));

		expect($usage[0][1])->toBe(['2026-12-08 10:02:00', '2026-12-08 10:07:00']);
		expect($keys[0][1])->toBe([30]);
	});

	it('reports zero latency when there were no requests', function () {
		$GLOBALS['rest_api_test_settings']['poller_interval'] = '60';
		$GLOBALS['rest_api_test_db']['row']                   = [];

		expect(ss_rest_api_stats())->toBe('requests:0 errors:0 throttled:0 kbytes:0 avg_ms:0 callers:0 active_keys:0 expiring_keys:0');
	});
});
