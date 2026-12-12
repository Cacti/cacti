<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
$queries  = [];
$logs     = [];
$debug    = false;
define('POLLER_VERBOSITY_MEDIUM', 3);
define('POLLER_VERBOSITY_NONE', 0);
define('CACTI_WEB', false);

function db_fetch_cell_prepared(string $sql, array $params = []) : string {
	if (str_contains($sql, 'COUNT(*)')) {
		// Rows this network owns after priming; by default every queued address.
		return (string) ($GLOBALS['scenario']['owned'] ?? cacti_sizeof(probe_addresses()));
	}

	return str_contains($sql, 'ignore_ips') ? $GLOBALS['scenario']['ignore'] : $GLOBALS['scenario']['range'];
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	if (!str_starts_with(trim($sql), 'INSERT INTO automation_ips') || substr_count($sql, '?') !== count($params)) {
		throw new RuntimeException('Unexpected discovery write');
	}
	$GLOBALS['queries'][] = $params;

	return true;
}

/**
 * Returns the addresses bound to every recorded insert, in order.
 *
 * @return string[] The primed addresses, each bound with network 7.
 */
function probe_addresses() : array {
	$addresses = [];

	foreach ($GLOBALS['queries'] as $params) {
		if (!count($params)) {
			throw new RuntimeException('Empty discovery INSERT');
		}

		foreach (array_chunk($params, 2) as [$address, $network]) {
			if ($network !== 7) {
				throw new RuntimeException('Address bound to the wrong network');
			}
			$addresses[] = $address;
		}
	}

	return $addresses;
}

function read_config_option(string $name) : string {
	return '';
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function cacti_log(mixed ...$args) : void {
	// automation_debug() also logs; keep only operator notes and warnings.
	if (str_starts_with($args[0], 'NOTE:') || str_starts_with($args[0], 'WARNING:')) {
		$GLOBALS['logs'][] = $args[0];
	}
}

function htmle(mixed $string) : string {
	return htmlspecialchars((string) $string, ENT_QUOTES, 'UTF-8');
}

require dirname(__DIR__, 2) . '/lib/api_automation.php';

pcntl_async_signals(true);
pcntl_signal(SIGALRM, static function () : void {
	throw new RuntimeException('Discovery address enumeration did not terminate');
});
pcntl_alarm(2);

try {
	// An unparseable range prints its debug line on the CLI; keep stdout JSON.
	ob_start();
	automation_primeIPAddressTable(7);
	ob_end_clean();
	$addresses = probe_addresses();
	$result    = ['completed' => true, 'addresses' => $addresses, 'writes' => count($queries), 'logs' => $logs];
} catch (RuntimeException $error) {
	$result = ['completed' => false, 'error' => $error->getMessage()];
} finally {
	pcntl_alarm(0);
}

echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
