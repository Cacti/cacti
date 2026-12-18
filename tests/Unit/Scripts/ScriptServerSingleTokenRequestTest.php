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

/*
 * A script server request is "<script file> <function> [arguments]". A
 * request without a space, as a Data Input Method with a one-word input
 * string sends, names neither, so it must be answered with U without reading
 * a script file name left over from an earlier request or from no request at
 * all. The unchanged script server main loop runs in
 * tests/fixtures/Scripts/ScriptServerSingleToken.php over a queue of requests, with its I/O
 * replaced by fixture functions, and ends through its own quit path.
 */

namespace ScriptServerSingleTokenRequestTest;

function ss_single_run(array $queue) : array {
	$pipes   = array();
	$fixture = dirname(__DIR__, 2) . '/fixtures/Scripts/ScriptServerSingleToken.php';
	$process = proc_open(array(PHP_BINARY, '-d', 'display_errors=stderr', $fixture, json_encode($queue)), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	$stdout  = (string) stream_get_contents($pipes[1]);
	$stderr  = (string) stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	$status = proc_close($process);
	$result = json_decode(trim((string) strrchr("\n" . trim($stdout), "\n")), true);

	expect($result)->toBeArray($stdout . $stderr)
		->and($status)->toBe(0)
		->and($result['quit'])->toBeTrue();

	return $result;
}

test('a one-word first request is answered with U without an undefined script file', function () {
	$result = ss_single_run(array('ss_fixture_function'));

	expect($result['replies'])->toBe(array("U\n"))
		->and($result['errors'])->toBe(array())
		->and($result['realpath'])->toBe(array());
});

test('a one-word request does not reuse the script file of the previous request', function () {
	$result = ss_single_run(array('scripts/ss_missing_fixture.php ss_missing_fixture 1', 'ss_fixture_function'));

	expect($result['replies'])->toBe(array("U\n", "U\n"))
		->and($result['errors'])->toBe(array())
		->and($result['realpath'])->toBe(array('scripts/ss_missing_fixture.php'));
});

test('a request of 0 is answered with U like any other one-word request', function ($request) {
	$result = ss_single_run(array($request));

	expect($result['replies'])->toBe(array("U\n"))
		->and($result['errors'])->toBe(array())
		->and($result['realpath'])->toBe(array());
})->with(array(
	'CR LF terminated'          => "0\r\n",
	'LF terminated'             => "0\n",
	'last line, no terminator'  => '0',
));

test('a blank request line is still not answered', function ($request) {
	$result = ss_single_run(array($request));

	expect($result['replies'])->toBe(array())
		->and($result['errors'])->toBe(array());
})->with(array(
	'CR LF' => "\r\n",
	'LF'    => "\n",
	'empty' => '',
));
