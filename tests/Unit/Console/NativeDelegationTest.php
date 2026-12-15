<?php

declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

use Cacti\Console\Application;
use Cacti\Console\Command\ScriptBackedCommand;
use Cacti\Console\Signal\PcntlSignalTrap;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Setting;
use Cacti\Console\Spec\RepeatableSetting;
use Cacti\Console\Spec\Positional;
use Cacti\Console\Spec\PositionalList;
use Cacti\Console\Testing\ConsoleTester;

it('forwards only supplied options, preserving repeated and positional values', function (): void {
	$probe = new class (dirname(__DIR__, 2) . '/fixtures/Console') extends ScriptBackedCommand {
		public function spec(): CommandSpec {
			return self::commandSpec('probe:run', 'Report arguments', 'probe', [
				new Flag('check'), new Setting('limit', default: '10'), new RepeatableSetting('item'),
				new Positional('source'), new PositionalList('destinations')
			]);
		}
	};
	$tester = ConsoleTester::of($probe);
	$run    = $tester->run(['probe:run', '--item=one', '--check', '--item=two words', 'input', 'a', 'b']);
	expect($run->status)->toBe(23)->and($run->errors)->toBe('probe-error')
		->and(json_decode($run->output, true))->toBe(['--check', '--item=one', '--item=two words', 'input', 'a', 'b']);
});

it('passes a termination signal on to the script it runs', function (int $signal): void {
	if (!function_exists('posix_kill')) {
		$this->markTestSkipped('ext-posix is needed to send signals.');
	}

	$application = new Application('Cacti', '1', PcntlSignalTrap::whenAvailable());
	$application->add(new class (dirname(__DIR__, 2) . '/fixtures/Console') extends ScriptBackedCommand {
		public function spec(): CommandSpec {
			return self::commandSpec('signal_parent:run', 'Signal the console.', 'signal_parent', [new Positional('signal')]);
		}
	});
	// until the console traps it, the signal the script sends must not end the test run
	pcntl_signal($signal, SIG_IGN);
	$started = microtime(true);

	try {
		$run = (new ConsoleTester($application))->run(['signal_parent:run', (string) $signal]);
	} finally {
		pcntl_signal($signal, SIG_DFL);
	}

	// the script signals the console and then sleeps five seconds: it ends early only if the signal comes back
	expect($run->status)->toBe(128 + $signal)
		->and($run->output)->toBe("ready\n")
		->and(microtime(true) - $started)->toBeLessThan(4.0);
})->with([SIGTERM, SIGINT, SIGHUP]);
