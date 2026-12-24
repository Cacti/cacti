<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

namespace PollerAutomationOfflineFixture;

/*
 * Runs the remote-poller connection guard at the top of poller_automation.php
 * with the notification debounce either open or closed, and reports whether
 * the script stopped there or went on to run discovery against the local DB.
 */

require dirname(__DIR__) . '/Helpers/SourceSlice.php';

$debounce = ($argv[1] ?? 'open') === 'open';
$connection = $argv[2] ?? 'offline';
$events = [];

function db_force_remote_cnn(): void {
	$GLOBALS['events'][] = 'remote';
}

function debounce_run_notification(string $id): bool {
	$GLOBALS['events'][] = 'debounce:' . $id;
	return $GLOBALS['debounce'];
}

function cacti_log(mixed ...$args): void {
	$GLOBALS['events'][] = 'log';
}

function admin_email(mixed ...$args): void {
	$GLOBALS['events'][] = 'email';
}

function __(string $text, mixed ...$args): string {
	return $text;
}

register_shutdown_function(static function (): void {
	print json_encode(['events' => $GLOBALS['events'], 'continued' => $GLOBALS['continued'] ?? false], JSON_THROW_ON_ERROR) . PHP_EOL;
	exit(0);
});

$GLOBALS['continued'] = false;
\cacti_fixture_source_block(dirname(__DIR__, 2) . '/poller_automation.php', __NAMESPACE__,
	'/^(if \(\$config\[\'poller_id\'\] > 1\) \{\n\tif \(\$config\[\'connection\'\] == \'online\'\) \{.*?^\}\n)/ms',
	['config' => ['poller_id' => 2, 'connection' => $connection], 'rdatabase_hostname' => 'main.example']);
$GLOBALS['continued'] = true;
