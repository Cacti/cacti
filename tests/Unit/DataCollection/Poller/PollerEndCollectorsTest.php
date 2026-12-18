<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* MAX_POLLER_RUNTIME ends two seconds before the next start is due, so a poller that reaches it
 * must leave no data collector of its own running into the next cycle. It, and the signal handler
 * through the same code, send SIGTERM to every unfinished process listed in poller_time for the
 * poller, give them about a second, send SIGKILL to the ones still alive and clear their rows.
 * The unchanged code runs in tests/fixtures/Core/Poller/PollerEndCollectors.php against live
 * stand-in processes, one of them ignoring SIGTERM. */

namespace PollerEndCollectorsTest;

const UNFINISHED = "DELETE FROM poller_time WHERE poller_id = ? AND end_time = '0000-00-00 00:00:00' [2]";

function run(string $scenario) : array {
	$pipes   = array();
	$process = proc_open(array(PHP_BINARY, '-d', 'display_errors=stderr', dirname(__DIR__, 3) . '/fixtures/Core/Poller/PollerEndCollectors.php', $scenario), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	$stdout  = (string) stream_get_contents($pipes[1]);
	$stderr  = (string) stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);
	proc_close($process);

	$verdict = json_decode(trim((string) strrchr("\n" . trim($stdout), "\n")), true);

	expect($verdict)->toBeArray($stdout . $stderr);

	return $verdict;
}

test('a poller that reaches its maximum runtime ends its unfinished data collectors within two seconds', function () {
	$out = run('max-runtime');

	expect($out['alive'])->toBe(array())
		->and($out['elapsed'])->toBeLessThan(2.0)
		->and($out['writes'])->toBe(array(UNFINISHED))
		->and(array_values(array_filter($out['log'], fn ($line) => str_contains($line, 'did not end and was killed'))))->toHaveCount(1);
});

test('the data collectors are ended before the plugins are told the poller is exiting', function () {
	$log = run('max-runtime')['log'];

	$terminated = array_keys(array_filter($log, fn ($line) => str_contains($line, 'Termination poller process')));
	$hook       = array_search('hook poller_exiting', $log, true);

	expect($terminated)->toHaveCount(2)
		->and($hook)->toBeInt()
		->and(max($terminated))->toBeLessThan($hook);
});

test('the signal handler ends the unfinished data collectors the same way and clears the rows of its poller', function () {
	$out = run('signal');

	expect($out['alive'])->toBe(array())
		->and($out['elapsed'])->toBeLessThan(2.0)
		->and($out['writes'])->toBe(array(UNFINISHED, 'DELETE FROM poller_time WHERE poller_id = ? [2]'));
});
