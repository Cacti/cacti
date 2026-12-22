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
 * Without the cURL extension Guzzle falls back to PHP streams, which ignore
 * the address pin, so the factory must refuse to build a client. The check is
 * made in a child process that has curl_init disabled, as a function that
 * exists cannot be removed from this one.
 */

test('the factory refuses to build a client without the cURL extension', function () : void {
	$script = <<<'PHP'
	require $argv[1] . '/tests/Helpers/RequestCoverage.php';
	require $argv[1] . '/include/vendor/autoload.php';
	try {
		Cacti\Http\ClientFactory::create();
		print 'created';
	} catch (RuntimeException $e) {
		print get_class($e) . ': ' . $e->getMessage();
	}
	PHP;

	$pipes   = [];
	$process = proc_open([PHP_BINARY, '-d', 'disable_functions=curl_init', '-r', $script, dirname(__DIR__, 4)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

	expect($process)->toBeResource();

	$output = stream_get_contents($pipes[1]);
	$errors = stream_get_contents($pipes[2]);

	expect(proc_close($process))->toBe(0, $errors)
		->and($output)->toBe('RuntimeException: The PHP cURL extension is required for outbound HTTP requests');
});
