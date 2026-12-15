<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

/*
 * CapturedScriptCommand runs real PHP children from tests/fixtures/Console/cli.
 * The test that hands over the terminal needs one: CI runs this suite under
 * script(1) for a pseudo-terminal, and without one the test is skipped.
 */

use Cacti\Console\Application;
use Cacti\Console\Command\CapturedScriptCommand;
use Cacti\Console\Exception\SpecError;
use Cacti\Console\Output\Console;
use Cacti\Console\Output\Stream;
use Cacti\Console\Signal\PcntlSignalTrap;
use Cacti\Console\Testing\ConsoleTester;

require_once dirname(__DIR__, 2) . '/Helpers/ConsoleRun.php';

mutates(CapturedScriptCommand::class);

function console_fixture_root(): string {
	return dirname(__DIR__, 2) . '/fixtures/Console';
}

function console_legacy_tester(string $script = 'probe'): ConsoleTester {
	$application = new Application('Cacti', '1', PcntlSignalTrap::whenAvailable());
	$application->add(new CapturedScriptCommand($script . ':run', $script, console_fixture_root()));

	return new ConsoleTester($application);
}

it('describes itself by its name, its script and the script\'s own help', function (): void {
	$command = new CapturedScriptCommand('device:add', 'add_device', '/opt/cacti');

	expect($command->name())->toBe('device:add')
		->and($command->aliases())->toBe(['add_device'])
		->and($command->summary())->toBe('Runs the legacy cli/add_device.php command.')
		->and($command->help())->toBe([
			'Runs the legacy cli/add_device.php command.',
			'This compatibility command forwards arguments, input, output, and the exit status to cli/add_device.php.',
			'It also runs as add_device.',
			'Its options are those of the script: run it with --help to see them.',
		]);
});

it('checks its command name', function (): void {
	expect(fn () => new CapturedScriptCommand('Device add', 'add_device', '/opt/cacti'))->toThrow(SpecError::class);
});

it('forwards the words, output streams and exit status of the script unchanged', function (): void {
	$run = console_legacy_tester()->run(['probe:run', '--arbitrary=value', '-x', 'plain', '', ' a b ', "x\ny", "\e[31m"]);

	expect($run->status)->toBe(23)
		->and($run->output)->toBe(json_encode(['--arbitrary=value', '-x', 'plain', '', ' a b ', "x\ny", "\e[31m"]))
		->and($run->errors)->toBe('probe-error');
});

it('hands over every word but the command name, wherever the name stands', function (array $words, array $received): void {
	expect(console_legacy_tester()->run($words)->output)->toBe(json_encode($received));
})->with([
	'options before'   => [['-q', 'probe:run', '-q', '--version'], ['-q', '-q', '--version']],
	'help before'      => [['--help', 'probe'], ['--help']],
	'by script name'   => [['probe', '--ansi', '-n', '-vvv'], ['--ansi', '-n', '-vvv']],
	'abbreviated'      => [['probe:r', '--x=1'], ['--x=1']],
	'separator'        => [['probe:run', '--', '-h'], ['--', '-h']],
	'name twice'       => [['probe:run', 'probe:run'], ['probe:run']],
	'after separator'  => [['-v', '--', 'probe', '-V'], ['-v', '--', '-V']],
	'own --help'       => [['probe:run', '--help'], ['--help']],
]);

it('gives the script the console\'s input, and nothing when the console has none', function (): void {
	$command = new CapturedScriptCommand('echo_input:run', 'echo_input', console_fixture_root());
	$typed   = Stream::memory();
	$empty   = Stream::memory();

	$command->dispatch([], new Console($typed, Stream::memory(), Stream::memory("first line\nsecond line\n")));
	$command->dispatch([], new Console($empty, Stream::memory()));

	expect($typed->contents())->toBe("first line\nsecond line\n")
		->and($empty->contents())->toBe('');
});

it('runs the script in the caller\'s directory', function (): void {
	$cwd = getcwd();
	chdir(sys_get_temp_dir());

	try {
		$run = console_legacy_tester('pwd')->run(['pwd:run']);
	} finally {
		chdir((string) $cwd);
	}

	expect($run->output)->toBe(realpath(sys_get_temp_dir()));
});

it('relays a large output as it arrives', function (): void {
	$run = console_legacy_tester('bulk')->run(['bulk:run', '5000']);

	expect(strlen($run->output))->toBe(5000 * 100)
		->and($run->status)->toBe(0);
});

it('reports a script killed by a signal as 128 plus the signal number', function (): void {
	expect(console_legacy_tester('capture_killself')->run(['capture_killself:run'])->status)->toBe(128 + SIGKILL);
});

it('forwards a termination signal to the script and reports how it ended', function (int $signal): void {
	if (!function_exists('posix_kill')) {
		$this->markTestSkipped('ext-posix is needed to send signals.');
	}

	pcntl_signal($signal, SIG_IGN);

	try {
		$run = console_legacy_tester('signal_parent')->run(['signal_parent:run', (string) $signal]);

		expect($run->status)->toBe(128 + $signal)
			->and($run->output)->toBe("ready\n")
			->and(pcntl_signal_get_handler($signal))->toBe(SIG_IGN);
	} finally {
		pcntl_signal($signal, SIG_DFL);
	}
})->with([SIGTERM, SIGINT, SIGHUP]);

it('absorbs a signal that comes after the script has ended', function (): void {
	$command = new CapturedScriptCommand('silent:run', 'silent', console_fixture_root());
	$console = new Console(Stream::memory(), Stream::memory());
	$status  = $command->dispatch(['9'], $console);

	$command->forward(SIGTERM);

	// a late signal neither throws nor carries over to the next run
	expect($status)->toBe(9)
		->and($command->dispatch(['4'], $console))->toBe(4);
});

