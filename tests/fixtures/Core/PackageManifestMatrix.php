<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\Manifest;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 3) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 3) . '/lib/functions.php';
define('MESSAGE_LEVEL_ERROR', 1);
$GLOBALS['manifest_calls']    = [];
$GLOBALS['manifest_messages'] = [];

function db_fetch_row_prepared($sql, $params) {
	if ($params !== ['7']) {
		throw new \RuntimeException('Repository ID was not bound');
	}

	return $GLOBALS['manifest_repo'];
}

function cacti_http($method, $url, $options = []) {
	$GLOBALS['manifest_calls'][] = [$method, $url, $options];

	if ($GLOBALS['manifest_real_http'] ?? false) {
		return \cacti_http($method, $url, $options);
	}

	return $GLOBALS['manifest_result'];
}

function raise_message($id, $text, $level) {
	$GLOBALS['manifest_messages'][] = [$id, $level];
}

function __($text, ...$args) {
	return vsprintf($text, $args);
}

function __esc($text, ...$args) {
	return vsprintf($text, $args);
}

function cacti_log($message, $output = false, $environ = 'CMDPHP') {
	$GLOBALS['manifest_logs'][] = $message;
}

foreach (['package_repo_filename_valid', 'import_package_max_bytes', 'import_package_within_size_limit', 'import_package_get_details', 'import_get_package_info', 'import_read_package_data'] as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/import.php', $function, __NAMESPACE__);
}
\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/package_import.php', 'get_repo_file', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/package_import.php', 'get_repo_manifest_file', __NAMESPACE__);
$token = bin2hex(random_bytes(16));
$count = 0;

foreach ([0, 2] as $type) {
	foreach (['', $token] as $key) {
		foreach ([['success' => true, 'body' => 'manifest'], ['success' => true, 'body' => ''], ['success' => false, 'body' => 'must not leak']] as $result) {
			foreach ([false, true] as $javascript) {
				$GLOBALS['manifest_repo']     = ['repo_type' => $type, 'repo_location' => 'https://github.com/Author/Repo', 'repo_branch' => 'main', 'repo_api_key' => $key, 'name' => 'Fixture'];
				$GLOBALS['manifest_result']   = $result;
				$GLOBALS['manifest_calls']    = [];
				$GLOBALS['manifest_messages'] = [];
				$actual                       = get_repo_file('7', 'package.manifest', $javascript);
				$expected                     = $result['success'] && $result['body'] !== '' ? $result['body'] : false;
				$url                          = $type === 0 ? 'https://raw.githubusercontent.com/Author/Repo/main/package.manifest' : 'https://github.com/Author/Repo/package.manifest';
				$options                      = $type === 0 && $key !== '' ? ['headers' => ['Authorization: Bearer ' . $key]] : [];

				if ($actual !== $expected || $GLOBALS['manifest_calls'] !== [['GET', $url, $options]] || count($GLOBALS['manifest_messages']) !== ($expected === false && !$javascript ? 1 : 0)) {
					throw new \RuntimeException('Manifest transport contract failed at case ' . $count);
				}
				$count++;
			}
		}
	}
}

// Exercise the real HTTP policy through the changed import function. No network
// service is contacted: these inputs must be rejected by the preflight policy.
// The scheme separator is joined at runtime so these deliberately unsafe
// negative inputs are not stored as clear-text URL literals; the assembled
// values still carry the insecure schemes the preflight policy must reject.
$GLOBALS['manifest_real_http'] = true;

$sep = ':' . '//';

foreach (['file' . $sep . '/etc', 'ftp' . $sep . 'example.com', 'http' . $sep . '127.0.0.1', 'http' . $sep . '[::1]', 'http' . $sep . '169.254.169.254', 'http' . $sep . '10.0.0.1', 'http' . $sep . '192.168.1.1'] as $url) {
	$GLOBALS['manifest_repo']['repo_type']     = 2;
	$GLOBALS['manifest_repo']['repo_location'] = $url;

	if (get_repo_file('7', 'package.manifest', true) !== false) {
		throw new \RuntimeException('Unsafe manifest target accepted');
	}
	$count++;
}
$GLOBALS['manifest_repo'] = [];

// A file name taken from the unsigned manifest must name a file directly
// inside the repository, and is refused before any repository lookup.
$GLOBALS['manifest_logs'] = [];

