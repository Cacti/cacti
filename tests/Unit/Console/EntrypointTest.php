<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

declare(strict_types = 1);

/*
 * The real bin/cacti, run as a program. A copy of it stands in a directory
 * where cli/queue_worker.php is a script from tests/fixtures/Console/cli, so that
 * "bin/cacti queue_worker" runs that script. Where it matters the script is also
 * run directly, and both must give the same.
 */

require_once dirname(__DIR__, 2) . '/Helpers/ConsoleRun.php';

/**
 * Install bin/cacti with $fixture as its queue worker script, and return the directory.
 */
function console_install(string $fixture): string {
	$real = dirname(__DIR__, 3);
	$root = sys_get_temp_dir() . '/cacti-console-' . getmypid();

	if (!is_dir($root)) {
		mkdir($root . '/bin', 0700, true);
		mkdir($root . '/cli');
		mkdir($root . '/include');
		copy($real . '/bin/cacti', $root . '/bin/cacti');
		copy($real . '/include/cli_only.php', $root . '/include/cli_only.php');
		symlink($real . '/include/vendor', $root . '/include/vendor');
	}
	symlink($real . '/tests/fixtures/Console/cli/' . $fixture . '.php', $root . '/cli/queue_worker.php');

	return $root;
}

afterEach(function (): void {
	$root = sys_get_temp_dir() . '/cacti-console-' . getmypid();

	foreach (['bin/cacti', 'cli/queue_worker.php', 'include/cli_only.php', 'include/vendor'] as $file) {
		if (is_link($root . '/' . $file) || is_file($root . '/' . $file)) {
			unlink($root . '/' . $file);
		}
	}

	foreach (['/bin', '/cli', '/include', ''] as $directory) {
		if (is_dir($root . $directory)) {
			rmdir($root . $directory);
		}
	}
});

/**
 * The same script run directly and through bin/cacti.
 *
 * @param list<string> $arguments
 *
 * @return array{direct: list<string>, launcher: list<string>}
 */
function console_both(string $fixture, array $arguments = []): array {
	$root = console_install($fixture);

	return [
		'direct'   => [$root . '/cli/queue_worker.php', ...$arguments],
		'launcher' => [$root . '/bin/cacti', 'queue_worker', ...$arguments],
	];
}

/**
 * Run PHP on a command line and return its status, output and errors.
 *
 * @param list<string>               $command
 * @param resource|null              $stdin
 * @param array<string, string>|null $environment
 */
function console_php(array $command, mixed $stdin = null, ?array $environment = null): ConsoleRun {
	$stdout  = console_file();
	$stderr  = console_file();
	$process = proc_open([PHP_BINARY, ...$command], [$stdin ?? console_file(), $stdout, $stderr], $pipes, null, $environment);

	return new ConsoleRun(proc_close($process), console_read($stdout), console_read($stderr));
}

function console_needs_signals(): void {
	if (!function_exists('posix_kill') || !function_exists('pcntl_signal')) {
		test()->markTestSkipped('ext-pcntl and ext-posix are needed to send signals.');
	}
}

it('says so when the dependencies are not installed', function (): void {
	$root = console_install('probe');
	unlink($root . '/include/vendor');
	$run = console_php([$root . '/bin/cacti', 'list']);

	expect($run->status)->toBe(1)
		->and($run->output)->toBe('')
		->and($run->errors)->toBe("Cacti dependencies are not installed. Run composer install.\n");
});

it('passes on the words, both output streams and the exit status', function (): void {
	foreach (console_both('probe', ['--a=b', '', 'x y', '$HOME']) as $command) {
		$run = console_php($command);

		expect([$run->status, $run->output, $run->errors])->toBe([23, '["--a=b","","x y","$HOME"]', 'probe-error']);
	}
});

it('keeps stdout and stderr apart, and in order in one file', function (): void {
	foreach (console_both('streams') as $command) {
		$run     = console_php($command);
		$both    = console_file();
		$process = proc_open([PHP_BINARY, ...$command], [console_file(), $both, $both], $pipes);

		expect($run->output)->toBe("out 1\nout 2\n")
			->and($run->errors)->toBe("err 1\nerr 2\n")
			->and(proc_close($process))->toBe(0)
			->and(console_read($both))->toBe("out 1\nerr 1\nout 2\nerr 2\n");
	}
});

it('passes on 40 MB without holding it', function (): void {
	$command = console_both('bulk', ['400000'])['launcher'];
	$stdout  = console_file();
	$stderr  = console_file();

	// 8 MB is enough for bin/cacti itself; the script has its own limit
	$process = proc_open([PHP_BINARY, '-d', 'memory_limit=8M', ...$command], [console_file(), $stdout, $stderr], $pipes);

	expect(proc_close($process))->toBe(0)
		->and(console_read($stderr))->toBe('')
		->and(fstat($stdout)['size'])->toBe(400000 * 100);
});

