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

declare(strict_types=1);

/*
 * Regression tests for PHP 8.5 compatibility fixes backported to 1.2.31:
 * - PDO MySQL attribute constant selection in lib/database.php
 * - Switch case colon terminators in utilities.php
 * - Void __construct() / __destruct() methods in lib/html_filter.php,
 *   lib/ldap.php, lib/mib_cache.php, and lib/ping.php
 * - PHP < 8.0 guard around curl_close() in tests/integration/ContentSecurityPolicyTest.php
 */

/**
 * Lint a PHP file with E_ALL and display_errors enabled and return the exit
 * code alongside combined stdout/stderr output.
 *
 * @param string $path
 * @return array{exit: int, output: string}
 */
function php85_compat_lint_file(string $path) : array {
	$descriptors = [
		0 => ['pipe', 'r'],
		1 => ['pipe', 'w'],
		2 => ['pipe', 'w'],
	];

	$process = proc_open(
		[PHP_BINARY, '-d', 'error_reporting=E_ALL', '-d', 'display_errors=1', '-l', $path],
		$descriptors,
		$pipes
	);

	expect($process)->not->toBeFalse();

	fclose($pipes[0]);
	$stdout = stream_get_contents($pipes[1]);
	$stderr = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	$exit = proc_close($process);

	return [
		'exit'   => $exit,
		'output' => trim((string) $stdout . "\n" . (string) $stderr),
	];
}

/**
 * Return any non-empty return statements found inside __construct or __destruct
 * methods of a PHP source file.
 *
 * @param string $source
 * @return array<int, string>
 */
function php85_compat_find_ctor_dtor_value_returns(string $source) : array {
	$tokens     = token_get_all($source);
	$count      = count($tokens);
	$violations = [];

	for ($i = 0; $i < $count; $i++) {
		if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
			continue;
		}

		$nameIndex = $i + 1;
		while ($nameIndex < $count && is_array($tokens[$nameIndex]) && $tokens[$nameIndex][0] === T_WHITESPACE) {
			$nameIndex++;
		}

		if ($nameIndex >= $count || !is_array($tokens[$nameIndex]) || $tokens[$nameIndex][0] !== T_STRING) {
			continue;
		}

		$methodName = strtolower($tokens[$nameIndex][1]);
		if ($methodName !== '__construct' && $methodName !== '__destruct') {
			continue;
		}

		$braceIndex = $nameIndex + 1;
		while ($braceIndex < $count && $tokens[$braceIndex] !== '{' && $tokens[$braceIndex] !== ';') {
			$braceIndex++;
		}

		if ($braceIndex >= $count || $tokens[$braceIndex] !== '{') {
			continue;
		}

		$depth = 1;
		for ($j = $braceIndex + 1; $j < $count && $depth > 0; $j++) {
			$tok = $tokens[$j];
			if ($tok === '{' || (is_array($tok) && ($tok[0] === T_CURLY_OPEN || $tok[0] === T_DOLLAR_OPEN_CURLY_BRACES))) {
				$depth++;
				continue;
			}

			if ($tok === '}') {
				$depth--;
				continue;
			}

			if ($depth === 1 && is_array($tok) && $tok[0] === T_RETURN) {
				$next = $j + 1;
				while ($next < $count && is_array($tokens[$next]) && ($tokens[$next][0] === T_WHITESPACE || $tokens[$next][0] === T_COMMENT || $tokens[$next][0] === T_DOC_COMMENT)) {
					$next++;
				}

				if ($next < $count && $tokens[$next] !== ';') {
					$violations[] = $methodName . '() at line ' . $tok[2];
				}
			}
		}
	}

	return $violations;
}

test('lib/database.php selects Pdo\\Mysql attribute constants when available', function () : void {
	$source = file_get_contents(dirname(__DIR__, 3) . '/lib/database.php');
	expect($source)->not->toBeFalse();

	$attributes = [
		'ATTR_FOUND_ROWS' => 'MYSQL_ATTR_FOUND_ROWS',
		'ATTR_SSL_CA'     => 'MYSQL_ATTR_SSL_CA',
		'ATTR_SSL_KEY'    => 'MYSQL_ATTR_SSL_KEY',
		'ATTR_SSL_CERT'   => 'MYSQL_ATTR_SSL_CERT',
	];

	foreach ($attributes as $newConst => $legacyConst) {
		$expected = "class_exists('Pdo\\\\Mysql') ? \\Pdo\\Mysql::" . $newConst . ' : PDO::' . $legacyConst;
		expect($source)->toContain($expected);
		expect($source)->not->toContain('$flags[PDO::' . $legacyConst . ']');
	}
});