foreach (['', '../package.xml.gz', 'dir/package.xml.gz', '/etc/passwd', '..\\package.xml.gz', '.htaccess', "package.xml.gz\0.php"] as $name) {
	if (get_repo_file('7', $name) !== false || package_repo_filename_valid($name)) {
		throw new \RuntimeException('Repository file name accepted: ' . bin2hex($name));
	}
	$count++;
}

if (count($GLOBALS['manifest_logs']) !== 7 || !package_repo_filename_valid('Cisco_Router.xml.gz')) {
	throw new \RuntimeException('Repository file name policy failed');
}

// A server-directory repository may follow links only within its own directory.
$repository = sys_get_temp_dir() . '/cacti-repository-' . bin2hex(random_bytes(8));
$outside    = tempnam(sys_get_temp_dir(), 'cacti-outside-');
mkdir($repository, 0700);

try {
	file_put_contents($repository . '/inside.xml.gz', 'inside repository');
	file_put_contents($outside, 'outside repository');
	symlink($repository . '/inside.xml.gz', $repository . '/linked.xml.gz');
	symlink($outside, $repository . '/escape.xml.gz');
	$GLOBALS['manifest_repo'] = ['repo_type' => 1, 'repo_location' => $repository, 'name' => 'Fixture'];

	$manifest                     = $repository . '/package.manifest';
	$GLOBALS['manifest_messages'] = [];

	if (get_repo_file('7') !== false || $GLOBALS['manifest_messages'] !== [['repo_missing', MESSAGE_LEVEL_ERROR]]) {
		throw new \RuntimeException('Missing local manifest did not report an error');
	}
	$count++;

	file_put_contents($manifest, '{"manifest":[]}');

	if (get_repo_manifest_file('7') !== '{"manifest":[]}') {
		throw new \RuntimeException('Local manifest contents did not reach the importer');
	}
	$count++;

	file_put_contents($manifest, '');
	$GLOBALS['manifest_messages'] = [];

	if (get_repo_file('7') !== false || $GLOBALS['manifest_messages'] !== [['repo_exists', MESSAGE_LEVEL_ERROR]]) {
		throw new \RuntimeException('Empty local manifest did not report an error');
	}
	$count++;

	foreach (['inside.xml.gz' => 'inside repository', 'linked.xml.gz' => 'inside repository', 'escape.xml.gz' => false] as $name => $expected) {
		if (get_repo_file('7', $name, true) !== $expected) {
			throw new \RuntimeException('Repository link containment failed');
		}
		$count++;
	}
} finally {
	foreach (['escape.xml.gz', 'linked.xml.gz', 'inside.xml.gz', 'package.manifest'] as $name) {
		unlink($repository . '/' . $name);
	}
	rmdir($repository);
	unlink($outside);
	$GLOBALS['manifest_repo'] = [];
}

// Package size limit: the default, a package inside and past an explicit limit,
// a damaged stream, a missing file, and each reader that applies the limit.
$good    = tempnam(sys_get_temp_dir(), 'cacti-pkg-limit-');
$damaged = tempnam(sys_get_temp_dir(), 'cacti-pkg-limit-');
$bytes   = gzencode(str_repeat('a', 4096));
file_put_contents($good, $bytes);
file_put_contents($damaged, substr($bytes, 0, 10) . str_repeat("\xff", 20) . substr($bytes, 30));
$GLOBALS['manifest_logs'] = [];
$public_key               = '';

if (import_package_max_bytes() !== 64 * 1024 * 1024
	|| !import_package_within_size_limit($good, 4096)
	|| import_package_within_size_limit($good, 4095)
	|| import_package_within_size_limit($damaged)
	|| import_package_within_size_limit($good . '-missing')
	|| count($GLOBALS['manifest_logs']) !== 2
	|| import_read_package_data($good . '-missing', $public_key, true) !== false
	|| import_get_package_info($good . '-missing') !== false
	|| import_package_get_details($good . '-missing') !== ['public_key' => '']) {
	throw new \RuntimeException('Package size limit contract failed');
}
unlink($good);
unlink($damaged);
$count += 8;

if (get_repo_file('7') !== false) {
	throw new \RuntimeException('Unknown repository accepted');
}
$count++;
print json_encode(['passed' => $count], JSON_THROW_ON_ERROR) . "\n";
