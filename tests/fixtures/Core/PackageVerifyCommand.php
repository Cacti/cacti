<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the --verify option of cli/import_package.php from the checked-in source
 * with a stand-in for CactiPackage.
 */

namespace Cacti\Test\PackageVerifyCommand;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';

function check(bool $condition, string $message) : void {
	if (!$condition) {
		fwrite(STDERR, 'FAIL: ' . $message . "\n");

		exit(1);
	}
}

/** Stand-in that returns the error the current mode sets. */
final class CactiPackage {
	public static function inspect(string $path) : object {
		return (object) ['error' => $GLOBALS['package_error'], 'name' => 'Sample', 'author' => 'Someone', 'version' => '1.3.0'];
	}

	public static function compareWithInstalled(string $path) : object {
		return (object) ['identical' => ['scripts/same.php'], 'different' => ['scripts/old.php'], 'missing' => [], 'refused' => []];
	}
}

$mode  = $argv[1] ?? '';
$probe = ($argv[2] ?? '') === 'probe';

check(in_array($mode, ['trusted', 'untrusted'], true), 'The mode is known');

define('CACTI_PATH_LIBRARY', $root . '/lib');
\cacti_fixture_source_block($root . '/cli/import_package.php', __NAMESPACE__, '~^(require_once\(CACTI_PATH_LIBRARY \. ./CactiPackage\.php.\);)~m');
check(class_exists('\CactiPackage', false), 'The command loads the Package check');

$GLOBALS['package_error'] = $mode === 'trusted' ? null : 'untrusted_key';

// the option ends the command, so the output is checked on the way out
register_shutdown_function(static function () use ($mode, $probe) : void {
	$output = (string) ob_get_clean();

	// exit() skips the slicer's own cleanup
	foreach (array_keys($GLOBALS['cacti_fixture_source_map'] ?? []) as $temporary) {
		if (is_file($temporary)) {
			unlink($temporary);
		}
	}

	check(str_contains($output, 'Package: Sample') && str_contains($output, 'Author:  Someone'), 'The Package is described');
	check(str_contains($output, 'identical scripts/same.php') && str_contains($output, 'different scripts/old.php'), 'The files are compared');
	check(str_contains($output, 'ERROR: The Package can not be imported: untrusted_key') === ($mode === 'untrusted'), 'Only an untrusted Package is an error');
	check(str_contains($output, 'signed with a trusted key') === ($mode === 'trusted'), 'Only a trusted Package is called trusted');

	print "PASS: $mode\n";

	// the command exits 1 for an untrusted Package, which a coverage run would read as a failure
	if ($probe) {
		exit(0);
	}
});

ob_start();

\cacti_fixture_source_block($root . '/cli/import_package.php', __NAMESPACE__, '~\n(\tif \(\$verify_only\) \{.*?\n\t\})\n~s', ['verify_only' => true, 'filename' => 'sample.xml.gz']);

check(false, 'The option ends the command');