it('gives the script the caller\'s input from a file or a pipe', function (): void {
	foreach (console_both('echo_input') as $command) {
		expect(console_php($command, console_file("first\nsecond\n"))->output)->toBe("first\nsecond\n");

		$process = proc_open([PHP_BINARY, ...$command], [['pipe', 'r'], ['pipe', 'w'], console_file()], $pipes);
		fwrite($pipes[0], "typed\n");
		fclose($pipes[0]);

		expect(stream_get_contents($pipes[1]))->toBe("typed\n")
			->and(proc_close($process))->toBe(0);
	}
});

it('gives the script no other file when its own input is closed', function (): void {
	$command = console_both('echo_input')['launcher'];
	$stdout  = console_file();
	$stderr  = console_file();
	$process = proc_open(['/bin/sh', '-c', 'exec "$@" <&-', 'sh', PHP_BINARY, ...$command], [console_file(), $stdout, $stderr], $pipes);

	expect(proc_close($process))->toBe(0)
		->and(console_read($stdout))->toBe('')
		->and(console_read($stderr))->toBe('');
});

it('refuses to run when it cannot identify its own file', function (): void {
	$root = console_install('probe');

	// The script is opened before this file runs. Removing it leaves its
	// descriptor in the place of the closed input, but stat() of its path fails.
	$prepend = $root . '/remove_script.php';
	file_put_contents($prepend, '<?php @unlink(' . var_export($root . '/bin/cacti', true) . ');');

	$stdout  = console_file();
	$stderr  = console_file();
	$command = ['/bin/sh', '-c', 'exec "$@" <&-', 'sh', PHP_BINARY, '-d', 'auto_prepend_file=' . $prepend, $root . '/bin/cacti', 'nope'];

	$status = proc_close(proc_open($command, [console_file(), $stdout, $stderr], $pipes));

	// The directory is shared with the other tests and removed by afterEach
	unlink($prepend);

	expect($status)->toBe(1)
		->and(console_read($stdout))->toBe('')
		->and(console_read($stderr))->toBe("Cacti cannot identify its own file.\n");
});

it('connects each closed stream to the null device, and only those', function (string $closed): void {
	if (!is_dir('/proc/self/fd')) {
		$this->markTestSkipped('/proc is needed to see what a stream is connected to.');
	}

	$result  = (string) tempnam(sys_get_temp_dir(), 'cacti-result-');
	$command = console_both('descriptors', [$result])['launcher'];
	$files   = array_map(static fn (int $number): string => (string) tempnam(sys_get_temp_dir(), 'cacti-stream-' . $number . '-'), [0, 1, 2]);
	file_put_contents($files[0], "input\n");

	try {
		// Open each file for reading and writing to expose any mix-up.
		// The Xdebug control socket and the coverage prepend file can take a
		// closed descriptor before the launcher runs. Keep this probe free of both.
		$process = proc_open(
			['/bin/sh', '-c', 'exec "$@" ' . implode(' ', array_map(static fn (string $number): string => $number . '>&-', str_split($closed))), 'sh', PHP_BINARY, '-d', 'xdebug.control_socket=off', '-d', 'auto_prepend_file=', ...$command],
			array_map(static fn (string $file): array => ['file', $file, 'r+'], $files),
			$pipes
		);

		$open = static fn (int $number): bool => !str_contains($closed, (string) $number);

		expect(proc_close($process))->toBe(0)
			->and(explode("\n", (string) file_get_contents($result)))->toBe(array_map(static fn (int $number): string => $open($number) ? $files[$number] : '/dev/null', [0, 1, 2]))
			->and(file_get_contents($files[0]))->toBe("input\n")
			->and(file_get_contents($files[1]))->toBe($open(1) ? "out\n" : '')
			->and(file_get_contents($files[2]))->toBe($open(2) ? "err\n" : '');
	} finally {
		array_map(unlink(...), [$result, ...$files]);
	}
})->with(['0', '1', '2', '01', '02', '12', '012']);

it('keeps a standard stream that is a socket', function (int $type): void {
	$command = console_both('streams')['launcher'];
	$ours    = [];
	$theirs  = [console_file()];

	foreach ([1, 2] as $number) {
		[$ours[$number], $theirs[$number]] = stream_socket_pair(STREAM_PF_UNIX, $type, 0);
		stream_set_timeout($ours[$number], 5);
	}

	$process = proc_open([PHP_BINARY, ...$command], $theirs, $pipes);

	// a datagram is read whole, a stream may give both lines at once
	expect(proc_close($process))->toBe(0)
		->and(fread($ours[1], 6) . fread($ours[1], 6))->toBe("out 1\nout 2\n")
		->and(fread($ours[2], 6) . fread($ours[2], 6))->toBe("err 1\nerr 2\n");
})->with(['a stream' => STREAM_SOCK_STREAM, 'datagrams, as of syslog' => STREAM_SOCK_DGRAM]);

