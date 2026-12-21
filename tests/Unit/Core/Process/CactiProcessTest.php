<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Every test starts a real command. Each runs twice: with pipes, and with the
 * temporary files that replace them on Windows.
 */

require_once dirname(__DIR__, 4) . '/lib/CactiProcess.php';
require_once dirname(__DIR__, 3) . '/Fixtures/Core/CactiProcessStartFailurePaths.php';

/** A PHP child, which starts the same way on every platform. */
function cacti_process_php(string $code, string ...$arguments) : array {
	return [PHP_BINARY, '-n', '-r', $code, '--', ...$arguments];
}

afterEach(function () : void {
	(new ReflectionProperty(CactiProcess::class, 'use_files'))->setValue(null, PHP_OS_FAMILY === 'Windows');
	$GLOBALS['cacti_process_start_probe'] = [];
	putenv('CACTI_PROCESS_TEST');
});

test('does not start when proc_open is unavailable', function () : void {
	expect(\Cacti\Test\ProcessStartProbe\cacti_process_start_attempt('proc_open'))->toBe([null, [], []]);
});

test('does not start when an output file cannot be created', function () : void {
	expect(\Cacti\Test\ProcessStartProbe\cacti_process_start_attempt('tempnam'))->toBe([null, [], []]);
});

test('does not start when an output file cannot be opened', function () : void {
	[$result, $pipes, $files] = \Cacti\Test\ProcessStartProbe\cacti_process_start_attempt('fopen');

	expect($result)->toBeNull()
		->and($pipes)->toBe([])
		->and(count($files))->toBe(1)
		->and(basename($files[0]))->toStartWith('cacti-process-start-probe-');
});

