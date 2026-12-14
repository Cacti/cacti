<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$funcSource  = file_get_contents(__DIR__ . '/../../../../lib/functions.php');
$dbSource    = file_get_contents(__DIR__ . '/../../../../lib/database.php');
$boostSource = file_get_contents(__DIR__ . '/../../../../poller_boost.php');
$importSource = file_get_contents(__DIR__ . '/../../../../package_import.php');
$indexSource = file_get_contents(__DIR__ . '/../../../../index.php');
$ssSource    = file_get_contents(__DIR__ . '/../../../../script_server.php');
$linkSource  = file_get_contents(__DIR__ . '/../../../../link.php');

// --- cacti_csv_safe ---

test('cacti_csv_safe strips leading whitespace before checking dangerous chars', function () use ($funcSource) {
	$start = strpos($funcSource, 'function cacti_csv_safe(');
	$body = substr($funcSource, $start, 600);
	expect($body)->toContain('ltrim(');
});

test('cacti_csv_safe quotes a value that starts with a tab', function () {
	expect(cacti_csv_safe("\tname"))->toBe("'\tname")
		->and(cacti_csv_safe("\t=1+1"))->toBe("'\t=1+1");
});

test('cacti_csv_safe quotes a value that starts with a carriage return', function () {
	expect(cacti_csv_safe("\rname"))->toBe("'\rname")
		->and(cacti_csv_safe("\r\n@name"))->toBe("'\r\n@name");
});

test('cacti_csv_safe guards non-string non-numeric input', function () use ($funcSource) {
	$start = strpos($funcSource, 'function cacti_csv_safe(');
	$body = substr($funcSource, $start, 600);
	expect($body)->toContain('!is_string($value) && !is_numeric($value)');
});

// --- cacti_path_is_within ---

test('cacti_path_is_within helper exists in functions.php', function () use ($funcSource) {
	expect($funcSource)->toContain('function cacti_path_is_within(');
});

test('cacti_path_is_within uses realpath for both candidate and base', function () use ($funcSource) {
	$start = strpos($funcSource, 'function cacti_path_is_within(');
	$body = substr($funcSource, $start, 800);
	expect($body)->toContain('realpath($candidate)');
	expect($body)->toContain('realpath($base)');
});

test('cacti_path_is_within handles Windows case-insensitive comparison', function () use ($funcSource) {
	$start = strpos($funcSource, 'function cacti_path_is_within(');
	$body = substr($funcSource, $start, 800);
	expect($body)->toContain("DIRECTORY_SEPARATOR === '\\\\'");
	expect($body)->toContain('$resolved      = cacti_normalize_windows_path($resolved);');
	expect($body)->toContain('$base_resolved = cacti_normalize_windows_path($base_resolved);');

	expect(cacti_normalize_windows_path('C:\\Cacti\\RRA\\'))->toBe('c:/cacti/rra')
		->and(cacti_normalize_windows_path('\\\\?\\C:\\Cacti'))->toBe('c:/cacti')
		->and(cacti_normalize_windows_path('\\\\?\\UNC\\Server\\Share'))->toBe('//server/share');
});

// --- index.php uses cacti_path_is_within ---

test('index.php uses cacti_path_is_within for include path validation', function () use ($indexSource) {
	expect($indexSource)->toContain('cacti_path_is_within(');
});

// --- script_server.php include paths ---

test('script_server.php loads a script only from its allowed folders', function () use ($ssSource) {
	if (!function_exists('script_server_path_is_allowed')) {
		cacti_fixture_source_function(__DIR__ . '/../../../../script_server.php', 'script_server_path_is_allowed', '');
	}

	$base = sys_get_temp_dir() . '/cacti_ss_' . bin2hex(random_bytes(6));

	mkdir($base . '/scripts/sub', 0700, true);
	mkdir($base . '/scripts-old');
	touch($base . '/scripts/sub/a.php');
	touch($base . '/scripts-old/a.php');
	touch($base . '/a.php');
	symlink($base . '/a.php', $base . '/scripts/link.php');

	$allowed = function ($path) use ($base) {
		return script_server_path_is_allowed(realpath($base . '/' . $path), array($base . '/scripts'));
	};

	try {
		expect($allowed('scripts/sub/a.php'))->toBeTrue()
			->and($allowed('scripts/../a.php'))->toBeFalse()
			->and($allowed('scripts-old/a.php'))->toBeFalse()
			->and($allowed('scripts/link.php'))->toBeFalse()
			->and($allowed('scripts/missing.php'))->toBeFalse()
			->and($allowed('scripts'))->toBeFalse();
	} finally {
		unlink($base . '/scripts/link.php');
		unlink($base . '/scripts/sub/a.php');
		unlink($base . '/scripts-old/a.php');
		unlink($base . '/a.php');
		rmdir($base . '/scripts/sub');
		rmdir($base . '/scripts');
		rmdir($base . '/scripts-old');
		rmdir($base);
	}

	// the request is refused before the file is loaded
	$check = strpos($ssSource, '$path_ok = script_server_path_is_allowed($real_include, $allowed_roots);');
	$load  = strpos($ssSource, 'include_once($include_file)', (int) $check);

	expect($check)->not->toBeFalse()
		->and(substr($ssSource, $check, 100))->toMatch('/;\s+if \(!\$path_ok\) \{/')
		->and($load)->not->toBeFalse();
});

// --- link.php uses cacti_path_is_within ---

test('link.php confines local content includes to regular files inside include/content', function () use ($linkSource) {
	expect($linkSource)->toContain('cacti_path_is_within($file, $basepath)')
		->and($linkSource)->toContain('is_file($file)')
		->and($linkSource)->not->toContain('substr($file, 0, strlen($basepath)) == $basepath');
});

// --- db_replace redaction ---

test('db_replace redacts snmp_auth_passphrase', function () use ($dbSource) {
	expect($dbSource)->toContain("'snmp_auth_passphrase'");
});

test('db_replace redacts rsa_private_key', function () use ($dbSource) {
	expect($dbSource)->toContain("'rsa_private_key'");
});

test('db_replace redacts secret', function () use ($dbSource) {
	expect($dbSource)->toContain("'secret'");
});

test('db_replace redacts auth_key', function () use ($dbSource) {
	expect($dbSource)->toContain("'auth_key'");
});

test('db_replace redacts priv_key', function () use ($dbSource) {
	expect($dbSource)->toContain("'priv_key'");
});

// --- boost path confinement ---

test('poller_boost rejects cache_directory equal to base_path', function () use ($boostSource) {
	expect($boostSource)->toMatch('/\$normalized_cache\s*===\s*\$normalized_base/');
});

test('poller_boost requires strict subdirectory check', function () use ($boostSource) {
	$start = strpos($boostSource, 'Reject if cache dir IS the base path');
	$block = substr($boostSource, $start, 300);
	// Must have separate equality check AND prefix check
	expect($block)->toContain('$normalized_cache === $normalized_base');
	expect($block)->toContain("\$normalized_base . '/'");
});

// --- package_import tempfile cleanup ---

test('package_import cleans up session tempfile on signature failure', function () use ($importSource) {
	$start = strpos($importSource, 'session_tmpfile');
	expect($start)->not->toBeFalse();

	// The unlink must appear before the exit on signature failure path
	$sig_fail = strpos($importSource, 'package_validate_signature');
	$block = substr($importSource, $sig_fail, 400);
	expect($block)->toContain('@unlink($xmlfile)');
});
