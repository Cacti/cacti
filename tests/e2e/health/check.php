<?php
// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.

use Cacti\Clock\Clock;
use Cacti\Clock\MockClock;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 3) . '/include/cli_check.php';
require_once CACTI_PATH_LIBRARY . '/CactiHealth.php';

if ($database_default !== 'cacti_queue_e2e' || getenv('CACTI_HEALTH_TEST_DISPOSABLE') !== '1') {
	throw new RuntimeException('Run in the disposable queue test database only.');
}

function check_health_result(bool $ok, string $description): void {
	if (!$ok) {
		throw new RuntimeException($description);
	}

	print "OK $description\n";
}

function health_command(string ...$args): array {
	$command = new Process([PHP_BINARY, CACTI_PATH_CLI . '/health.php', ...$args]);
	$command->setTimeout(14);
	$command->mustRun();
	check_health_result($command->getErrorOutput() === '' && !str_contains($command->getOutput(), 'private test'), 'no diagnostic leaks');

	return array_column(json_decode($command->getOutput(), true, flags: JSON_THROW_ON_ERROR), null, 'id');
}

foreach (['--help' => ['-h', '-H'], '--version' => ['-v', '-V']] as $option => $aliases) {
	$expected = null;

	foreach ([$option, ...$aliases] as $argument) {
		$process = new Process([PHP_BINARY, CACTI_PATH_CLI . '/health.php', $argument]);
		$process->mustRun();
		$output   = trim($process->getOutput());
		$expected = $expected ?? $output;
		check_health_result($process->getErrorOutput() === '' && $output === $expected &&
			($option === '--version' ? str_contains($output, 'Version ') && !str_contains($output, "\n") : substr_count($output, "\n") >= 2), $argument);
	}
}

$invalid = new Process([PHP_BINARY, CACTI_PATH_CLI . '/health.php', '--invalid']);
check_health_result($invalid->run() === 2 && $invalid->getOutput() === '' && str_contains($invalid->getErrorOutput(), 'Usage:'), 'invalid argument');

$empty = health_command();
check_health_result($empty['core.poller']['observed_at'] === null && $empty['core.queue']['reason'] === 'not_observed', 'no fabricated observations');
db_execute("DELETE FROM settings WHERE name = 'poller_lastrun_1'");
$initial = health_command('--refresh');
check_health_result($initial['core.poller']['reason'] === 'no_run' && $initial['core.queue']['reason'] === 'operational', 'empty installation');

db_execute("INSERT INTO plugin_config (directory, name, status, version) VALUES ('healthsample', 'Sample', 1, '1.0')");
db_execute("INSERT INTO plugin_hooks (name, hook, file, `function`, status)
	VALUES ('healthsample', 'health_checks', 'setup.php', 'healthsample_register', 1)");
db_execute("INSERT INTO queue_messages (message_id, queue_name, topic, message_type, payload, metadata, status)
	VALUES (REPEAT('b',32), 'default', 'health', 'probe', '{}', '{}', 'dead')");
set_config_option('poller_interval', '60');
set_config_option('poller_lastrun_1', time() - 125);
set_config_option('healthsample_next_1', time() - 3600);
set_config_option('healthsample_fail', '1');

$refresh = new Process([PHP_BINARY, CACTI_PATH_CLI . '/health.php', '--refresh']);
$refresh->start();
$until = microtime(true) + 5;

while (!glob(CACTI_PATH_CACHE . '/healthsample-ready') && microtime(true) < $until) {
	usleep(20000);
}
check_health_result($refresh->isRunning(), 'first writer active');
$busy = new Process([PHP_BINARY, CACTI_PATH_CLI . '/health.php', '--refresh']);
check_health_result($busy->run() === 1, 'another writer cannot enter');
check_health_result($refresh->wait() === 0 && $refresh->getErrorOutput() === '', 'refresh survives exception and timeout');
$results = health_command();
check_health_result(array_values($results) === json_decode($refresh->getOutput(), true, flags: JSON_THROW_ON_ERROR), 'repeatable read');
check_health_result($results['core.poller']['reason'] === 'late' && $results['core.queue']['reason'] === 'dead_letters', 'late collector and dead letters');
check_health_result($results['healthsample.daily']['reason'] === 'missed' && $results['healthsample.daily']['owner'] === 'healthsample', 'plugin schedule and owner');
check_health_result($results['healthsample.failure']['reason'] === 'unavailable', 'isolated failure');
check_health_result($results['healthsample.slow']['reason'] === 'timeout' && $results['healthsample.slow']['duration_ms'] >= 1900, 'timeout duration');
check_health_result($results['healthsample.after']['status'] === 'healthy', 'next check still ran');
check_health_result(db_fetch_cell("SELECT status FROM queue_messages WHERE message_id = REPEAT('b',32)") === 'dead', 'queue ownership unchanged');

$clock = Clock::get();
Clock::set(new MockClock('@' . ($results['core.poller']['observed_at'] + 600)));
check_health_result(CactiHealth::registry()->results()[0]['stale'], 'snapshot expires at the documented boundary');
Clock::set($clock);
set_config_option('healthsample_fail', '');
set_config_option('poller_lastrun_1', time());
set_config_option('queue_default_transport', 'unavailable_test');
$recovered = health_command('--refresh');
check_health_result($recovered['core.queue']['reason'] === 'unavailable' && $recovered['core.poller']['status'] === 'healthy', 'queue outage does not prevent diagnosis');
check_health_result($recovered['healthsample.slow']['reason'] === 'complete' && $recovered['healthsample.failure']['reason'] === 'complete', 'recovery');

set_config_option('healthsample_broken', '1');
check_health_result(array_keys(health_command()) === ['core.poller', 'core.queue'], 'registration failure leaves core intact');
set_config_option('healthsample_broken', '');
set_config_option('healthsample_exhaust', '1');
$exhausted = health_command('--refresh');
check_health_result($exhausted['healthsample.wait5']['reason'] === 'budget' && $exhausted['healthsample.daily']['status'] === 'skipped', 'bounded run marks unprocessed checks');
set_config_option('healthsample_exhaust', '');
$disabled = new Process([PHP_BINARY, '-d', 'disable_functions=proc_open', CACTI_PATH_CLI . '/health.php', '--refresh']);
$disabled->mustRun();
check_health_result(json_decode($disabled->getOutput(), true, flags: JSON_THROW_ON_ERROR)[0]['reason'] === 'unavailable', 'missing worker support');

db_execute("UPDATE plugin_config SET status = 0 WHERE directory = 'healthsample'");
check_health_result(array_keys(health_command()) === ['core.poller', 'core.queue'], 'disabled plugin disappears immediately');

$_SESSION[SESS_USER_ID] = 3;

try {
	CactiHealth::registry();

	throw new RuntimeException('Guest received privileged observations.');
} catch (RuntimeException $e) {
	check_health_result($e->getMessage() === 'FORBIDDEN', 'restricted user rejected');
}