foreach (['pipes' => false, 'files' => true] as $streams => $use_files) {
	describe("a command run with $streams", function () use ($use_files) : void {
		beforeEach(function () use ($use_files) : void {
			(new ReflectionProperty(CactiProcess::class, 'use_files'))->setValue(null, $use_files);
		});

		test('gets its arguments as they are and returns both streams', function () : void {
			$argument = '$(uname);`whoami`;${HOME};*;| "\' %PATH% ' . "\xD0\xBF\xF0\x9F\x9A\x80";
			$result   = CactiProcess::run(cacti_process_php('echo $argv[1]; fwrite(STDERR, "warning");', $argument));

			expect($result)->toEqual(new CactiProcessResult(null, 0, $argument, 'warning'));
		});

		test('that fails keeps its status and output', function () : void {
			$result = CactiProcess::run(cacti_process_php('echo "partial"; exit(7);'));

			expect($result)->toEqual(new CactiProcessResult('failed', 7, 'partial'));
		});

		test('that cannot start is told apart from one that fails', function (array $command) : void {
			$result = CactiProcess::run($command);

			expect($result->error)->toBe('not_started')->and($result->exit_code)->toBe(127);
		})->with(['not found' => [['/nonexistent/cacti']], 'empty' => [[]], 'NUL byte' => [[PHP_BINARY, "a\0b"]]]);

		test('is stopped at the time limit, and what it wrote is kept', function (string $code) : void {
			$started = hrtime(true);
			$result  = CactiProcess::run(cacti_process_php($code), timeout: 0.3, output_limit: 5);

			expect($result->error)->toBe('timed_out')
				->and($result->exit_code)->toBe(124)
				->and($result->output)->toBe('hello')
				->and((hrtime(true) - $started) / 1e9)->toBeLessThan(5.0);
		})->with([
			'silent'              => ['echo "hello"; sleep(20);'],
			'never stops writing' => ['while (true) { echo "hello"; }'],
		]);

		test('that ignores the first signal is stopped by the second', function () : void {
			$result = CactiProcess::run(['/bin/sh', '-c', 'trap "" TERM; while :; do sleep 0.1; done'], timeout: 0.2);

			expect($result->error)->toBe('timed_out');
		})->skipOnWindows();

		test('that never stops writing is still stopped at the time limit', function () : void {
			$result = CactiProcess::run(cacti_process_php('while (true) { echo str_repeat("x", 65536); }'), timeout: 0.5, output_limit: 10);

			expect($result)->toEqual(new CactiProcessResult('timed_out', 124, 'xxxxxxxxxx'));
		});

		test('keeps the end of its output, across reads and with merged streams', function (bool $merge) : void {
			$code   = 'echo str_repeat("a", 200000); fwrite(STDERR, "12"); usleep(200000); echo "345";';
			$result = CactiProcess::run(cacti_process_php($code), merge_errors: $merge, output_limit: 6);

			expect([$result->output, $result->errors])->toBe($merge ? ['a12345', ''] : ['aaa345', '12']);
		})->with(['separate' => [false], 'merged' => [true]]);

		test('that a shell could not find was not started', function () : void {
			$result = CactiProcess::run(['/bin/sh', '-c', 'cacti_no_such_command']);

			expect([$result->error, $result->exit_code])->toBe(['not_started', 127]);
		})->skipOnWindows();

		test('ended by a signal has failed', function () : void {
			$result = CactiProcess::run(['/bin/sh', '-c', 'kill -9 $$']);

			expect([$result->error, $result->exit_code])->toBe(['failed', 137]);
		})->skipOnWindows();

		test('is not held up by full streams', function () : void {
			$code   = '$in = stream_get_contents(STDIN); fwrite(STDERR, $in); echo $in;';
			$input  = str_repeat('0123456789', 50000);
			$result = CactiProcess::run(cacti_process_php($code), input: $input);

			expect($result->output === $input)->toBeTrue()->and($result->errors === $input)->toBeTrue();
		});

		test('may ignore its input', function () : void {
			expect(CactiProcess::run(cacti_process_php('exit(0);'), input: str_repeat('x', 500000))->error)->toBeNull();
		});

		test('is done when it ends, whatever it leaves in the background', function () : void {
			$started = hrtime(true);

			expect(CactiProcess::run(['/bin/sh', '-c', 'sleep 5 & echo done'])->output)->toBe("done\n")
				->and((hrtime(true) - $started) / 1e9)->toBeLessThan(4.0);
		})->skipOnWindows();

		test('can have its streams merged in the order written', function () : void {
			$result = CactiProcess::run(cacti_process_php('echo "1"; fwrite(STDERR, "2"); echo "3";'), merge_errors: true);

			expect($result)->toEqual(new CactiProcessResult(null, 0, '123'));
		});

		test('runs in the directory asked for', function () : void {
			expect(CactiProcess::run(cacti_process_php('echo getcwd();'), cwd: __DIR__)->output)->toBe(__DIR__);
		});

		test('sees only the environment it is given', function () : void {
			putenv('CACTI_PROCESS_TEST=secret');

			$command = cacti_process_php('echo json_encode([getenv("CACTI_PROCESS_TEST"), getenv("PATH")]);');

			expect(CactiProcess::run($command)->output)->toBe(json_encode([false, getenv('PATH')]))
				->and(CactiProcess::run($command, ['CACTI_PROCESS_TEST'])->output)->toBe(json_encode(['secret', getenv('PATH')]))
				->and(CactiProcess::run($command, ['CACTI_PROCESS_TEST' => 'given', 'PATH' => '/x', 'NOT_SET_HERE'])->output)->toBe(json_encode(['given', '/x']));
		});

		test('leaves no temporary file behind', function () use ($use_files) : void {
			// Parallel workers write to the shared directory, so a child with its own one runs the command.
			$private = sys_get_temp_dir() . '/process-test-' . bin2hex(random_bytes(8));
			mkdir($private, 0700);

			$code = 'require ' . var_export(dirname(__DIR__, 4) . '/lib/CactiProcess.php', true) . ';
				(new ReflectionProperty(CactiProcess::class, "use_files"))->setValue(null, ' . var_export($use_files, true) . ');
				$result = CactiProcess::run([PHP_BINARY, "-n", "-r", "echo count(glob(\$argv[1] . \'/*\'));", sys_get_temp_dir()]);
				echo json_encode([sys_get_temp_dir(), $result->output, array_diff(scandir(sys_get_temp_dir()), [".", ".."])]);';

			try {
				exec(escapeshellarg(PHP_BINARY) . ' -d sys_temp_dir=' . escapeshellarg($private) . ' -r ' . escapeshellarg($code) . ' 2>&1', $output);
			} finally {
				array_map(unlink(...), glob($private . '/*') ?: []);
				rmdir($private);
			}

			// the command saw one file for each stream when files are used, and none are left
			expect(json_decode(implode("\n", $output), true))->toBe([$private, $use_files ? '2' : '0', []], implode("\n", $output));
		});
	});
}

test('a limit of zero or less is a mistake in the caller', function (array $limits) : void {
	expect(fn () => CactiProcess::run(['true'], ...$limits))->toThrow(InvalidArgumentException::class);
})->with([[['timeout' => 0.0]], [['timeout' => -1.0]], [['output_limit' => 0]]]);

test('a command can run without a time limit', function () : void {
	expect(CactiProcess::run(cacti_process_php('echo 1;'), timeout: null)->output)->toBe('1');
});

test('the lines are those exec() returns', function (string $output, array $lines) : void {
	expect((new CactiProcessResult(null, 0, $output))->lines())->toBe($lines);
})->with([
	'nothing'           => ['', []],
	'a blank line'      => ["\n", ['']],
	'trailing spaces'   => ["a  \r\n\nb\n", ['a', '', 'b']],
	'no final line end' => ["a\nb", ['a', 'b']],
]);
