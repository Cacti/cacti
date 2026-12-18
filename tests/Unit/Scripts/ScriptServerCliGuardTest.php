<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * script_server.php runs only from the command line. Requested through a web
 * server it must answer 404 with no output, before it sets up signal handlers
 * or loads Cacti, instead of failing with a 500 and printing its first line.
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

function script_server_guard_probe(string $sapi): array {
	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/ScriptServerWebGuardProbe.php', array($sapi));
}

test('a web request stops at the start of the script server with a 404', function () {
	$result = script_server_guard_probe('fpm-fcgi');

	expect($result['status'])->toBe(404)
		->and($result['calls'])->toBe(array());
});

test('the command line start of the script server is unchanged', function () {
	$result = script_server_guard_probe('cli');

	expect($result['status'])->toBeNull()
		->and($result['calls'])->toContain('error_reporting');
});

test('script_server.php answers a CGI request with an empty 404 and loads nothing else', function () {
	if (!is_executable(PHP_BINDIR . '/php-cgi')) {
		$this->markTestSkipped('php-cgi is not installed');
	}

	$script = dirname(__DIR__, 3) . '/script_server.php';
	$probe  = tempnam(sys_get_temp_dir(), 'ssguard');
	file_put_contents($probe, '<?php register_shutdown_function(function () {'
		. ' print "\nINCLUDED:" . implode(",", array_map("basename", get_included_files())) . "\n"; });');

	$env = array(
		'REQUEST_METHOD'    => 'GET',
		'GATEWAY_INTERFACE' => 'CGI/1.1',
		'SCRIPT_FILENAME'   => $script,
		'SCRIPT_NAME'       => '/' . basename($script),
		'QUERY_STRING'      => '',
		'REDIRECT_STATUS'   => '200',
		'PATH'              => getenv('PATH'),
	);

	$pipes = array();
	$proc  = proc_open(
		array(PHP_BINDIR . '/php-cgi', '-d', 'auto_prepend_file=' . $probe),
		array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
		$pipes, dirname($script), $env);

	fclose($pipes[0]);
	$out = stream_get_contents($pipes[1]);
	stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	proc_close($proc);
	unlink($probe);

	[$headers, $body] = array_pad(preg_split('/\r?\n\r?\n/', $out, 2), 2, '');

	expect($headers)->toMatch('/^Status: 404/m')
		->and(trim(preg_replace('/^INCLUDED:.*$/m', '', $body)))->toBe('')
		->and($body)->toContain('INCLUDED:' . basename($probe) . ',script_server.php' . "\n");
});
