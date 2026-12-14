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

require_once dirname(__DIR__, 4) . '/lib/rrd.php';
require_once dirname(__DIR__, 4) . '/lib/html_utility.php';

$rrdSource      = file_get_contents(dirname(__DIR__, 4) . '/lib/rrd.php');
$dbSource       = file_get_contents(dirname(__DIR__, 4) . '/lib/database.php');
$htmlUtilSource = file_get_contents(dirname(__DIR__, 4) . '/lib/html_utility.php');

// --- lib/rrd.php: rrdtool_function_create ---

test('rrdtool_function_create does not use shell_exec with chown', function () use ($rrdSource) {
	$start = strpos($rrdSource, 'function rrdtool_function_create(');
	expect($start)->not->toBeFalse();

	$end  = strpos($rrdSource, "\nfunction ", $start + 10);
	$body = substr($rrdSource, $start, $end - $start);

	// Must not shell out to chown
	expect(str_contains($body, 'shell_exec'))
		->toBeFalse();
});

test('rrdtool_function_create hands the ownership to the permission helpers', function () use ($rrdSource) {
	$start = strpos($rrdSource, 'function rrdtool_function_create(');
	expect($start)->not->toBeFalse();

	$end  = strpos($rrdSource, "\nfunction ", $start + 10);
	$body = substr($rrdSource, $start, $end - $start);

	expect($body)->toContain('rrdtool_create_structured_directory(')
		->and($body)->toContain('rrdtool_apply_file_permissions(');
});

test('the permission helpers set owner and group without a shell', function () use ($rrdSource) {
	foreach (array('rrdtool_create_structured_directory', 'rrdtool_apply_file_permissions') as $function) {
		expect(preg_match('/^function ' . $function . '\(.*?^\}/ms', $rrdSource, $body))->toBe(1)
			->and($body[0])->toMatch('/\bchown\(\$\w+, \$owner_id\) && chgrp\(\$\w+, \$group_id\)/')
			->and($body[0])->not->toMatch('/\b(?:shell_exec|exec|system|passthru)\(/');
	}
});

test('a new RRDfile and its directory get the owner and group of the parent directory', function () {
	if (!function_exists('posix_getuid') || posix_getuid() !== 0) {
		$this->markTestSkipped('Only root can give a file to another owner.');
	}

	// a name that a shell would split or expand
	$base = sys_get_temp_dir() . '/cacti rra $(id); ' . bin2hex(random_bytes(4));
	$file = $base . '/5/10.rrd';

	mkdir($base);
	chown($base, 12345);
	chgrp($base, 12346);

	try {
		expect(rrdtool_create_structured_directory($base, $base . '/5'))->toBeTrue();

		touch($file);

		expect(fileowner($base . '/5'))->toBe(12345)
			->and(filegroup($base . '/5'))->toBe(12346)
			->and(rrdtool_apply_file_permissions($file, 'POLLER', $base))->toBeTrue();

		clearstatcache();

		expect(fileowner($file))->toBe(12345)
			->and(filegroup($file))->toBe(12346);
	} finally {
		@unlink($file);
		@rmdir($base . '/5');
		rmdir($base);
	}
});

// --- lib/database.php: db_dump_data ---

test('db_dump_data uses proc_open instead of exec', function () use ($dbSource) {
	$start = strpos($dbSource, 'function db_dump_data(');
	expect($start)->not->toBeFalse();

	$end  = strpos($dbSource, "\nfunction ", $start + 10);
	$body = substr($dbSource, $start, $end - $start);

	expect(str_contains($body, 'proc_open'))
		->toBeTrue();
});

test('db_dump_data does not use exec() directly', function () use ($dbSource) {
	$start = strpos($dbSource, 'function db_dump_data(');
	expect($start)->not->toBeFalse();

	$end  = strpos($dbSource, "\nfunction ", $start + 10);
	$body = substr($dbSource, $start, $end - $start);

	// Should not call exec() for command execution
	expect((bool) preg_match('/\bexec\s*\(/', $body))
		->toBeFalse();
});

test('db_dump_data uses cacti_escapeshellarg on command elements', function () use ($dbSource) {
	$start = strpos($dbSource, 'function db_dump_data(');
	expect($start)->not->toBeFalse();

	$end  = strpos($dbSource, "\nfunction ", $start + 10);
	$body = substr($dbSource, $start, $end - $start);

	expect(str_contains($body, 'cacti_escapeshellarg'))
		->toBeTrue();
});

// --- lib/database.php: db_qstr fallback ---

test('db_qstr fallback escaping handles newline character', function () use ($dbSource) {
	$start = strpos($dbSource, 'function db_qstr(');
	expect($start)->not->toBeFalse();

	$end  = strpos($dbSource, "\nfunction ", $start + 10);
	$body = substr($dbSource, $start, $end - $start);

	expect(str_contains($body, '\\n'))
		->toBeTrue();
});

test('db_qstr fallback escaping handles carriage return', function () use ($dbSource) {
	$start = strpos($dbSource, 'function db_qstr(');
	expect($start)->not->toBeFalse();

	$end  = strpos($dbSource, "\nfunction ", $start + 10);
	$body = substr($dbSource, $start, $end - $start);

	expect(str_contains($body, '\\r'))
		->toBeTrue();
});

test('db_qstr fallback escaping handles SUB character 0x1a', function () use ($dbSource) {
	$start = strpos($dbSource, 'function db_qstr(');
	expect($start)->not->toBeFalse();

	$end  = strpos($dbSource, "\nfunction ", $start + 10);
	$body = substr($dbSource, $start, $end - $start);

	expect(str_contains($body, "\\x1a"))
		->toBeTrue();
});

// --- lib/html_utility.php: validate_redirect_url ---

test('validate_redirect_url compares the host with SERVER_NAME and not with HTTP_HOST', function () {
	$server = $_SERVER;

	$_SERVER['SERVER_NAME'] = 'cacti.example.com';
	$_SERVER['HTTP_HOST']   = 'other.example.net';

	try {
		expect(validate_redirect_url('https://cacti.example.com/host.php'))->toBe('/host.php')
			->and(validate_redirect_url('https://other.example.net/host.php'))->toBe('index.php');

		unset($_SERVER['SERVER_NAME']);

		expect(validate_redirect_url('https://other.example.net/host.php'))->toBe('index.php');
	} finally {
		$_SERVER = $server;
	}
});

test('validate_redirect_url uses strtolower for scheme check', function () use ($htmlUtilSource) {
	// strtolower is used to normalize the URL before checking for bad schemes
	expect(str_contains($htmlUtilSource, 'strtolower('))
		->toBeTrue();

	// The lowered value is used for scheme checks like javascript:
	expect(str_contains($htmlUtilSource, "'javascript:'"))
		->toBeTrue();
});
