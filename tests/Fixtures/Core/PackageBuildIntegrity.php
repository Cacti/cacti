<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Builds packages with lib/package.php and reads them back with lib/import.php.
 * Run one case by name; it prints PASS or throws.
 */

$root = dirname(__DIR__, 3);
$case = $argv[1] ?? 'all';

$GLOBALS['cacti_fixture_contract'] = [
	'name'      => 'package-build-integrity', 'complete' => false, 'assertions' => 0,
	'producers' => ['tests/Fixtures/Core/PackageBuildIntegrity.php', 'tests/Helpers/RequestCoverage.php'],
];

if (getenv('CACTI_COVERAGE_FILE')) {
	require $root . '/tests/Helpers/FixtureCoverage.php';
} else {
	require $root . '/tests/Helpers/RequestCoverage.php';
}

$work = sys_get_temp_dir() . '/cacti-build-' . bin2hex(random_bytes(8));
$pki  = $work . '/pki';
$tmp  = $work . '/tmp';

if (!mkdir($pki, 0700, true) || !mkdir($tmp, 0700, true)) {
	throw new RuntimeException('Cannot create disposable packaging directory');
}

putenv('TMPDIR=' . $tmp);

define('CACTI_PATH_BASE', $root);
define('CACTI_PATH_LIBRARY', $root . '/lib');
define('CACTI_PATH_PKI', $pki);
define('CACTI_SERVER_OS', 'unix');
define('CACTI_WEB', false);
require $root . '/include/global_constants.php';
$config       = [OPTIONS_CLI => ['log_validation' => '', 'log_destination' => '2', 'log_verbosity' => '1', 'path_cactilog' => $work . '/cacti.log']];
$package_file = '';
$_SESSION     = [];
require $root . '/lib/functions.php';
require $root . '/lib/html_utility.php';
require $root . '/lib/xml.php';
require $root . '/lib/package_key_writer.php';
require $root . '/lib/package.php';
require $root . '/lib/import.php';

function __(string $text, mixed ...$arguments) : string {
	return $arguments === [] ? $text : vsprintf($text, $arguments);
}

function html_escape(mixed $text) : string {
	return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}

function check(bool $ok, string $message) : void {
	if (!$ok) {
		throw new RuntimeException($message);
	}

	$GLOBALS['cacti_fixture_contract']['assertions']++;
}

function write_keys(string $pki) : void {
	$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

	if ($key === false || !openssl_pkey_export_to_file($key, $pki . '/package.key')) {
		throw new RuntimeException('Cannot create disposable signing key');
	}

	file_put_contents($pki . '/package.pem', openssl_pkey_get_details($key)['key']);
}

function remove_tree(string $path) : void {
	if (is_link($path) || is_file($path)) {
		unlink($path);

		return;
	}

	foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
		remove_tree($path . '/' . $entry);
	}

	rmdir($path);
}

$fields = ['name', 'author', 'homepage', 'email', 'description', 'class', 'tags', 'installation', 'version', 'copyright'];
$text   = 'R&D <b>"UPS"</b> \'&amp;\' a && b';
$cases  = [];

$cases['metadata'] = function () use ($fields, $text) : void {
	$template = '<cacti><fixture>bytes</fixture></cacti>';
	$info     = array_fill_keys($fields, $text);
	$files    = [];
	$debug    = '';
	$key      = '';

	check(package_template($template, $info, $files, $debug), 'Package was not built: ' . $debug);

	$details = import_package_get_details($GLOBALS['package_file']);
	check($details['public_key_name'] === $text, 'The package lost the literal signer name');
	$data = import_read_package_data($GLOBALS['package_file'], $key, true);

	check(is_array($data), 'The importer could not read the package that was built');

	foreach ($fields as $field) {
		check($data['info'][$field] === $text, "Package field $field changed: " . var_export($data['info'][$field], true));
	}
};

$cases['no-author'] = function () : void {
	$template = '<cacti/>';
	$info     = ['name' => 'No Author'];
	$files    = [];
	$debug    = '';

	set_error_handler(function (int $level, string $message) : bool {
		throw new RuntimeException('Unexpected warning: ' . $message);
	});

	try {
		check(package_template($template, $info, $files, $debug), 'Package was not built: ' . $debug);
	} finally {
		restore_error_handler();
	}
};