it('does not start the script when a signal came before it, and runs the next one normally', function (): void {
	$command = new CapturedScriptCommand('terminal:run', 'capture_terminal', console_fixture_root());
	$runs    = (string) tempnam(sys_get_temp_dir(), 'cacti-terminal-');
	$console = new Console(Stream::memory(), Stream::memory());

	try {
		$command->forward(SIGTERM);
		$stopped = $command->dispatch([$runs], $console);
		$ranOnce = file_get_contents($runs);
		$next    = $command->dispatch([$runs], $console);

		// the first never started the script; the signal does not carry over to the next
		expect($stopped)->toBe(128 + SIGTERM)
			->and($ranOnce)->toBe('')
			->and($next)->toBe(18)
			->and(file_get_contents($runs))->toBe('x');
	} finally {
		unlink($runs);
	}
});

it('passes on a signal that came while the script was starting, once it has started', function (): void {
	$command = null;
	$fired   = false;
	$command = new CapturedScriptCommand('silent:run', 'silent', console_fixture_root(), afterStart: static function () use (&$command, &$fired): void {
		if (!$fired) {
			// the moment between start() returning and bin/cacti knowing the child
			$fired = true;
			$command->forward(SIGTERM);
		}
	});
	$console = new Console(Stream::memory(), Stream::memory());
	$started = microtime(true);

	// the script would wait five seconds; the passed-on signal ends it at once
	expect($command->dispatch(['0', '5000'], $console))->toBe(128 + SIGTERM)
		->and(microtime(true) - $started)->toBeLessThan(4.0)
		// and the signal is not kept to stop the next run
		->and($command->dispatch(['5'], $console))->toBe(5);
});

it('relays the output when stdout is not a terminal, even if stdin is', function (): void {
	$command = new CapturedScriptCommand('probe:run', 'probe', console_fixture_root());
	$out     = Stream::memory();
	$err     = Stream::memory(terminal: true);

	expect($command->dispatch(['a'], new Console($out, $err, Stream::memory(terminal: true))))->toBe(23)
		->and($out->contents())->toBe('["a"]')
		->and($err->contents())->toBe('probe-error');
});

it('relays the output when bin/cacti has no terminal to hand over, whatever the console says', function (): void {
	if (stream_isatty(STDOUT)) {
		$this->markTestSkipped('This process has a terminal.');
	}

	$command = new CapturedScriptCommand('probe:run', 'probe', console_fixture_root());
	$out     = Stream::memory(terminal: true);

	expect($command->dispatch([], new Console($out, Stream::memory(terminal: true), Stream::memory(terminal: true))))->toBe(23)
		->and($out->contents())->toBe('[]');
});

it('hands the terminal to the script when bin/cacti owns one', function (): void {
	if (!stream_isatty(STDIN) || !stream_isatty(STDOUT) || !stream_isatty(STDERR) || !is_writable('/dev/tty')) {
		$this->markTestSkipped('Needs a terminal on stdin, stdout and stderr; CI runs this suite under script(1).');
	}

	$command = new CapturedScriptCommand('terminal:run', 'capture_terminal', console_fixture_root());
	$runs    = (string) tempnam(sys_get_temp_dir(), 'cacti-terminal-');
	$out     = Stream::memory(terminal: true);

	try {
		$status = $command->dispatch([$runs], new Console($out, Stream::memory(terminal: true), Stream::memory(terminal: true)));

		// the script ran once, wrote to the terminal itself, and nothing passed through the console
		expect($status)->toBe(17)
			->and(file_get_contents($runs))->toBe('x')
			->and($out->contents())->toBe('');
	} finally {
		unlink($runs);
	}
});

it('passes file descriptors and early signals directly to legacy scripts', function (): void {
	$command = new CapturedScriptCommand('probe:run', 'probe', console_fixture_root());
	$input   = tmpfile();
	$output  = tmpfile();
	$errors  = tmpfile();
	$console = new Console(new Stream($output), new Stream($errors), new Stream($input));

	expect($console->descriptors())->toBe([$input, $output, $errors])
		->and((new Console(new Stream($output), new Stream($errors)))->descriptors())->toBeNull()
		->and((new Console(new Stream($output), Stream::memory(), new Stream($input)))->descriptors())->toBeNull();

	$command->forward(15);
	expect($command->dispatch(['early'], $console))->toBe(143)
		->and(stream_get_contents($output, -1, 0))->toBe('');

	$reading = new CapturedScriptCommand('echo_input:run', 'echo_input', console_fixture_root());
	fwrite($input, 'from the caller');
	rewind($input);

	expect($reading->dispatch([], $console))->toBe(0);
	rewind($output);
	expect(stream_get_contents($output))->toBe('from the caller')
		->and(stream_get_contents($errors, -1, 0))->toBe('');
});

it('relays a signal while handing real descriptors to a script', function (): void {
	$command = new CapturedScriptCommand('silent:run', 'silent', console_fixture_root());
	$before  = microtime(true);
	stream_wrapper_register('cacti-launch', ConsoleSignallingStream::class);

	try {
		ConsoleSignallingStream::$onStart = static fn () => $command->forward(15);
		$input                            = fopen('cacti-launch://', 'r');
		$console                          = new Console(new Stream(tmpfile()), new Stream(tmpfile()), new Stream($input));

		expect($command->dispatch(['0', '5000'], $console))->toBe(143)
			->and(microtime(true) - $before)->toBeLessThan(4.0);

		// A signal already sent to the first child must not cancel the next invocation.
		expect($command->dispatch(['7'], new Console(Stream::memory(), Stream::memory())))->toBe(7);
	} finally {
		stream_wrapper_unregister('cacti-launch');
	}
});
