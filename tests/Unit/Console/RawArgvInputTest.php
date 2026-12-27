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

use Cacti\Console\Input\RawArgvInput;

mutates(RawArgvInput::class);

it('extracts the raw words and locates the first command', function (): void {
	$words = ['-q', '--version', 'list', 'device'];

	expect(RawArgvInput::arguments([]))->toBe([])
		->and(RawArgvInput::arguments(['argv' => [2 => 'cacti', 5 => 'list']]))->toBe(['cacti', 'list'])
		->and(RawArgvInput::position($words))->toBe(2)
		->and(RawArgvInput::position(['--version']))->toBe(1)
		->and(RawArgvInput::position([]))->toBe(0);
});

it('recognizes a complete long option or the first short option before the separator', function (): void {
	expect(RawArgvInput::given(['--quiet'], '--quiet'))->toBeTrue()
		->and(RawArgvInput::given(['-vv', '--quiet=1'], '--quiet'))->toBeTrue()
		->and(RawArgvInput::given(['--quietly'], '--quiet'))->toBeFalse()
		->and(RawArgvInput::given(['--', '--quiet'], '--quiet'))->toBeFalse()
		->and(RawArgvInput::given(['-qv'], '--quiet', '-q'))->toBeTrue()
		->and(RawArgvInput::given(['-vq'], '--quiet', '-q'))->toBeFalse()
		->and(RawArgvInput::given(['-q'], '--quiet'))->toBeFalse()
		->and(RawArgvInput::given(['--quiet'], '--quiet', '-q'))->toBeTrue();
});
