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
 * is kept until its timeout, a day, unless --clear-registration clears it
 * first. --force keeps its own meaning and never clears a registration, as
 * container entrypoints and shared-database web nodes pass it on every start
 * while another host may be installing. Their registration blocks run
 * unchanged in tests/fixtures/Core/CliInstallRegistrationProbe.php against
 * recorded registry calls; what the clearing itself removes is covered by
 * tests/Unit/DataCollection/Poller/ProcessRegistryHostsTest.php.
 */

/** @return array{0: int, 1: array{output: string, calls: array<int, string>}} the exit status and what the block printed and called */
function cli_install_registration(string $script, bool $force, bool $clear, bool $held) : array {
	$pipes   = array();
	$process = proc_open(array(PHP_BINARY, '-d', 'display_errors=stderr', dirname(__DIR__, 2) . '/fixtures/Core/CliInstallRegistrationProbe.php',
		json_encode(array('script' => $script, 'force' => $force, 'clear' => $clear, 'held' => $held))),
		array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	$stdout  = stream_get_contents($pipes[1]);
	$stderr  = stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	$status = proc_close($process);

	expect($stderr)->toBe('');

	return array($status, json_decode($stdout, true, 512, JSON_THROW_ON_ERROR));
}

dataset('cli registration scripts', array(
	'install' => array('install', 'An Installation was already in progress'),
	'upgrade' => array('upgrade', 'An installation or upgrade is already in progress.'),
));

test('only --clear-registration reaches the registration clearing', function ($script) {
	/* the probe runs the block from its --clear-registration guard, so a clearing added anywhere else would go unseen */
	$source = file_get_contents(dirname(__DIR__, 3) . '/cli/' . ($script == 'install' ? 'install_cacti.php' : 'upgrade_database.php'));

	expect(substr_count($source, 'cacti_process_registry_clear_stale('))->toBe(1)
		->and($source)->toMatch('/^if \\(\\$clear_registration\\) \\{\n\tcacti_process_registry_clear_stale\\(/m');
})->with('cli registration scripts');

test('--clear-registration clears the stale registration before registering', function ($script) {
	[$exit, $result] = cli_install_registration($script, false, true, false);

	expect($exit)->toBe(0)
		->and($result['calls'])->toBe(array('clear install master 0', 'register install master 0 86400', 'unregister at shutdown install master 0'));
})->with('cli registration scripts');

test('--force alone leaves a live installation registered on another host in place', function ($script, $message) {
	[$exit, $result] = cli_install_registration($script, true, false, true);

	expect($exit)->toBe(1)
		->and($result['calls'])->toBe(array('register install master 0 86400'))
		->and($result['output'])->toStartWith($message)
		->and($result['output'])->toContain('--clear-registration');
})->with('cli registration scripts');

test('a refusal with --clear-registration says the registration is still held rather than suggesting it again', function ($script, $message) {
	[$exit, $result] = cli_install_registration($script, false, true, true);

	expect($exit)->toBe(1)
		->and($result['calls'])->toBe(array('clear install master 0', 'register install master 0 86400'))
		->and($result['output'])->toStartWith($message)
		->and($result['output'])->toContain('still running on this host')
		->and($result['output'])->not->toContain('rerun with --clear-registration');
})->with('cli registration scripts');

test('without either option the registration is left alone and a refusal names --clear-registration', function ($script, $message) {
	[$exit, $result] = cli_install_registration($script, false, false, true);

	expect($exit)->toBe(1)
		->and($result['calls'])->toBe(array('register install master 0 86400'))
		->and($result['output'])->toStartWith($message)
		->and($result['output'])->toContain('rerun with --clear-registration')
		->and($result['output'])->not->toContain('--force');
})->with('cli registration scripts');