$cases['small-files'] = function () use ($work) : void {
	$template = '<cacti/>';
	$info     = ['name' => 'Small Files', 'author' => 'Fixture'];
	$debug    = '';
	$files    = [];

	foreach (['empty' => '', 'zero' => '0'] as $name => $bytes) {
		file_put_contents($work . '/' . $name, $bytes);
		$files[] = ['file' => $work . '/' . $name, 'opath' => '<path_cacti>/scripts/A&B'];
	}

	check(package_template($template, $info, $files, $debug), 'Package was not built: ' . $debug);

	$document = simplexml_load_string((string) gzdecode((string) file_get_contents($GLOBALS['package_file'])));
	$public   = file_get_contents(CACTI_PATH_PKI . '/package.pem');

	foreach (['', '0'] as $index => $bytes) {
		$file = $document->files->file[$index];
		$data = base64_decode((string) $file->data, true);

		check((string) $file->opath === '<path_cacti>/scripts/A&B', 'Original path changed');
		check($data === $bytes, 'A small file changed in the package');
		check(openssl_verify($data, base64_decode((string) $file->filesignature, true), $public, OPENSSL_ALGO_SHA256) === 1, 'A small file failed its signature');
	}
};

$cases['no-xml-copy'] = function () : void {
	$template = '<cacti/>';
	$info     = ['name' => 'Memory'];
	$files    = [];
	$debug    = '';
	$path     = package_private_tmpdir() . '/Memory.xml';
	file_put_contents($path, 'keep');
	check(package_template($template, $info, $files, $debug), 'Could not package template from memory');
	check(is_file($path) && file_get_contents($path) === 'keep', 'Packaging replaced the unrelated XML file');
};

$cases['directory'] = function () : void {
	$result = find_paths('perl -I <path_cacti>/scripts <path_cacti>/scripts/ss_host_disk.php');

	check(count($result['paths']) === 1 && basename($result['paths'][0]['file']) === 'ss_host_disk.php', 'A directory was accepted as a package file');
};

$cases['no-key'] = function () : void {
	file_put_contents(CACTI_PATH_PKI . '/package.key', 'invalid');
	$template = '<cacti/>';
	$info     = ['name' => 'Bad Key', 'author' => 'Fixture'];
	$files    = [];
	$debug    = '';
	check(@package_template($template, $info, $files, $debug) === false, 'A package was signed with a broken key');
	check(str_contains($debug, 'Could not sign:'), 'The caller was not told signing failed');
	check(!file_exists($files['template']['file']) && $GLOBALS['package_file'] === '', 'A failed signature left a package or template behind');

	unlink(CACTI_PATH_PKI . '/package.key');
	unlink(CACTI_PATH_PKI . '/package.pem');

	$template = '<cacti/>';
	$info     = ['name' => 'No Key', 'author' => 'Fixture'];
	$files    = [];
	$debug    = '';

	ob_start();
	$built  = package_template($template, $info, $files, $debug);
	$output = ob_get_clean();

	check($built === false, 'A package was built without a key');
	check($output === '', 'A missing key was printed into the response');
	check(str_contains($debug, 'genkey.php'), 'The caller was not told how to create a key');
};

$cases['full-disk'] = function () : void {
	if (!file_exists('/dev/full')) {
		check(true, '');

		return;
	}

	$template = str_repeat('x', 200000);
	$info     = ['name' => 'Full', 'author' => 'Fixture'];

	$target                  = 'Full.xml.gz';
	$files                   = [];
	$debug                   = '';
	$GLOBALS['package_file'] = '';
	$directory               = package_private_tmpdir();
	symlink('/dev/full', $directory . '/' . $target);

	check(@package_template($template, $info, $files, $debug) === false, "A short write to $target was reported as success");
	check($GLOBALS['package_file'] === '', 'An incomplete package was offered for download');
	check(!is_link($directory . '/' . $target), 'The incomplete file was left behind');
};

$cases['workspace'] = function () use ($work) : void {
	$first   = package_private_tmpdir();
	$foreign = $work . '/foreign';
	mkdir($foreign, 0755);
	rmdir($first);
	symlink($foreign, $first);

	$second = package_private_tmpdir();

	check($second !== $first && is_dir($second) && !is_link($second), 'A linked workspace was reused');
	check((fileperms($foreign) & 0777) === 0755, 'The mode of an unrelated directory was changed');
	check(package_private_tmpdir() === $second, 'The replacement workspace was not kept for the session');

	if (posix_geteuid() === 0) {
		chown($second, 65534);
		check(package_private_tmpdir() !== $second, 'A workspace owned by another account was reused');
	}
};

