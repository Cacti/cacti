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

namespace AdvancedPingPortTest;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 3) . '/lib/script_server.php';

class Net_Ping {
	public array $host = [];
	public int $retries;
	public int $port;
	public float $ping_status   = 2.0;
	public static array $probes = [];

	public function ping(int $avail_method = AVAIL_SNMP_AND_PING, int $ping_type = PING_ICMP, int $timeout = 500, int $retries = 3) : bool {
		self::$probes[] = [$ping_type, $this->port];

		return true;
	}
}

function db_fetch_cell_prepared(string $sql, array $params = [], string $col_name = '', bool $log = true, mixed $db_conn = false, float $timeout = 0) : mixed {
	return 400;
}

function read_config_option(string $config_name, bool $force = false) : mixed {
	return $config_name === 'script_timeout' ? 25 : '';
}

cacti_fixture_source_function(dirname(__DIR__, 3) . '/scripts/ss_fping.php', 'ss_fping', __NAMESPACE__);

test('Advanced Ping accepts the optional port from the Script Server', function (string $arguments, int $method, int $port) {
	Net_Ping::$probes = [];
	$params           = [];
	expect(parseArgs($arguments, $params))->toBeTrue()
		->and(ss_fping(...$params))->toBe('min:2.0000 avg:2.0000 max:2.0000 dev:0.0000 loss:0.0000')
		->and(Net_Ping::$probes)->toBe([[$method, $port]]);
})->with([
	'empty ICMP port'   => ["'127.0.0.1' '1' 'ICMP' ''", PING_ICMP, 80],
	'omitted TCP port'  => ['127.0.0.1 1 TCP', PING_TCP, 80],
	'explicit UDP port' => ['127.0.0.1 1 UDP 123', PING_UDP, 123],
]);

test('an invalid Advanced Ping port does not send a probe', function () {
	Net_Ping::$probes = [];

	expect(ss_fping('127.0.0.1', 1, 'TCP', 'invalid'))->toBe('U')
		->and(Net_Ping::$probes)->toBe([]);
});
