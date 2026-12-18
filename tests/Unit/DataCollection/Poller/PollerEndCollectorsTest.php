<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* MAX_POLLER_RUNTIME ends two seconds before the next start is due, so a poller that reaches it
 * must leave no data collector of its own running into the next cycle. It, and the signal handler
 * through the same code, send SIGTERM to every unfinished process listed in poller_time for the
 * poller, give them about a second, send SIGKILL to the ones still alive and clear their rows.
 * A pid is only signalled while it still names the data collector its row was written for: a
 * process that is not cmd.php or spine, or that started after its row was written, as a reused
 * pid does, is left alone. The unchanged code runs in
 * tests/fixtures/Core/Poller/PollerEndCollectors.php against live stand-in processes. */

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

	expect($out['alive'])->toBe(array('stranger', 'reused'))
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
	if (!function_exists('pcntl_signal')) {
		$this->markTestSkipped('the poller installs its signal handler through pcntl');
	}

	$out = run('signal');

	expect($out['alive'])->toBe(array('stranger', 'reused'))
		->and($out['elapsed'])->toBeLessThan(2.0)
		->and($out['writes'])->toBe(array(UNFINISHED, 'DELETE FROM poller_time WHERE poller_id = ? [2]'));
});

test('a pid that no longer names the data collector its row was written for is not signalled', function () {
	$out = run('max-runtime');

	$skipped = fn ($name) => array_values(array_filter($out['log'], fn ($line) => str_contains($line, "pid '" . $out['pids'][$name] . "' is not the data collector its poller_time row names")));

	expect($skipped('stranger'))->toHaveCount(1)
		->and($skipped('reused'))->toHaveCount(1)
		->and($skipped('polite'))->toBe(array())
		->and(array_values(array_filter($out['log'], fn ($line) => str_contains($line, "Termination poller process with pid '" . $out['pids']['stranger'] . "'"))))->toBe(array());
});

test('a data collector that has already ended is neither signalled nor reported', function () {
	$out = run('max-runtime');

	expect(array_values(array_filter($out['log'], fn ($line) => str_contains($line, "pid '" . $out['pids']['ended'] . "'"))))->toBe(array());
});

test('a poller that reaches its maximum runtime starts no further polling run', function () {
	/* the loop counts this run as its last, so it finishes as after the last run */
	expect(run('max-runtime')['runs'])->toBe(4);
});

test('no polling run starts once the maximum runtime has passed', function () {
	$source = (string) file_get_contents(dirname(__DIR__, 4) . '/poller.php');
	$loop   = substr($source, (int) strpos($source, 'while ($poller_runs_completed < $poller_runs) {'));

	/* the first statement of the polling loop leaves it once the runtime has passed */
	expect(preg_match('/^while \(\$poller_runs_completed < \$poller_runs\) \{\n\t\/\*[^\n]*\*\/\n\tif \(microtime\(true\) > \$poller_start \+ MAX_POLLER_RUNTIME\) \{\n\t\t[^\n]*\n\n\t\tbreak;\n\t\}/', $loop))->toBe(1);
});

test('the maximum runtime is checked before the poller output of a waiting run is processed', function () {
	$source = (string) file_get_contents(dirname(__DIR__, 4) . '/poller.php');
	$wait   = substr($source, (int) strpos($source, '$mtb = microtime(true);'));

	$deadline = strpos($wait, 'if (microtime(true) > $poller_start + MAX_POLLER_RUNTIME) {');
	$output   = strpos($wait, 'process_poller_output($rrdtool_pipe);');

	expect($deadline)->toBeInt()
		->and($output)->toBeInt()
		->and($deadline)->toBeLessThan($output);
});