it('sends nothing through a listening socket that an extension left in the place of a closed stream', function (): void {
	// Xdebug 3.5 opens such a control socket when a request starts; nothing can be written to it
	$command = console_both('streams')['launcher'];
	$address = sys_get_temp_dir() . '/cacti-listen-' . getmypid();
	$socket  = stream_socket_server('unix://' . $address);
	$stdout  = console_file();

	try {
		$process = proc_open([PHP_BINARY, ...$command], [console_file(), $stdout, $socket], $pipes);

		expect(proc_close($process))->toBe(0)
			->and(console_read($stdout))->toBe("out 1\nout 2\n")
			->and(proc_close(proc_open([PHP_BINARY, $command[0], 'nope'], [console_file(), $stdout, $socket], $pipes)))->toBe(1)
			->and(@stream_socket_accept($socket, 0))->toBeFalse();
	} finally {
		unlink($address);
	}
});

it('writes its own messages nowhere else when its error stream is closed', function (string $closed): void {
	$root    = console_install('probe');
	$input   = console_file("input\n");
	$output  = console_file();
	$command = ['/bin/sh', '-c', 'exec "$@" ' . $closed, 'sh', PHP_BINARY, $root . '/bin/cacti', 'nope'];

	expect(proc_close(proc_open($command, [$input, $output, $output], $pipes)))->toBe(1)
		->and(console_read($input))->toBe("input\n")
		->and(console_read($output))->toBe('');
})->with(['2>&-', '1>&- 2>&-', '0>&- 2>&-', '0>&- 1>&- 2>&-']);

it('leaves alone what an extension opened in the place of a closed stream', function (string $closed): void {
	// ext-zmq and ext-grpc open such a descriptor when PHP starts; Python does it here without them
	$python = <<<'PYTHON'
		import os, sys
		event = os.eventfd(0, os.EFD_NONBLOCK)
		if os.fork() == 0:
		    for number in sys.argv[1]:
		        os.dup2(event, int(number))
		    os.execv(sys.argv[2], sys.argv[2:])
		status = os.waitstatus_to_exitcode(os.wait()[1])
		try:
		    os.eventfd_read(event)
		    sys.exit(99)
		except BlockingIOError:
		    sys.exit(status)
		PYTHON;

	if (!is_dir('/proc/self/fd') || exec('python3 -c "import os; print(hasattr(os, \'eventfd\'))" 2>/dev/null') !== 'True') {
		$this->markTestSkipped('/proc and Python 3.10 are needed to open such a descriptor.');
	}

	$result   = (string) tempnam(sys_get_temp_dir(), 'cacti-result-');
	$launcher = console_both('descriptors', [$result])['launcher'];
	$run      = static fn (string ...$words): int => proc_close(proc_open(['python3', '-c', $python, $closed, PHP_BINARY, ...$words], [console_file("input\n"), console_file(), console_file()], $pipes));

	try {
		expect($run(...$launcher))->toBe(0);

		$connected = explode("\n", (string) file_get_contents($result));

		foreach ([0, 1, 2] as $number) {
			expect($connected[$number] === '/dev/null')->toBe(str_contains($closed, (string) $number));
		}

		// 99 is for a message of bin/cacti itself that went into the descriptor
		expect($run($launcher[0], 'nope'))->toBe(1)
			->and($run($launcher[0], 'list'))->toBe(0);
	} finally {
		unlink($result);
	}
})->with(['0', '1', '2', '01', '02', '12', '012']);

it('keeps the script in the process group and session of its caller, for job control and Ctrl-C', function (): void {
	if (!function_exists('posix_getsid')) {
		$this->markTestSkipped('ext-posix is needed to read the process group.');
	}

	expect(console_php(console_both('group')['launcher'])->output)->toBe(posix_getpgrp() . ' ' . posix_getsid(0));
});

it('gives the script the environment it was given itself', function (): void {
	$given = ['PATH' => '/bin', 'CACTI_TEST_VALUE' => "a b\n\$c", 'TZ' => 'Asia/Tokyo'];

	// CoreFoundation adds its text encoding on macOS even to a clean environment.
	if (PHP_OS_FAMILY === 'Darwin' && getenv('__CF_USER_TEXT_ENCODING') !== false) {
		$given['__CF_USER_TEXT_ENCODING'] = getenv('__CF_USER_TEXT_ENCODING');
	}

	foreach (console_both('environment') as $command) {
		expect(json_decode(console_php($command, null, $given)->output, true))->toBe($given);
	}
});

