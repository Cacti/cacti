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

