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

use Cacti\Console\Application;
use Cacti\Console\Command\CapturedScriptCommand;
use Cacti\Console\Signal\PcntlSignalTrap;
use Cacti\Console\Testing\ConsoleTester;

function behaviour_legacy_tester(): ConsoleTester {
	$root        = dirname(__DIR__, 2) . '/fixtures/Console';
	$application = new Application('Cacti', '1.3', PcntlSignalTrap::whenAvailable());
	$application->add(new CapturedScriptCommand('probe:run', 'probe', $root));
	$application->add(new CapturedScriptCommand('signal_parent:run', 'signal_parent', $root));

	return new ConsoleTester($application);
}

it('hands a script every word but the command name, in order', function (): void {
	// Given a legacy script registered as probe:run
	// When bin/cacti is given its own-looking options around the name
	$run = behaviour_legacy_tester()->run(['--help', 'probe:run', '-q', '--version', '--color=never']);

	// Then the script receives them all and bin/cacti acts on none
	expect($run->output)->toBe('["--help","-q","--version","--color=never"]')
		->and($run->errors)->toBe('probe-error')
		->and($run->status)->toBe(23);
});

it('runs a script by its file name too', function (): void {
	// Given the same script
	// When it is named as probe, the basename under cli/
	$run = behaviour_legacy_tester()->run(['probe', 'x']);

	// Then it runs as before
	expect($run->output)->toBe('["x"]');
});

it('passes a termination signal on to the script', function (): void {
	if (!function_exists('posix_kill')) {
		$this->markTestSkipped('ext-posix is needed to send signals.');
	}

	// Given a script that signals bin/cacti while it runs
	pcntl_signal(SIGTERM, SIG_IGN);

	try {
		// When bin/cacti receives SIGTERM
		$run = behaviour_legacy_tester()->run(['signal_parent:run', (string) SIGTERM]);
	} finally {
		pcntl_signal(SIGTERM, SIG_DFL);
	}

	// Then the script is stopped by it and bin/cacti exits as a shell reports SIGTERM
	expect($run->status)->toBe(128 + SIGTERM);
});
