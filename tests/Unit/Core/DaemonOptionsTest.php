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

declare(strict_types = 1);

use Symfony\Component\Process\Process;

test('daemon flags preserve getopt ordering and output', function (array $arguments, string $expected) : void {
	$code = <<<'CODE'
		require 'tests/Helpers/RequestCoverage.php';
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

test('daemon launchers handle informational flags before starting work', function (string $script, string $flag, string $banner) : void {
	$code = <<<'CODE'
		require 'tests/Helpers/RequestCoverage.php';
		require 'tests/Helpers/CactiStubs.php';
		require 'tests/Helpers/UnitStubs.php';
		require $argv[2];
		CODE;

	$process = new Process([PHP_BINARY, '-r', $code, '--', $flag, $script], dirname(__DIR__, 3));

	expect($process->run())->toBe(0)
		->and($process->getErrorOutput())->toBe('')
		->and($process->getOutput())->toStartWith($banner)
		->and(str_contains($process->getOutput(), 'usage:'))->toBe($flag === '--help');
})->with([
	['cactid.php', '--help', 'The Cacti Daemon (cactid), Version '],
	['cactid.php', '--version', 'The Cacti Daemon (cactid), Version '],
	['snmpagent_persist.php', '--help', 'The Cacti SNMP Agent Daemon, Version '],
	['snmpagent_persist.php', '--version', 'The Cacti SNMP Agent Daemon, Version '],
]);
