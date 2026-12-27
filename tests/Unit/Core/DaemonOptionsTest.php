<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

declare(strict_types=1);

use Symfony\Component\Process\Process;

test('daemon flags preserve getopt ordering and output', function (array $arguments, string $expected) : void {
	$code = <<<'CODE'
		require 'lib/cli_flags.php';
		$options = cacti_daemon_options(static fn () => print 'help', static fn () => print 'version');
		print json_encode($options, JSON_THROW_ON_ERROR);
		CODE;

	$process = new Process([PHP_BINARY, '-r', $code, '--', ...$arguments], dirname(__DIR__, 3));

	expect($process->run())->toBe(0)
		->and($process->getErrorOutput())->toBe('')
		->and($process->getOutput())->toBe($expected);
})->with([
	'no flags'           => [[], '[]'],
	'daemon mode'        => [['--debug', '--foreground'], '{"debug":false,"foreground":false}'],
	'unknown ignored'    => [['--unknown', '-d'], '[]'],
	'terminator'         => [['--', '--version'], '[]'],
	'version first'      => [['-Vh'], 'version'],
	'help first'         => [['--help', '--version'], 'help'],
	'short help'         => [['-H'], 'help'],
	'long version'       => [['--version'], 'version'],
]);
