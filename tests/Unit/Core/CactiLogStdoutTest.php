<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * cacti_log() prints to standard output only under the CLI; with
 * register_argc_argv enabled the web SAPI also sets argv.  The function is
 * loaded unchanged into a probe run as a CLI script and as a web router.
 */

test('cacti_log prints to standard output only under the command line', function (): void {
	$root = dirname(__DIR__, 3);
	$php  = escapeshellarg(PHP_BINARY);
	$cli  = (string) shell_exec($php . ' ' . escapeshellarg($root . '/tests/Fixtures/Core/CactiLogOutputProbe.php') . ' 2>&1');

	expect($cli)->toContain('"passed":1');

	// the built-in web server is a non-CLI SAPI; register_argc_argv makes argv appear there
	// PHP 8.5 deprecates that setting and prints a notice into the page unless deprecations are off.
	$port   = random_int(20000, 40000);
	$proc   = proc_open([PHP_BINARY, '-d', 'register_argc_argv=1', '-d', 'error_reporting=' . (E_ALL & ~E_DEPRECATED), '-S', '127.0.0.1:' . $port, $root . '/tests/Fixtures/Core/CactiLogOutputProbe.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
	$body   = false;

	for ($try = 0; $try < 20 && $body === false; $try++) {
		usleep(100000);
		$body = @file_get_contents('http://127.0.0.1:' . $port . '/?probe=1');
	}

	proc_terminate($proc);
	proc_close($proc);

	expect($body)->toBe('done');
});
