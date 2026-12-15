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

use Cacti\Console\Command\InstallCactiCommand;
use Cacti\Console\Exception\UsageError;
use Cacti\Console\Input\ArgumentParser;

it('merges repeated installer settings with file options using the installer keys', function (): void {
	$command = new InstallCactiCommand();
	$in      = ArgumentParser::parse($command->spec(), [
		'--path=cactilog:C:\logs\cacti.log', '--path=path_php_binary:/opt/php',
		'--snmp=Version:2', '--snmp=SnmpVersion:3', '--table=plugin_config:0',
		'--template=Cisco_Router.xml.gz:1',
	]);
	$options = (new ReflectionMethod($command, 'mergeSettings'))->invoke($command, $in, [
		'Paths' => ['path_rrdtool' => '/bin/rrdtool'],
	]);

	expect($options['Paths'])->toBe([
		'path_rrdtool'    => '/bin/rrdtool',
		'path_cactilog'   => 'C:\logs\cacti.log',
		'path_php_binary' => '/opt/php',
	])->and($options['SnmpOptions'])->toBe(['SnmpVersion' => '3'])
		->and($options['Tables'])->toBe(['chk_table_plugin_config' => '0'])
		->and($options['Templates'])->toBe(['chk_template_Cisco_Router_xml_gz' => '1']);
});

it('rejects malformed installer settings before installation', function (string $word, array $options): void {
	$command = new InstallCactiCommand();
	$in      = ArgumentParser::parse($command->spec(), [$word]);
	$method  = new ReflectionMethod($command, 'mergeSettings');

	expect(fn () => $method->invoke($command, $in, $options))->toThrow(UsageError::class);
})->with([
	['--snmp=Version', []],
	['--template=:1', []],
	['--path=php_binary:/opt/php', ['Paths' => 'invalid']],
]);

it('preserves separate installer log levels and repeated category overrides', function (): void {
	$command = new InstallCactiCommand();
	$in      = ArgumentParser::parse($command->spec(), [
		'--debug', '--debug-level=json:2', '--debug-level=step:3', '--debug-level=json:3',
		'--debug-level=step', '--debug-level=sql:999', '--debug-level=global:0',
	]);
	$levels = (new ReflectionMethod($command, 'debugLevels'))->invoke($command, $in);

	expect($levels)->toBe([
		'log_install'        => POLLER_VERBOSITY_DEBUG,
		'log_install_json'   => 3,
		'log_install_step'   => 4,
		'log_install_sql'    => POLLER_VERBOSITY_DEBUG,
		'log_install_global' => POLLER_VERBOSITY_NONE,
	]);
});

it('rejects malformed installer log levels before changing settings', function (): void {
	$command = new InstallCactiCommand();
	$in      = ArgumentParser::parse($command->spec(), ['--debug-level=json:oops']);
	$method  = new ReflectionMethod($command, 'debugLevels');

	expect(fn () => $method->invoke($command, $in))->toThrow(UsageError::class);
});

it('leaves debug logging disabled until requested and accepts an explicit global level', function (): void {
	$command = new InstallCactiCommand();
	$method  = new ReflectionMethod($command, 'debugLevels');

	expect($method->invoke($command, ArgumentParser::parse($command->spec(), [])))->toBe([])
		->and($method->invoke($command, ArgumentParser::parse($command->spec(), ['--debug-level=:2'])))->toBe(['log_install' => 2]);
});
