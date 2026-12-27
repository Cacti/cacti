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
 * The defects an earlier review found in the console, each pinned by the
 * behaviour that was wrong.
 */

use Cacti\Console\Exception\UsageError;
use Cacti\Console\Input\ArgumentParser;
use Cacti\Console\ScriptArgs;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Text;

it('keeps a Windows CRLF line end when cleaning text', function (): void {
	expect(Text::clean("first\r\nsecond"))->toBe("first\r\nsecond");
});

it('names the whole character of an unknown one-character option', function (): void {
	expect(fn () => ArgumentParser::parse(new CommandSpec('demo', 'Demo.', parameters: [new Flag('all', short: ['a'])]), ['-é']))
		->toThrow(UsageError::class, "invalid option -- 'é'");
});

it('ends the poller console lines with "\n", not PHP_EOL', function (): void {
	$poller = (string) file_get_contents(dirname(__DIR__, 3) . '/poller.php');

	ob_start();
	ScriptArgs::console(false, 0)->line(['Loop  Time is: 1', 'Sleep Time is: 2']);

	expect(ob_get_clean())->toBe("Loop  Time is: 1\nSleep Time is: 2\n")
		->and($poller)->toContain('$poller_output = ScriptArgs::console($quiet, $verbose);');
});
