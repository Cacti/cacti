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
 * scripts/ss_apache_stats.php ships in the base tree. Requested through a web
 * server it must stop before it bootstraps Cacti, as the other ss_* scripts do
 * through include/cli_check.php. Included by the script server it must only
 * define its function.
 */

/**
 * Runs a script under php-cgi, the way a web server would, and returns the
 * output with the names of the files PHP loaded.
 */
function ss_apache_stats_run_cgi(string $script): array {
	$probe = tempnam(sys_get_temp_dir(), 'ssapache');
	file_put_contents($probe, '<?php register_shutdown_function(function () {'
		. ' print "\nINCLUDED:" . implode(",", array_map("basename", get_included_files())) . "\n"; });');

	$env = array(
		'REQUEST_METHOD'    => 'GET',
		'GATEWAY_INTERFACE' => 'CGI/1.1',
		'SCRIPT_FILENAME'   => $script,
		'SCRIPT_NAME'       => '/scripts/' . basename($script),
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

	preg_match('/^INCLUDED:(.*)$/m', $out, $match);

	return array($out, isset($match[1]) ? explode(',', trim($match[1])) : array());
}

test('ss_apache_stats.php refuses a web request before it loads Cacti', function () {
	if (!is_executable(PHP_BINDIR . '/php-cgi')) {
		$this->markTestSkipped('php-cgi is not installed');
	}

	[$out, $included] = ss_apache_stats_run_cgi(dirname(__DIR__, 3) . '/scripts/ss_apache_stats.php');

	expect($out)->toMatch('/^Status: 404/m')
		->and($included)->toContain('cli_check.php')
		->and($included)->not->toContain('global.php');
});

test('ss_apache_stats.php only defines its function when the script server includes it', function () {
	$script = dirname(__DIR__, 3) . '/scripts/ss_apache_stats.php';
	$code   = '$called_by_script_server = true;'
		. 'include_once ' . var_export($script, true) . ';'
		. 'echo json_encode(array("defined" => function_exists("ss_apache_stats"),'
		. ' "included" => array_map("basename", get_included_files())));';

	$pipes = array();
	$proc  = proc_open(array(PHP_BINARY, '-r', $code), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	$out   = stream_get_contents($pipes[1]);
	$error = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	expect(proc_close($proc))->toBe(0, $error);

	$result = json_decode($out, true);

	expect($result['defined'])->toBeTrue()
		->and($result['included'])->toBe(array('ss_apache_stats.php'));
});
