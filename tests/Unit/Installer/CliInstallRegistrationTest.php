<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * cli/install_cacti.php and cli/upgrade_database.php hold one registration
 * between them. One left by a process that crashed under a previous host name
 * is kept until its timeout, a day, unless --force clears it first. Their
 * registration blocks run unchanged in
 * tests/fixtures/Core/CliInstallRegistrationProbe.php against recorded
 * registry calls; what the clearing itself removes is covered by
 * tests/Unit/DataCollection/Poller/ProcessRegistryHostsTest.php.
 */

/** @return array{0: int, 1: array{output: string, calls: array<int, string>}} the exit status and what the block printed and called */
function cli_install_registration(string $script, bool $force, bool $held) : array {
	$pipes   = array();
	$process = proc_open(array(PHP_BINARY, '-d', 'display_errors=stderr', dirname(__DIR__, 2) . '/fixtures/Core/CliInstallRegistrationProbe.php',
		json_encode(array('script' => $script, 'force' => $force, 'held' => $held))),
		array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	$stdout  = stream_get_contents($pipes[1]);
	$stderr  = stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	$status = proc_close($process);

	expect($stderr)->toBe('');

	return array($status, json_decode($stdout, true, 512, JSON_THROW_ON_ERROR));
}

test('--force clears the stale registration before registering', function ($script, $taskid) {
	[$exit, $result] = cli_install_registration($script, true, false);

	expect($exit)->toBe(0)
		->and($result['calls'])->toBe(array("clear install master $taskid", "register install master $taskid 86400", 'unregister at shutdown install master 0'));
})->with(array('install' => array('install', '0'), 'upgrade' => array('upgrade', '0')));

test('a refusal with --force says the registration is still held rather than suggesting --force', function ($script, $message) {
	[$exit, $result] = cli_install_registration($script, true, true);

	expect($exit)->toBe(1)
		->and($result['calls'])->toBe(array('clear install master 0', 'register install master 0 86400'))
		->and($result['output'])->toStartWith($message)
		->and($result['output'])->toContain('still running on this host')
		->and($result['output'])->not->toContain('rerun with --force');
})->with(array(
	'install' => array('install', 'An Installation was already in progress'),
	'upgrade' => array('upgrade', 'An installation or upgrade is already in progress.'),
));

test('without --force the registration is left alone and a refusal names --force', function ($script, $taskid, $message) {
	[$exit, $result] = cli_install_registration($script, false, true);

	expect($exit)->toBe(1)
		->and($result['calls'])->toBe(array("register install master $taskid 86400"))
		->and($result['output'])->toStartWith($message)
		->and($result['output'])->toContain('--force');
})->with(array(
	'install' => array('install', '0', 'An Installation was already in progress'),
	'upgrade' => array('upgrade', '0', 'An installation or upgrade is already in progress.'),
));
