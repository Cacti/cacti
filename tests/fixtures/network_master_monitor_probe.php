<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

namespace NetworkMasterMonitorFixture;

/*
 * Runs the Network Master monitor loop of poller_automation.php against a fake
 * automation_processes table and reports whether it finishes the run. The
 * scenario names the state of the single collector worker:
 *   finished - the worker called endTask() before the first check
 *   alive    - the worker is running for three checks, then finishes
 *   dead     - the worker died while its row still says running
 *   no-posix - as alive, on a host without posix_kill(), where
 *              cacti_process_still_running() always reports false
 *   exits    - the worker ends its task and exits after the master read its
 *              row, before the master checks the process
 */

require dirname(__DIR__) . '/Helpers/SourceSlice.php';

$scenario = $argv[1] ?? 'dead';
$checks = 0;
$finished = [];
$logs = [];
$worker = ['pid' => 4242, 'status' => $scenario === 'finished' ? 'done' : 'running'];

function sleep(int $seconds): int {
	$GLOBALS['checks']++;
	if (in_array($GLOBALS['scenario'], ['alive', 'no-posix'], true) && $GLOBALS['checks'] === 3) {
		$GLOBALS['worker']['status'] = 'done';
	}
	if ($GLOBALS['checks'] > 30) {
		$GLOBALS['done'] = true;
		print json_encode(['stuck' => true, 'checks' => $GLOBALS['checks'], 'finished' => $GLOBALS['finished'], 'logs' => $GLOBALS['logs']], JSON_THROW_ON_ERROR) . PHP_EOL;
		exit(0);
	}
	return 0;
}

// the namespaced name is found before the global function, so the loop sees this one
function function_exists(string $name): bool {
	return !($GLOBALS['scenario'] === 'no-posix' && $name === 'posix_kill') && \function_exists($name);
}

function running_workers(): array {
	return $GLOBALS['worker']['status'] === 'running' ? [['pid' => $GLOBALS['worker']['pid']]] : [];
}

function db_fetch_cell_prepared(string $sql, array $params = []): string|int {
	if (str_contains($sql, 'SELECT command')) {
		return 'start';
	}
	if (str_contains($sql, 'SELECT status')) {
		return $GLOBALS['worker']['status'];
	}
	if (str_contains($sql, 'count(*)') || str_contains($sql, 'COUNT(*)')) {
		return count(running_workers());
	}
	throw new \RuntimeException('Unexpected count: ' . $sql);
}

function db_fetch_assoc_prepared(string $sql, array $params = []): array {
	if (str_contains($sql, 'status') && str_contains($sql, 'running')) {
		return running_workers();
	}
	throw new \RuntimeException('Unexpected rows: ' . $sql);
}

function db_fetch_row_prepared(string $sql, array $params = []): array {
	return ['up' => 0, 'snmp' => 0];
}

function db_execute_prepared(string $sql, array $params = []): bool {
	return true;
}

function cacti_process_still_running(mixed $pid): bool {
	if ($GLOBALS['scenario'] === 'exits') {
		$GLOBALS['worker']['status'] = 'done';
		return false;
	}
	return $GLOBALS['scenario'] === 'alive' && (int) $pid === $GLOBALS['worker']['pid'];
}

function endTask(mixed $network_id, mixed $pid): void {
	$GLOBALS['finished'][] = (int) $pid;
	$GLOBALS['worker']['status'] = 'done';
}

function cacti_sizeof(mixed $value): int {
	return is_array($value) ? count($value) : 0;
}

function cacti_log(mixed $message, mixed ...$args): void {
	$GLOBALS['logs'][] = $message;
}

function automation_get_pid(): string {
	return "fixture";
}

function automation_debug(string $message): void {
}

function clearAllTasks(mixed $network_id): void {
}

function reportNetworkStatus(mixed $network_id, mixed $old): void {
}

register_shutdown_function(static function (): void {
	if (!isset($GLOBALS['done'])) {
		print json_encode(['stuck' => false, 'checks' => $GLOBALS['checks'], 'finished' => $GLOBALS['finished'], 'logs' => $GLOBALS['logs']], JSON_THROW_ON_ERROR) . PHP_EOL;
		exit(0);
	}
});

\cacti_fixture_source_block(dirname(__DIR__, 2) . '/poller_automation.php', __NAMESPACE__,
	'/^\t(\$failcount = 0;\n\twhile \(true\) \{\n.*?^\t\}\n)\} else \{\n\tregisterTask/ms',
	['network_id' => 7, 'startTime' => 0, 'start' => 0.0, 'preexisting_devices' => []]);
$GLOBALS['done'] = true;
print json_encode(['error' => 'loop returned'], JSON_THROW_ON_ERROR) . PHP_EOL;
