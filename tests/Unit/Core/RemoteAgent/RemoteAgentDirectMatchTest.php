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
 * remote_client_authorized() accepts a peer whose address is a configured
 * poller address. An IPv6 poller address is one address however it is
 * written, so the peer's address is compared by value, not as text. The
 * unchanged production function runs with its database, DNS and log calls
 * answered here.
 */

namespace RemoteAgentDirectMatchTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

if (!defined('POLLER_VERBOSITY_MEDIUM')) {
	define('POLLER_VERBOSITY_MEDIUM', 3);
}

function db_fetch_assoc_prepared(string $sql, array $params = [], bool $log = true, mixed $conn = false) : array {
	return array_map(static fn (string $host) : array => ['hostname' => $host], $GLOBALS['remote_agent_test_pollers']);
}

function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP', int $level = 0) : bool {
	$GLOBALS['remote_agent_test_log'][] = $message;

	return true;
}

function cacti_trusted_proxy_match(string $addr, array $list) : bool {
	return false;
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function cacti_strtolower(string $value) : string {
	return strtolower($value);
}

function dns_get_record(string $hostname, int $type) : array {
	return [];
}

function gethostbyaddr(string $ip) : string|false {
	return false;
}

function remote_agent_fcrdns_confirmed(string $client_addr, array $forward_records) : bool {
	return false;
}

\cacti_fixture_source_function(dirname(__DIR__, 4) . '/remote_agent.php', 'remote_client_authorized', __NAMESPACE__);

function authorized(array $pollers, string $client) : bool {
	$server = $_SERVER;

	$GLOBALS['remote_agent_test_pollers'] = array_merge(['127.0.0.1'], $pollers);
	$GLOBALS['remote_agent_test_log']     = [];
	$GLOBALS['remote_agent_whitelist']    = [];
	$GLOBALS['poller_db_cnn_id']          = false;

	try {
		$_SERVER['REMOTE_ADDR'] = $client;

		return remote_client_authorized();
	} finally {
		$_SERVER = $server;
	}
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('poller_db_cnn_id', 'remote_agent_test_log', 'remote_agent_test_pollers', 'remote_agent_whitelist');
});

test('a peer at a configured poller address is authorized', function (string $poller, string $client): void {
	expect(authorized([$poller], $client))->toBeTrue();
})->with([
	'IPv4'                         => ['192.0.2.5', '192.0.2.5'],
	'IPv6 written the same way'    => ['2001:db8::5', '2001:db8::5'],
	'IPv6 written in full'         => ['2001:db8::5', '2001:0db8:0000:0000:0000:0000:0000:0005'],
	'IPv6 configured in full'      => ['2001:0DB8:0:0:0:0:0:5', '2001:db8::5'],
	'IPv4-mapped written two ways' => ['::ffff:192.0.2.5', '::ffff:c000:205'],
]);

test('a peer at any other address is refused', function (string $poller, string $client): void {
	expect(authorized([$poller], $client))->toBeFalse()
		->and($GLOBALS['remote_agent_test_log'])->toContain("Unauthorized remote agent access attempt from $client");
})->with([
	'other IPv4'                      => ['192.0.2.5', '192.0.2.6'],
	'other IPv6'                      => ['2001:db8::5', '2001:db8::6'],
	'IPv4 poller, IPv4-mapped peer'   => ['192.0.2.5', '::ffff:192.0.2.5'],
	'IPv4-mapped poller, IPv4 peer'   => ['::ffff:192.0.2.5', '192.0.2.5'],
	'zone index on the poller'        => ['fe80::5%eth0', 'fe80::5'],
]);

test('a host name poller is not matched as an address', function (): void {
	expect(authorized(['poller.example'], '192.0.2.5'))->toBeFalse()
		->and($GLOBALS['remote_agent_test_log'])->toContain('Unauthorized remote agent access attempt from 192.0.2.5');
});

afterEach(function () : void {
	$this->restoreGlobals();
});
