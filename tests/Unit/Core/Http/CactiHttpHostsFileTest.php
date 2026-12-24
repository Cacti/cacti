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

/*
 * The hosts file comes first, but a server may not let PHP read it. The second
 * lookup runs after open_basedir has closed /etc, which cannot be undone, so
 * both are made in a child process.
 */

test('a name is read from the hosts file, and still resolves when PHP cannot read that file', function () : void {
	$script = <<<'PHP'
	require $argv[1] . '/tests/Helpers/RequestCoverage.php';
	require $argv[1] . '/include/vendor/autoload.php';

	$lookup = static fn () : array => Cacti\Http\AddressGuard::safeAddresses('localhost', null, true);
	$hosts  = array_values(React\Dns\Config\HostsFile::loadFromPathBlocking()->getIpsForHost('localhost'));
	$result = ['hosts' => $hosts, 'read' => $lookup()];
	$paths  = [$argv[1], dirname((string) realpath($argv[1] . '/include/vendor/autoload.php')), sys_get_temp_dir()];
	$raw    = (string) getenv('CACTI_PR_RAW_COVERAGE');

	ini_set('open_basedir', implode(PATH_SEPARATOR, $raw === '' ? $paths : [...$paths, $raw]));
	$result['closed']  = @file_get_contents(React\Dns\Config\HostsFile::getDefaultPath()) === false;
	$result['refused'] = $lookup();
	print json_encode($result, JSON_THROW_ON_ERROR);
	PHP;

	$pipes   = [];
	$process = proc_open([PHP_BINARY, '-r', $script, dirname(__DIR__, 4)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

	expect($process)->toBeResource();

	$output = (string) stream_get_contents($pipes[1]);
	$errors = (string) stream_get_contents($pipes[2]);

	expect(proc_close($process))->toBe(0, $output . $errors);

	$result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

	expect($result['hosts'])->not->toBe([])
		->and($result['read'])->toBe($result['hosts'])
		->and($result['closed'])->toBeTrue()
		->and($result['refused'])->toContain('127.0.0.1');
});

test('without a usable resolver configuration the lookup falls back to the system resolver', function () : void {
	// this child process cannot read resolv.conf or the hosts file (see above)
	$script = <<<'PHP'
	require $argv[1] . '/tests/Helpers/RequestCoverage.php';
	require $argv[1] . '/include/vendor/autoload.php';

	$paths = [$argv[1], dirname((string) realpath($argv[1] . '/include/vendor/autoload.php')), sys_get_temp_dir()];
	$raw   = (string) getenv('CACTI_PR_RAW_COVERAGE');

	ini_set('open_basedir', implode(PATH_SEPARATOR, $raw === '' ? $paths : [...$paths, $raw]));

	$result = [
		'resolv_closed' => @file_get_contents('/etc/resolv.conf') === false,
		'hosts_closed'  => @file_get_contents('/etc/hosts') === false,
		'records'       => Cacti\Http\AddressGuard::lookupWithin('localhost', 1.0),
	];
	print json_encode($result, JSON_THROW_ON_ERROR);
	PHP;

	$pipes   = [];
	$process = proc_open([PHP_BINARY, '-r', $script, dirname(__DIR__, 4)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

	expect($process)->toBeResource();

	$output = (string) stream_get_contents($pipes[1]);
	$errors = (string) stream_get_contents($pipes[2]);

	expect(proc_close($process))->toBe(0, $output . $errors);

	$result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

	// neither file can be read, so only the system resolver can have found the name
	expect($result['resolv_closed'])->toBeTrue()
		->and($result['hosts_closed'])->toBeTrue()
		->and(array_column($result['records'], 'ip'))->toContain('127.0.0.1');
});
