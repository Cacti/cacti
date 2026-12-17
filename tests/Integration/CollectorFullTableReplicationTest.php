<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

use Symfony\Component\Process\Process;

test('collector replication distinguishes populated, empty and unreadable plugin and data tables', function () : void {
	// The changed-PHP workflow already provisions a disposable MariaDB for its data query tests.
	$prefix = getenv('CACTI_TEST_DB_HOST') ? 'CACTI_TEST_DB_' : 'CACTI_DQ_DB_';
	$host   = getenv($prefix . 'HOST');

	$process = new Process([PHP_BINARY, dirname(__DIR__) . '/Fixtures/Integration/collector_replication.php'], null, [
		'CACTI_TEST_DB_HOST' => $host,
		'CACTI_TEST_DB_PORT' => getenv($prefix . 'PORT') ?: '3306',
		'CACTI_TEST_DB_USER' => getenv($prefix . 'USER') ?: 'root',
		'CACTI_TEST_DB_PASS' => getenv($prefix . ($prefix === 'CACTI_DQ_DB_' ? 'PASSWORD' : 'PASS')) ?: '',
	]);
	$process->mustRun();
	expect(trim($process->getOutput()))->toBe('Collector replication passed');
})->skip(fn () => (!getenv('CACTI_TEST_DB_HOST') && !getenv('CACTI_DQ_DB_HOST')) || !extension_loaded('pdo_mysql'), 'Set CACTI_TEST_DB_HOST to a disposable MariaDB server with CREATE DATABASE privileges.');