$cases['metadata-store'] = function () use ($fields) : void {
	$hash = str_repeat('a', 32);
	$info = array_fill_keys($fields, 'x');

	// An empty file is what an interrupted first run leaves behind.
	touch(CACTI_PATH_PKI . '/package.db');
	check(save_packager_metadata($hash, $info), 'An empty metadata store was not initialised');

	$saved = get_packager_metadata($hash);
	check(is_array($saved) && $saved['author'] === 'x', 'Stored metadata was not returned');

	// A readable database with missing columns fails at statement preparation.
	unlink(CACTI_PATH_PKI . '/package.db');
	$db = new SQLite3(CACTI_PATH_PKI . '/package.db');
	$db->exec('CREATE TABLE package (name TEXT)');
	$db->close();
	check(@save_packager_metadata($hash, $info) === false, 'An incomplete metadata table was reported as saved');
	check(@get_packager_metadata($hash) === false, 'An incomplete metadata table returned data');

	file_put_contents(CACTI_PATH_PKI . '/package.db', str_repeat('not a database', 100));
	check(@save_packager_metadata($hash, $info) === false, 'A damaged metadata store was reported as saved');
	check(@get_packager_metadata($hash) === false, 'A damaged metadata store returned data');

	// A path that cannot be opened makes the SQLite3 constructor throw
	unlink(CACTI_PATH_PKI . '/package.db');
	mkdir(CACTI_PATH_PKI . '/package.db');
	check(save_packager_metadata($hash, $info) === false, 'A metadata store that cannot be opened was reported as saved');

	remove_tree(CACTI_PATH_PKI);
	check(save_packager_metadata($hash, $info) === false, 'A missing key directory was reported as saved');
	check(get_packager_metadata($hash) === false, 'A missing key directory returned data');
};

$cases['author-info'] = function () : void {
	foreach (['Smith (ACME)', 'Wow!', 'Roe & Co', 'O\'Neil', 'Tom; Jerry', 'say "hi"', 'https://example.com/?a=1&b=2'] as $value) {
		file_put_contents(CACTI_PATH_PKI . '/package.info', package_key_info_file($value, $value, 'mail@example.com'));

		check(check_get_author_info() === ['author' => $value, 'homepage' => $value, 'email' => 'mail@example.com'], 'Author details changed: ' . $value);
	}

	// Files written before the values were quoted
	file_put_contents(CACTI_PATH_PKI . '/package.info', "[info]\nauthor = Smith (ACME)\nhomepage = h\nemail = e\n");
	check(check_get_author_info()['author'] === 'Smith (ACME)', 'An existing author file was not readable');

	file_put_contents(CACTI_PATH_PKI . '/package.info', "unrelated\n");
	ob_start();
	$info = check_get_author_info();
	ob_end_clean();
	check($info === false, 'A file without author details was accepted');
};

$cases['no-workspace'] = function () use ($work, $root) : void {
	$template = '<cacti/>';
	$info     = ['name' => 'Missing'];
	$files    = [];
	$debug    = '';

	// Deny creation of new siblings of the fixture directory, even as root.
	$allowed = [$work, $root];

	foreach (['CACTI_COVERAGE_FILE', 'CACTI_PR_RAW_COVERAGE'] as $variable) {
		if ($path = getenv($variable)) {
			$allowed[] = $variable === 'CACTI_COVERAGE_FILE' ? dirname($path) : $path;
		}
	}

	check(ini_set('open_basedir', implode(PATH_SEPARATOR, $allowed)) !== false, 'Cannot restrict temporary writes');
	set_error_handler(static function (int $level, string $message) : bool {
		if ($level & error_reporting()) {
			throw new RuntimeException($message);
		}

		return false;
	});

	try {
		check(package_template($template, $info, $files, $debug) === false, 'No workspace was available');
		check(str_contains($debug, 'temporary directory'), 'Missing workspace was not reported');
		check(package_private_tmpdir() === '', 'Returned a nonexistent package path');
	} finally {
		restore_error_handler();
	}
};

if (!isset($cases[$case]) && $case !== 'all') {
	throw new RuntimeException('Unknown case ' . $case);
}

$passed = [];

try {
	foreach ($cases as $name => $run) {
		if ($case === 'all' || $case === $name) {
			if (is_dir($pki)) {
				remove_tree($pki);
			}

			mkdir($pki, 0700);
			write_keys($pki);
			$_SESSION = [];
			$run();
			$passed[] = "PASS: $name\n";
		}
	}

	// Printed last: the package code changes an ini setting that output would lock
	print implode('', $passed);

	$GLOBALS['cacti_fixture_contract']['complete'] = true;
} finally {
	remove_tree($work);
}
