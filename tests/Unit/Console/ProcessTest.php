<?php

declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

use Cacti\Process\ScriptProcess;

require_once dirname(__DIR__, 3) . '/lib/scripts/ScriptProcess.php';

/**
 * Start PHP code on temporary files and return the child with its output file.
 *
 * @param list<string> $arguments
 *
 * @return array{0: ScriptProcess, 1: resource}
 */
function console_child(string $code, array $arguments = []): array {
	$output = tmpfile();
	$child  = new ScriptProcess([PHP_BINARY, '-r', $code, ...$arguments], tmpfile(), $output, $output);

	return [$child, $output];
}

/**
 * Wait for the child to have written something, and return it.
 *
 * @param resource $output
 */
function console_child_said(mixed $output): string {
	for ($i = 0; $i < 300; $i++) {
		rewind($output);
		$text = (string) stream_get_contents($output);

		if ($text !== '') {
			return $text;
		}
		usleep(10000);
	}

	throw new RuntimeException('The child wrote nothing.');
}

it('runs the words without a shell, in the caller\'s directory and environment', function (): void {
	putenv('CACTI_RUN_KEPT=kept');

	try {
		[$child, $output] = console_child('echo json_encode([getcwd(),getenv("CACTI_RUN_KEPT"),$argv[1]]);exit(7);', ['a b * $HOME; `id`']);

		expect($child->awaitExit())->toBe(7)
			->and(json_decode(console_child_said($output), true))->toBe([getcwd(), 'kept', 'a b * $HOME; `id`'])
			->and($child->awaitExit())->toBe(7);
	} finally {
		putenv('CACTI_RUN_KEPT');
	}
});

it('passes a signal to the child and reports 128 plus its number', function (): void {
	if (!function_exists('posix_kill') || !function_exists('pcntl_signal')) {
		$this->markTestSkipped('ext-pcntl and ext-posix are needed to send signals.');
	}

	[$child, $output] = console_child('echo "ready"; sleep(10);');
	console_child_said($output);
	$child->sendSignal(SIGTERM);

	expect($child->awaitExit())->toBe(128 + SIGTERM);

	// the child is gone: nothing to signal, and its status stands
	$child->sendSignal(SIGKILL);
	expect($child->awaitExit())->toBe(128 + SIGTERM);
});

it('says so when the child cannot be started', function (): void {
	expect(static fn () => new ScriptProcess([PHP_BINARY], fopen('php://memory', 'r'), tmpfile(), tmpfile()))->toThrow(RuntimeException::class, 'Unable to start ' . PHP_BINARY . '.');
});

it('lets an abandoned child clean up before it ends', function (): void {
	if (!function_exists('posix_kill') || !function_exists('pcntl_signal')) {
		$this->markTestSkipped('ext-pcntl and ext-posix are needed to send signals.');
	}

	[$child, $output] = console_child('pcntl_async_signals(true); pcntl_signal(SIGTERM, function () { echo " cleanup"; exit; }); echo getmypid(); while (true) { usleep(10000); }');
	$pid              = (int) console_child_said($output);
	$started          = microtime(true);
	unset($child);

	expect(posix_kill($pid, 0))->toBeFalse()
		->and(microtime(true) - $started)->toBeLessThan(1.0)
		->and(console_child_said($output))->toBe($pid . ' cleanup');
});

it('ends an abandoned child that ignores SIGTERM', function (): void {
	if (!function_exists('posix_kill') || !function_exists('pcntl_signal')) {
		$this->markTestSkipped('ext-pcntl and ext-posix are needed to send signals.');
	}

	[$child, $output] = console_child('pcntl_signal(SIGTERM, SIG_IGN); echo getmypid(); sleep(30);');
	$pid              = (int) console_child_said($output);
	$started          = microtime(true);
	unset($child);

	expect(posix_kill($pid, 0))->toBeFalse()
		->and(microtime(true) - $started)->toBeLessThan(2.5);
});

it('does not wait for ever for a child that cannot be ended', function (): void {
	// a child of another user, such as a set-user-ID program, refuses both signals
	$code = 'namespace Cacti\Process; function proc_terminate($process, $signal) { echo $signal, " "; return false; }'
		. 'require $argv[1]; $child = new ScriptProcess([PHP_BINARY, "-r", "sleep(6);"], STDIN, STDERR, STDERR); unset($child); echo "left";';
	[$parent, $output] = console_child($code, [dirname(__DIR__, 3) . '/lib/scripts/ScriptProcess.php']);
	$started           = microtime(true);

	expect($parent->awaitExit())->toBe(0)
		->and(microtime(true) - $started)->toBeLessThan(4.0)
		->and(console_child_said($output))->toBe('15 9 left');
});
