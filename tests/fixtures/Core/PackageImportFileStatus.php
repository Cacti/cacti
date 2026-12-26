<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\PackageImportStatus;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';

define('CACTI_PATH_BASE', $root);

function __(string $value) : string {
	return $value;
}

function cacti_log(string $message, bool $output = false, string $type = '', int $level = 0) : void {
	$GLOBALS['messages'][] = $message;
}

// Model the two filesystem responses without placing package files in the checkout.
function function_exists(string $name) : bool {
	return $name !== 'posix_geteuid' && \function_exists($name);
}

function is_link(string $filename) : bool {
	return $filename === CACTI_PATH_BASE . '/scripts/sample.txt';
}

function mkdir(string $directory, int $permissions, bool $recursive = false) : bool {
	return false;
}

function import_read_package_data(string $file, mixed &$key, bool $preview) : array {
	$key = $GLOBALS['key'];

	return ['files' => ['file' => [[
		'name' => $GLOBALS['package_name'], 'filesignature' => base64_encode($GLOBALS['signature']), 'data' => base64_encode('sample')
	]]]];
}

foreach (['import_public_key_meets_minimum', 'import_write_blocked_by_symlink', 'import_package_file_destination', 'import_package'] as $function) {
	\cacti_fixture_source_function($root . '/lib/import.php', $function, __NAMESPACE__);
}
define('IMPORT_PACKAGE_KEY_MIN_BITS', 2048);
$private                 = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$GLOBALS['key']          = openssl_pkey_get_details($private)['key'];
$GLOBALS['package_name'] = 'scripts/sample.txt';

if (!openssl_sign('sample', $GLOBALS['signature'], $private, OPENSSL_ALGO_SHA256)) {
	throw new \RuntimeException('Cannot sign sample data');
}

if (import_write_blocked_by_symlink($root . '/scripts/regular.txt', 'scripts/regular.txt')) {
	throw new \RuntimeException('A regular file should pass the package destination check');
}
$result = import_package('fixture.xml', limitex: false);

if ($result[1] !== ['scripts/sample.txt' => 'rejected']) {
	throw new \RuntimeException('The import did not report the blocked file');
}

$GLOBALS['package_name'] = 'scripts/../../escape.php';
$GLOBALS['messages']     = [];
$result                  = import_package('fixture.xml', limitex: false);

if ($result[1] !== ['scripts/../../escape.php' => 'rejected']
	|| !in_array('FATAL: Package file destination outside allowed boundaries: scripts/../../escape.php', $GLOBALS['messages'], true)) {
	throw new \RuntimeException('The import did not reject and log a destination outside the allowed directories');
}

$GLOBALS['messages'] = [];
\cacti_fixture_source_function($root . '/lib/package.php', 'package_private_tmpdir', __NAMESPACE__);
$_SESSION  = [];
$directory = package_private_tmpdir();

if ($directory !== '' || $GLOBALS['messages'] !== ['ERROR: Unable to create private package temporary directory']) {
	throw new \RuntimeException('Workspace creation failure did not reach the import log');
}

\cacti_fixture_source_function($root . '/lib/package.php', 'package_tmpdir_is_private', __NAMESPACE__);

if (!package_tmpdir_is_private($root) || package_tmpdir_is_private($directory)) {
	throw new \RuntimeException('A system without POSIX must still require an existing directory');
}

$GLOBALS['messages'] = [];
define(__NAMESPACE__ . '\\CACTI_PATH_BASE', __FILE__ . '/unavailable');
\cacti_fixture_source_function($root . '/lib/package.php', 'find_paths', __NAMESPACE__);

if (find_paths('<path_cacti>/scripts/sample.txt') !== ['paths' => [], 'missing_paths' => []]
	|| $GLOBALS['messages'] !== ['WARNING: Unable to resolve CACTI_PATH_BASE in find_paths()']) {
	throw new \RuntimeException('An unavailable Cacti root did not stop dependency discovery');
}

print "PASS: package import reports an unavailable destination and workspace\n";
