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

// LegacyScriptCommand runs real PHP children from tests/fixtures/Console/cli.

use Cacti\Console\Application;
use Cacti\Console\Command\LegacyScriptCommand;
use Cacti\Console\Exception\SpecError;
use Cacti\Console\Signal\PcntlSignalTrap;

require_once dirname(__DIR__, 2) . '/Helpers/ConsoleRun.php';

mutates(LegacyScriptCommand::class);

function console_fixture_root(): string {
	return dirname(__DIR__, 2) . '/fixtures/Console';
}

/**
 * An input stream that calls $onStart when a child is given it.
 */
final class ConsoleSignallingStream {
	public static ?\Closure $onStart = null;

	/** @var resource|null */
	public mixed $context = null;

	/** @var resource */
	private mixed $file;

	public function stream_open(): bool {
		$this->file = console_file();

		return true;
	}

	/**
	 * @return resource
	 */
	public function stream_cast(): mixed {
		(self::$onStart)();

		return $this->file;
	}
}

/**
 * @param list<string> $words
 */
function console_run_script(string $script, array $words): ConsoleRun {
	$application = new Application('Cacti', '1', PcntlSignalTrap::whenAvailable());
	$application->add(new LegacyScriptCommand($script . ':run', $script, console_fixture_root()));

	return console_run($application, $words);
}

it('describes itself by its name, its script and the script\'s own help', function (): void {
	$command = new LegacyScriptCommand('device:add', 'add_device', '/opt/cacti');

	expect($command->name())->toBe('device:add')
		->and($command->aliases())->toBe(['add_device'])
		->and($command->summary())->toBe('Runs the legacy cli/add_device.php command.')
		->and($command->help())->toBe([
			'This compatibility command forwards arguments, input, output, and the exit status to cli/add_device.php.',
			'It also runs as add_device.',
			'Its options are those of the script: run it with --help to see them.',
		]);
});

it('checks its command name', function (): void {
	expect(fn () => new LegacyScriptCommand('Device add', 'add_device', '/opt/cacti'))->toThrow(SpecError::class);
});

it('forwards the words, output streams and exit status of the script unchanged', function (): void {
	$run = console_run_script('probe', ['probe:run', '--arbitrary=value', '-x', 'plain', '', ' a b ', "x\ny", "\e[31m"]);

	expect($run->status)->toBe(23)
		->and($run->output)->toBe(json_encode(['--arbitrary=value', '-x', 'plain', '', ' a b ', "x\ny", "\e[31m"]))
		->and($run->errors)->toBe('probe-error');
});

it('hands over every word but the command name, wherever the name stands', function (array $words, array $received): void {
	expect(console_run_script('probe', $words)->output)->toBe(json_encode($received));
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

it('runs the script in the caller\'s directory', function (): void {
	$cwd = getcwd();
	chdir(sys_get_temp_dir());

	try {
		$run = console_run_script('pwd', ['pwd:run']);
	} finally {
		chdir((string) $cwd);
	}

	expect($run->output)->toBe(realpath(sys_get_temp_dir()));
});

it('reports a script killed by a signal as 128 plus the signal number', function (): void {
	if (!function_exists('posix_kill')) {
		$this->markTestSkipped('ext-posix is needed to send signals.');
	}

	expect(console_run_script('killself', ['killself:run'])->status)->toBe(128 + 9);
});

it('forwards a termination signal to the script and reports how it ended', function (int $signal): void {
	if (!function_exists('posix_kill') || !function_exists('pcntl_signal')) {
		$this->markTestSkipped('ext-pcntl and ext-posix are needed to send signals.');
	}

	pcntl_signal($signal, SIG_IGN);

	try {
		$run = console_run_script('signal_parent', ['signal_parent:run', (string) $signal]);

		expect($run->status)->toBe(128 + $signal)
			->and($run->output)->toBe("ready\n")
			->and(pcntl_signal_get_handler($signal))->toBe(SIG_IGN);
	} finally {
		pcntl_signal($signal, SIG_DFL);
	}
})->with(['SIGTERM' => 15, 'SIGINT' => 2, 'SIGHUP' => 1]);

it('absorbs a signal that comes after the script has ended', function (): void {
	$command = new LegacyScriptCommand('silent:run', 'silent', console_fixture_root());
	$streams = [console_file(), console_file(), console_file()];
	$status  = $command->dispatch(['9'], ...$streams);

	$command->forward(15);

	// a late signal neither throws nor carries over to the next run
	expect($status)->toBe(9)
		->and($command->dispatch(['4'], ...$streams))->toBe(4);
});

it('does not start the script when a signal came before it, and runs the next one normally', function (): void {
	$command = new LegacyScriptCommand('terminal:run', 'terminal', console_fixture_root());
	$runs    = (string) tempnam(sys_get_temp_dir(), 'cacti-terminal-');
	$streams = [console_file(), console_file(), console_file()];

	try {
		$command->forward(15);
		$stopped = $command->dispatch([$runs], ...$streams);
		$ranOnce = file_get_contents($runs);
		$next    = $command->dispatch([$runs], ...$streams);

		// the first never started the script; the signal does not carry over to the next
		expect($stopped)->toBe(128 + 15)
			->and($ranOnce)->toBe('')
			->and($next)->toBe(18)
			->and(file_get_contents($runs))->toBe('x');
	} finally {
		unlink($runs);
	}
});

it('passes on a signal that came while the script was starting, once it has started', function (): void {
	$command = new LegacyScriptCommand('silent:run', 'silent', console_fixture_root());
	$started = microtime(true);

	// PHP asks for the file behind this stream while it starts the script
	stream_wrapper_register('cacti-test', ConsoleSignallingStream::class);

	try {
		ConsoleSignallingStream::$onStart = static fn () => $command->forward(15);
		$status                           = $command->dispatch(['0', '5000'], fopen('cacti-test://', 'r'), console_file(), console_file());
	} finally {
		stream_wrapper_unregister('cacti-test');
	}

	// the script would wait five seconds; the passed-on signal ends it at once
	expect($status)->toBe(128 + 15)
		->and(microtime(true) - $started)->toBeLessThan(4.0)
		// and the signal is not kept to stop the next run
		->and($command->dispatch(['5'], console_file(), console_file(), console_file()))->toBe(5);
});
