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
 |
 | Tests for PHP 8.5 deprecation removals: curl_close(), imagedestroy() and
 | the PDO::MYSQL_ATTR_* driver constants (moved to Pdo\Mysql in PHP 8.4).
 | PR #6772 removes explicit calls; resources are freed when out of scope.
 +-------------------------------------------------------------------------+
*/

$basePath = dirname(__DIR__, 3);

// --- Static analysis: no deprecated calls in changed files ---

test('cli/add_site.php contains no curl_close calls', function () use ($basePath): void {
	$path = $basePath . '/cli/add_site.php';
	$contents = file_get_contents($path);

	expect($contents)->not->toContain('curl_close(');
});

test('lib/auth.php contains no curl_close calls', function () use ($basePath): void {
	$path = $basePath . '/lib/auth.php';
	$contents = file_get_contents($path);

	expect($contents)->not->toContain('curl_close(');
});

test('lib/plugins.php contains no curl_close calls', function () use ($basePath): void {
	$path = $basePath . '/lib/plugins.php';
	$contents = file_get_contents($path);

	expect($contents)->not->toContain('curl_close(');
});

test('lib/reports.php contains no imagedestroy calls', function () use ($basePath): void {
	$path = $basePath . '/lib/reports.php';
	$contents = file_get_contents($path);

	expect($contents)->not->toContain('imagedestroy(');
});

test('lib/rrd.php contains no imagedestroy calls', function () use ($basePath): void {
	$path = $basePath . '/lib/rrd.php';
	$contents = file_get_contents($path);

	expect($contents)->not->toContain('imagedestroy(');
});

test('tests/integration/ContentSecurityPolicyTest.php contains no curl_close calls', function () use ($basePath): void {
	$path = $basePath . '/tests/integration/ContentSecurityPolicyTest.php';
	$contents = file_get_contents($path);

	expect($contents)->not->toContain('curl_close(');
});

test('lib/database.php does not reference PDO::MYSQL_ATTR_* constants directly', function () use ($basePath): void {
	$contents = file_get_contents($basePath . '/lib/database.php');

	expect($contents)->not->toMatch('/PDO::MYSQL_ATTR_\w+\s*\]/');
});

test('lib/database.php resolves every MySQL driver attribute on this runtime', function () use ($basePath): void {
	if (!extension_loaded('pdo_mysql')) {
		$this->markTestSkipped('pdo_mysql extension is not loaded');
	}

	preg_match_all('/\$mysql_attr\s*\.\s*\'(\w+)\'/', file_get_contents($basePath . '/lib/database.php'), $matches);
	$suffixes = array_unique($matches[1]);

	expect($suffixes)->toContain('FOUND_ROWS', 'SSL_CA', 'SSL_CAPATH', 'SSL_VERIFY_SERVER_CERT', 'SSL_KEY', 'SSL_CERT');

	$prefix = PHP_VERSION_ID >= 80400 ? 'Pdo\Mysql::ATTR_' : 'PDO::MYSQL_ATTR_';

	foreach ($suffixes as $suffix) {
		expect(defined($prefix . $suffix))->toBeTrue("$prefix$suffix is not defined");
	}
});

test('array_rekey() files a NULL key under the empty string without a deprecation', function () use ($basePath): void {
	require_once $basePath . '/lib/functions.php';

	$messages = [];

	set_error_handler(function (int $level, string $message) use (&$messages): bool {
		$messages[] = $message;

		return true;
	});

	try {
		$scalar  = array_rekey([['location' => null], ['location' => 'Lab']], 'location', 'location');
		$columns = array_rekey([['id' => null, 'name' => 'Unset'], ['id' => 4, 'name' => 'Lab']], 'id', ['name']);
	} finally {
		restore_error_handler();
	}

	expect($messages)->toBe([])
		->and($scalar)->toBe(['' => null, 'Lab' => 'Lab'])
		->and($columns)->toBe(['' => ['name' => 'Unset'], 4 => ['name' => 'Lab']]);
});
