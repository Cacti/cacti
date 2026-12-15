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

use Cacti\Console\Command\Command;
use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\Console;
use Cacti\Console\Signal\PcntlSignalTrap;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Testing\ConsoleTester;

mutates(PcntlSignalTrap::class);

beforeEach(function (): void {
	if (!function_exists('posix_kill')) {
		$this->markTestSkipped('ext-pcntl and ext-posix are needed to send signals.');
	}
});

describe('the pcntl trap', function (): void {
	it('is available where ext-pcntl is loaded', function (): void {
		expect(PcntlSignalTrap::whenAvailable())->toBeInstanceOf(PcntlSignalTrap::class);
	});

	it('delivers caught signals as they arrive, then restores the old handlers and delivery mode', function (): void {
		$previous = static function (int $signal): void {
		};
		pcntl_signal(SIGUSR1, $previous);
		pcntl_signal(SIGUSR2, SIG_DFL);
		$wasAsync = pcntl_async_signals(false);
		$heard    = [];
		$trap     = new PcntlSignalTrap();

		try {
			$trap->catch([SIGUSR1, SIGUSR2], static function (int $signal) use (&$heard): void {
				$heard[] = $signal;
			});
			$asyncWhileCaught = pcntl_async_signals();
			posix_kill(getmypid(), SIGUSR1);
			posix_kill(getmypid(), SIGUSR2);
			$trap->release();

			expect($heard)->toBe([SIGUSR1, SIGUSR2])
				->and($asyncWhileCaught)->toBeTrue()
				->and(pcntl_signal_get_handler(SIGUSR1))->toBe($previous)
				->and(pcntl_signal_get_handler(SIGUSR2))->toBe(SIG_DFL)
				->and(pcntl_async_signals())->toBeFalse();
		} finally {
			pcntl_signal(SIGUSR1, SIG_DFL);
			pcntl_async_signals($wasAsync);
		}
	});

	it('restores the handler and delivery mode from before the first catch, and does nothing when nothing is caught', function (): void {
		pcntl_signal(SIGUSR1, SIG_IGN);
		$trap = new PcntlSignalTrap();

		try {
			$wasAsync = pcntl_async_signals(false);
			$trap->catch([SIGUSR1], static function (int $signal): void {
			});
			$trap->catch([SIGUSR1], static function (int $signal): void {
			});
			$trap->release();
			$restored      = pcntl_signal_get_handler(SIGUSR1);
			$asyncRestored = pcntl_async_signals();
			pcntl_signal(SIGUSR1, SIG_DFL);
			pcntl_async_signals(true);
			$trap->release();

			expect($restored)->toBe(SIG_IGN)
				->and($asyncRestored)->toBeFalse()
				->and(pcntl_signal_get_handler(SIGUSR1))->toBe(SIG_DFL)
				->and(pcntl_async_signals())->toBeTrue();
			pcntl_async_signals($wasAsync);
		} finally {
			pcntl_signal(SIGUSR1, SIG_DFL);
		}
	});

	it('stops a command through the application and puts the old handler back', function (): void {
		$command = new class() implements Command {
			public function spec(): CommandSpec {
				return new CommandSpec('wait', 'Wait.', stopOn: [SIGUSR1]);
			}

			public function handle(Invocation $in, Console $out): int {
				posix_kill(getmypid(), SIGUSR1);
				$out->line('not reached');

				return 0;
			}
		};
		pcntl_signal(SIGUSR1, SIG_IGN);

		try {
			$run = ConsoleTester::of($command, PcntlSignalTrap::whenAvailable())->run(['wait']);

			expect($run->status)->toBe(128 + SIGUSR1)
				->and($run->output)->toBe('')
				->and(pcntl_signal_get_handler(SIGUSR1))->toBe(SIG_IGN);
		} finally {
			pcntl_signal(SIGUSR1, SIG_DFL);
		}
	});
});
