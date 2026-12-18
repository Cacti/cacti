<?php

declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

use Cacti\Process\CactiProcessTimeout;
use Cacti\Process\Process;

require_once dirname(__DIR__, 3) . '/lib/Process/Process.php';

/** Whether the child that wrote its process id to $pid has been ended and reaped. */
function console_child_gone(string $pid): bool {
	return ctype_digit($pid) && !posix_kill((int) $pid, 0);
}

it('drains both output streams while feeding input larger than a pipe', function (): void {
	$input = str_repeat('abc', 100000);
	$proc  = new Process([PHP_BINARY, '-r', 'fwrite(STDERR,str_repeat("x",300000)); echo stream_get_contents(STDIN);'], input: [$input, 'end'], timeout: 10);
	$proc->launch();

	expect($proc->awaitExit())->toBe(0)
		->and($proc->capturedOutput())->toBe($input . 'end')
		->and($proc->capturedErrors())->toBe(str_repeat('x', 300000))
		->and($proc->awaitExit())->toBe(0);
});

it('preserves literal arguments, the working directory and added environment values', function (): void {
	putenv('CACTI_RUN_KEPT=kept');
	putenv('CACTI_RUN_DROPPED=dropped');

	try {
		$proc = new Process(
			[PHP_BINARY, '-r', 'echo json_encode([getcwd(),getenv("CACTI_RUN_LABEL"),getenv("CACTI_RUN_KEPT"),getenv("CACTI_RUN_DROPPED"),$argv[1]]);', 'a b * $HOME; `id`'],
			sys_get_temp_dir(),
			['CACTI_RUN_LABEL' => 'run', 'CACTI_RUN_DROPPED' => false]
		);
		$proc->launch();

		expect($proc->awaitExit())->toBe(0)
			->and(json_decode($proc->capturedOutput(), true))->toBe([realpath(sys_get_temp_dir()), 'run', 'kept', false, 'a b * $HOME; `id`']);
	} finally {
		putenv('CACTI_RUN_KEPT');
		putenv('CACTI_RUN_DROPPED');
	}
});

it('relays each stream in order without keeping a copy', function (): void {
	$proc = new Process([PHP_BINARY, '-r', 'foreach(range(1,20000) as $i){echo $i,"\n";} fwrite(STDERR,"err");exit(7);']);
	$seen = [Process::FROM_STDOUT => '', Process::FROM_STDERR => ''];
	$proc->keepNoOutput();
	$proc->launch(static function (string $stream, string $data) use (&$seen): void {
		$seen[$stream] .= $data;
	});

	expect($proc->awaitExit())->toBe(7)
		->and($seen[Process::FROM_STDOUT])->toBe(implode("\n", range(1, 20000)) . "\n")
		->and($seen[Process::FROM_STDERR])->toBe('err')
		->and($proc->capturedOutput())->toBe('')
		->and($proc->capturedErrors())->toBe('');
});

it('passes a signal to the child and reports 128 plus its number', function (): void {
	$proc = new Process([PHP_BINARY, '-r', 'echo "ready"; sleep(10);']);
	$proc->launch(static function () use ($proc): void {
		$proc->sendSignal(SIGTERM);
	});

	expect($proc->awaitExit())->toBe(128 + SIGTERM);

	// the child is gone: nothing to signal, and its status stands
	$proc->sendSignal(SIGTERM);
	expect($proc->awaitExit())->toBe(128 + SIGTERM);
});

it('stops and reaps the child at its time limit', function (): void {
	$pid  = '';
	$proc = new Process([PHP_BINARY, '-r', 'echo getmypid(); sleep(10);'], timeout: 1.0);
	$proc->launch(static function (string $stream, string $data) use (&$pid): void {
		$pid .= $data;
	});
	$start = microtime(true);

	expect(fn () => $proc->awaitExit())->toThrow(CactiProcessTimeout::class)
		->and(microtime(true) - $start)->toBeLessThan(5.0)
		->and(console_child_gone($pid))->toBeTrue()
		->and($proc->awaitExit())->toBe(128 + SIGKILL);
});

it('sets no time limit for null and for zero', function (?float $limit): void {
	$proc = new Process([PHP_BINARY, '-r', 'usleep(100000);'], timeout: $limit);
	$proc->launch();

	expect($proc->awaitExit())->toBe(0);
})->with([null, 0.0]);

it('keeps enforcing the time limit while its input stream is idle', function (): void {
	if (PHP_OS_FAMILY === 'Windows') {
		$this->markTestSkipped('Requires Unix sockets');
	}
	[$read, $write] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);

	try {
		$proc  = new Process([PHP_BINARY, '-r', 'stream_get_contents(STDIN);'], input: $read, timeout: 0.2);
		$start = microtime(true);
		$proc->launch();
		expect(fn () => $proc->awaitExit())->toThrow(CactiProcessTimeout::class)
			->and(microtime(true) - $start)->toBeLessThan(2.0);
	} finally {
		fclose($read);
		fclose($write);
	}
});

it('ends and reaps the child when the output relay throws', function (): void {
	$pid  = '';
	$proc = new Process([PHP_BINARY, '-r', 'echo getmypid(); sleep(10);']);
	$proc->launch(static function (string $stream, string $data) use (&$pid): never {
		$pid .= $data;

		throw new UnexpectedValueException('stop');
	});

	expect(fn () => $proc->awaitExit())->toThrow(UnexpectedValueException::class)
		->and(console_child_gone($pid))->toBeTrue();
});

it('rejects invalid settings and calls out of turn', function (): void {
	$proc  = new Process([PHP_BINARY, '-r', 'echo "ready";']);
	$inner = null;

	expect(fn () => $proc->awaitExit())->toThrow(LogicException::class)
		->and(fn () => new Process([PHP_BINARY], input: new stdClass()))->toThrow(InvalidArgumentException::class)
		->and(fn () => new Process([PHP_BINARY], timeout: -1.0))->toThrow(InvalidArgumentException::class)
		->and(fn () => new Process([PHP_BINARY], timeout: INF))->toThrow(InvalidArgumentException::class);

	$proc->launch(static function () use ($proc, &$inner): void {
		try {
			$proc->awaitExit();
		} catch (LogicException $error) {
			$inner = $error;
		}
	});

	expect(fn () => $proc->launch())->toThrow(LogicException::class)
		->and($proc->awaitExit())->toBe(0)
		->and($inner)->toBeInstanceOf(LogicException::class)
		->and(fn () => $proc->launch())->toThrow(LogicException::class);
});

it('runs a child on the terminal itself when told to', function (): void {
	$proc = new Process([PHP_BINARY, '-r', 'exit(3);']);
	$proc->handOverTerminal();
	$proc->launch();

	expect($proc->awaitExit())->toBe(3)
		->and($proc->capturedOutput())->toBe('')
		->and(Process::terminalAvailable())->toBe(stream_isatty(STDIN) && stream_isatty(STDOUT) && stream_isatty(STDERR));
});

it('ends and reaps the child when it is abandoned', function (): void {
	$file = (string) tempnam(sys_get_temp_dir(), 'cacti-child-');

	try {
		$proc = new Process([PHP_BINARY, '-r', 'file_put_contents($argv[1], getmypid()); sleep(10);', $file], input: 'data');
		$proc->launch();

		for ($i = 0; $i < 200 && file_get_contents($file) === ''; $i++) {
			usleep(20000);
		}
		unset($proc);

		expect(console_child_gone((string) file_get_contents($file)))->toBeTrue();
	} finally {
		unlink($file);
	}
});