it('gives the script the terminal itself', function (): void {
	$runs = (string) tempnam(sys_get_temp_dir(), 'cacti-terminal-');

	try {
		foreach (console_both('terminal', [$runs]) as $command) {
			file_put_contents($runs, '');
			$process = @proc_open([PHP_BINARY, ...$command], [['pty'], ['pty'], ['pty']], $pipes);

			if ($process === false) {
				$this->markTestSkipped('This PHP cannot open a pseudo-terminal.');
			}

			// the script prompts without a line end, and gets what is typed
			$prompt = (string) fread($pipes[1], 100);
			fwrite($pipes[0], "router-1\n");

			expect($prompt)->toBe('Name: ')
				->and(proc_close($process))->toBe(17)
				->and(file_get_contents($runs))->toBe('xrouter-1');
		}
	} finally {
		unlink($runs);
	}
});

it('leaves a redirected error stream redirected when the rest is a terminal', function (): void {
	$errors  = console_file();
	$process = @proc_open([PHP_BINARY, ...console_both('probe')['launcher']], [['pty'], ['pty'], $errors], $pipes);

	if ($process === false) {
		$this->markTestSkipped('This PHP cannot open a pseudo-terminal.');
	}

	expect(fread($pipes[1], 100))->toBe('[]')
		->and(proc_close($process))->toBe(23)
		->and(console_read($errors))->toBe('probe-error');
});

it('passes a signal on to the script and reports how it ended', function (int $signal): void {
	console_needs_signals();
	$run = console_php(console_both('signal_parent', [(string) $signal])['launcher']);

	expect($run->status)->toBe(128 + $signal)
		->and($run->output)->toBe("ready\n")
		->and($run->errors)->toBe('');
})->with(['SIGTERM' => 15, 'SIGINT' => 2, 'SIGHUP' => 1]);

it('reports a killed script as a shell does', function (): void {
	console_needs_signals();

	expect(console_php(console_both('killself')['launcher'])->status)->toBe(128 + 9);
});

it('ends a script whose reader has gone as if it had been run directly', function (string $displayErrors): void {
	$log     = (string) tempnam(sys_get_temp_dir(), 'cacti-reader-');
	$results = [];

	try {
		foreach (console_both('reader_gone', [$log]) as $command) {
			file_put_contents($log, '');
			$process = proc_open([PHP_BINARY, '-d', 'display_errors=' . $displayErrors, '-d', 'log_errors=1', '-d', 'error_log=', ...$command], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
			fgets($pipes[1]);
			fclose($pipes[1]);
			fwrite($pipes[0], "go\n");
			fclose($pipes[0]);
			$results[] = [(string) stream_get_contents($pipes[2]), proc_close($process), file_get_contents($log)];
		}
	} finally {
		unlink($log);
	}

	expect($results[0])->toBe(['', 255, "cleanup\n"])
		->and($results[1])->toBe($results[0]);
})->with(['shown errors' => '1', 'hidden errors' => '0', 'errors on stderr' => 'stderr']);

it('ends a built-in command without a message when its reader has gone', function (string $displayErrors): void {
	$root    = console_install('probe');
	$process = proc_open([PHP_BINARY, '-d', 'display_errors=' . $displayErrors, '-d', 'log_errors=1', '-d', 'error_log=', $root . '/bin/cacti', 'list'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
	fclose($pipes[1]);

	expect(stream_get_contents($pipes[2]))->toBe('')
		->and(proc_close($process))->toBe(0);
})->with(['shown errors' => '1', 'hidden errors' => '0', 'errors on stderr' => 'stderr']);

it('ends with the script even when something the script started still has the output open', function (): void {
	$process = proc_open([PHP_BINARY, ...console_both('late_child')['launcher']], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
	$started = microtime(true);

	expect(fgets($pipes[1]))->toBe("done\n")
		->and(proc_close($process))->toBe(6)
		->and(microtime(true) - $started)->toBeLessThan(2.5);
});

it('names the function that php.ini disables', function (string $function): void {
	$run = console_php(['-d', 'disable_functions=' . $function, ...console_both('probe')['launcher']]);

	expect($run->status)->toBe(1)
		->and($run->output)->toBe('')
		->and($run->errors)->toBe('ERROR: Unable to start ' . PHP_BINARY . ': PHP has no ' . $function . "(). Check disable_functions in php.ini.\n");
})->with(['proc_open', 'proc_get_status', 'proc_terminate', 'proc_close']);

it('runs a script without signal handling when part of ext-pcntl is disabled', function (string $functions): void {
	$run = console_php(['-d', 'disable_functions=' . $functions, ...console_both('probe')['launcher']]);

	expect([$run->status, $run->output, $run->errors])->toBe([23, '[]', 'probe-error']);
})->with(['pcntl_signal', 'pcntl_async_signals', 'pcntl_signal_get_handler', 'pcntl_signal,pcntl_async_signals,pcntl_signal_get_handler']);