test('PDO MySQL attribute constant selection resolves without deprecations at runtime', function () : void {
	if (!extension_loaded('pdo_mysql')) {
		$this->markTestSkipped('pdo_mysql extension is not loaded.');
	}

	$deprecations = [];
	set_error_handler(static function (int $errno, string $errstr) use (&$deprecations) : bool {
		if ($errno === E_DEPRECATED || $errno === E_USER_DEPRECATED) {
			$deprecations[] = $errstr;

			return true;
		}

		return false;
	});

	try {
		$flags = [
			'found_rows' => class_exists('Pdo\\Mysql') ? \Pdo\Mysql::ATTR_FOUND_ROWS : PDO::MYSQL_ATTR_FOUND_ROWS,
			'ssl_ca'     => class_exists('Pdo\\Mysql') ? \Pdo\Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA,
			'ssl_key'    => class_exists('Pdo\\Mysql') ? \Pdo\Mysql::ATTR_SSL_KEY : PDO::MYSQL_ATTR_SSL_KEY,
			'ssl_cert'   => class_exists('Pdo\\Mysql') ? \Pdo\Mysql::ATTR_SSL_CERT : PDO::MYSQL_ATTR_SSL_CERT,
		];
	} finally {
		restore_error_handler();
	}

	expect($deprecations)->toBeEmpty();

	foreach ($flags as $value) {
		expect($value)->toBeInt();
	}
});

test('utilities.php uses colons instead of semicolons on switch case statements', function () : void {
	$source = file_get_contents(dirname(__DIR__, 3) . '/utilities.php');
	expect($source)->not->toBeFalse();

	expect($source)->not->toContain("case 'purge_data_source_statistics';")
		->and($source)->not->toContain("case 'rebuild_snmpagent_cache';")
		->and($source)->toContain("case 'purge_data_source_statistics':")
		->and($source)->toContain("case 'rebuild_snmpagent_cache':");
});

test('constructors and destructors do not return values in updated library classes', function (string $relativePath) : void {
	$source = file_get_contents(dirname(__DIR__, 3) . '/' . $relativePath);
	expect($source)->not->toBeFalse();

	expect(php85_compat_find_ctor_dtor_value_returns($source))->toBeEmpty();
})->with([
	['lib/html_filter.php'],
	['lib/ldap.php'],
	['lib/mib_cache.php'],
	['lib/ping.php'],
]);

test('MibCache and Net_Ping construct and destruct without deprecations', function () : void {
	$repoRoot = dirname(__DIR__, 3);
	require_once $repoRoot . '/lib/mib_cache.php';
	require_once $repoRoot . '/lib/ping.php';

	$deprecations = [];
	set_error_handler(static function (int $errno, string $errstr) use (&$deprecations) : bool {
		if ($errno === E_DEPRECATED || $errno === E_USER_DEPRECATED) {
			$deprecations[] = $errstr;

			return true;
		}

		return false;
	});

	try {
		$cache = new MibCache('TEST-MIB');
		$ping  = new Net_Ping();
		expect($ping->port)->toBe(33439);
		unset($cache, $ping);
	} finally {
		restore_error_handler();
	}

	expect($deprecations)->toBeEmpty();
});

test('tests/integration/ContentSecurityPolicyTest.php guards curl_close() for PHP < 8.0', function () : void {
	$source = file_get_contents(dirname(__DIR__, 3) . '/tests/integration/ContentSecurityPolicyTest.php');
	expect($source)->not->toBeFalse();

	$unguardedCount = preg_match_all('/curl_close\s*\(/', $source);
	$guardedCount   = preg_match_all('/if\s*\(\s*PHP_VERSION_ID\s*<\s*80000\s*\)\s*\{\s*curl_close\s*\(\s*\$ch\s*\)\s*;\s*\}/', $source);

	expect($unguardedCount)->toBe(2)
		->and($guardedCount)->toBe($unguardedCount);
});

test('all modified PHP 8.5 compatibility files lint cleanly under E_ALL without deprecations', function (string $relativePath) : void {
	$result = php85_compat_lint_file(dirname(__DIR__, 3) . '/' . $relativePath);

	expect($result['exit'])->toBe(0)
		->and(stripos($result['output'], 'Deprecated'))->toBeFalse();
})->with([
	['lib/database.php'],
	['utilities.php'],
	['lib/html_filter.php'],
	['lib/ldap.php'],
	['lib/mib_cache.php'],
	['lib/ping.php'],
	['tests/integration/ContentSecurityPolicyTest.php'],
]);
