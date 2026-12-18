<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * cli/upgrade_database.php is used from scripts and configuration management,
 * which can only tell a failed or refused upgrade from its exit status.  The
 * version check and the upgrade loop run unchanged in
 * tests/fixtures/Core/UpgradeDatabaseCliProbe.php against recorded database
 * calls.
 */

/** @return array{0: int, 1: array{output: string, stamps: array<int, string>}} the exit status and what the script printed */
function upgrade_database_cli(array $scenario) : array {
	$pipes   = array();
	$process = proc_open(array(PHP_BINARY, '-d', 'display_errors=stderr', dirname(__DIR__, 2) . '/fixtures/Core/UpgradeDatabaseCliProbe.php', json_encode($scenario)),
		array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	$stdout  = stream_get_contents($pipes[1]);
	$stderr  = stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	$status = proc_close($process);

	expect($stderr)->toBe('');

	return array($status, json_decode($stdout, true, 512, JSON_THROW_ON_ERROR));
}

test('a database the code cannot upgrade is refused with a failing exit status', function ($old, $status, $message) {
	[$exit, $result] = upgrade_database_cli(array('mode' => 'check', 'old' => $old));

	expect($exit)->toBe($status)
		->and($result['output'])->toStartWith($message);
})->with(array(
	'up to date'     => array('1.2.32', 0, 'Your Cacti is already up to date (v1.2.32 vs v1.2.32)'),
	'empty'          => array('', 1, "You have created a new database, but have not yet imported the 'cacti.sql' file."),
	'not installed'  => array('new_install', 1, 'This database has not been installed yet.'),
	'0.6.x'          => array('0.6.8', 1, 'You are attempting to install cacti 1.2.32 onto a 0.6.x database.'),
	'newer'          => array('9.9.9', 1, 'The database is at v9.9.9, which is newer than this Cacti v1.2.32.'),
	'not a version'  => array('1.2.32-beta', 1, 'Invalid Cacti version 1.2.32-beta, cannot upgrade to 1.2.32'),
));

test('a database this Cacti knows is upgraded', function () {
	[$exit, $result] = upgrade_database_cli(array('mode' => 'check', 'old' => '1.2.31'));

	expect($exit)->toBe(0)
		->and($result['output'])->toBe('the upgrade can proceed');
});

test('a forced starting version is checked only after the database version', function ($db, $status, $message) {
	[$exit, $result] = upgrade_database_cli(array('mode' => 'check', 'db' => $db, 'force' => '1.2.31'));

	expect($exit)->toBe($status)
		->and($result['output'])->toStartWith($message);
})->with(array(
	'newer database'       => array('9.9.9', 1, 'The database is at v9.9.9, which is newer than this Cacti v1.2.32.'),
	'not installed'        => array('new_install', 1, 'This database has not been installed yet.'),
	'rerun on the release' => array('1.2.32', 0, 'the upgrade can proceed'),
	'older database'       => array('1.2.31', 0, 'the upgrade can proceed'),
));

test('a failed upgrade step is reported and the version stops at the last good step', function () {
	/* 0 is DB_STATUS_ERROR */
	[$exit, $result] = upgrade_database_cli(array('mode' => 'loop', 'old' => '7.0.0', 'db' => '7.0.0', 'statuses' => array('7.0.3' => 0)));

	expect($exit)->toBe(1)
		->and($result['stamps'])->toBe(array('7.0.1', '7.0.2'))
		->and($result['output'])->toContain('ERROR: The upgrade to v7.0.3 failed, the database remains at v7.0.2.');
});

test('a forced rerun never records an older version than the database holds', function () {
	[$exit, $result] = upgrade_database_cli(array('mode' => 'loop', 'old' => '7.0.0', 'db' => '7.0.3'));

	expect($exit)->toBe(0)
		->and($result['stamps'])->toBe(array())
		->and($result['output'])->not->toContain('ERROR');
});

test('a second upgrade reports the installer that holds the lock before judging the version it is changing', function () {
	/* a fresh install keeps new_install as its version until it finishes */
	[$exit, $result] = upgrade_database_cli(array('mode' => 'lock', 'old' => 'new_install', 'force' => '1.2.31', 'held' => true));

	expect($exit)->toBe(1)
		->and($result['output'])->toBe('An installation or upgrade is already in progress.' . PHP_EOL
			. 'If no installation or upgrade is running on any host, rerun with --clear-registration to clear its registration.' . PHP_EOL)
		->and($result['calls'])->toBe(array('register install master'));

	[$exit, $result] = upgrade_database_cli(array('mode' => 'lock', 'old' => 'new_install', 'force' => '1.2.31'));

	expect($exit)->toBe(1)
		->and($result['output'])->toStartWith('This database has not been installed yet.')
		->and($result['calls'])->toBe(array('register install master', 'unregister at shutdown install master 0', 'version'));
});
