<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* cmd.php, cmd_realtime.php and remote_agent.php wait for the PHP Script Server to report its
 * start before they send it requests. PHP can print a startup warning or deprecation notice
 * first, so the output is read until a line reports the start; only output that ends without
 * one is a failure, and a process that stays silent does not hold up its caller. The unchanged
 * function runs here against stand-in processes. */

namespace ScriptServerStartedFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/poller.php', 'poller_script_server_started', __NAMESPACE__);

function started(string $command, float $timeout = 5) : array {
	$process = \proc_open($command, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	$start   = microtime(true);
	$result  = poller_script_server_started($pipes[1], $timeout);
	$elapsed = microtime(true) - $start;

	foreach ($pipes as $pipe) {
		fclose($pipe);
	}

	proc_terminate($process, 9);
	proc_close($process);

	return array($result, $elapsed);
}

test('a script server that reports its start after warning lines has started', function () {
	[$result] = started('echo "PHP Warning:  Module \"snmp\" is already loaded in Unknown on line 0"; echo "Deprecated: a notice from global.php"; echo "PHP Script Server has Started - Parent is cmd"; exec cat > /dev/null');

	expect($result)->toBeTrue();
});

test('a script server that reports its start straight away has started', function () {
	[$result] = started('echo "PHP Script Server has Started - Parent is cmd"; exec cat > /dev/null');

	expect($result)->toBeTrue();
});

test('output that ends without the start has not started', function () {
	[$result] = started('echo "PHP Fatal error:  something went wrong"; exit 255');

	expect($result)->toBeFalse();
});

test('a silent process is given up on after the time limit', function () {
	[$result, $elapsed] = started('exec sleep 30', 1);

	expect($result)->toBeFalse()
		->and($elapsed)->toBeLessThan(3.0);
});

test('a partial line without a line ending does not hold up the caller', function () {
	[$result, $elapsed] = started('printf "PHP Warning: half a line"; exec sleep 30', 1);

	expect($result)->toBeFalse()
		->and($elapsed)->toBeLessThan(3.0);
});

/* Windows cannot select() on the pipes of a process, so there the lines are read as they come */
function unselectable(string $output) {
	$stream = fopen('php://memory', 'w+');

	fwrite($stream, $output);
	rewind($stream);

	return $stream;
}

test('where the pipe cannot be selected, warning lines before the start are read past', function () {
	expect(poller_script_server_started(unselectable("PHP Warning:  Module \"snmp\" is already loaded\nPHP Script Server has Started - Parent is cmd\n"), 5, false))->toBeTrue();
});

test('where the pipe cannot be selected, output that ends without the start has not started', function () {
	expect(poller_script_server_started(unselectable("PHP Fatal error:  something went wrong\n"), 5, false))->toBeFalse();
});
