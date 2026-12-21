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

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function import_package(string $xmlfile, mixed ...$arguments) : mixed {
	return ['name' => 'Sample'];
}

/** Stand-in that returns the error the current mode sets, and counts the Package reads. */
final class CactiPackage {
	public static function inspect(string $path) : object {
		$GLOBALS['inspections'] = ($GLOBALS['inspections'] ?? 0) + 1;

		if ($GLOBALS['hostile'] ?? false) {
			// A Package is untrusted input: its text can carry terminal control sequences,
			// and bidi or zero-width characters that make one name look like another.
			$hostile = ['name' => "Sam\e[2J\e]0;owned\x07ple\u{200b}", 'author' => "Some\r\none\u{009b}31m\u{feff}", 'version' => "1.3.0\x7f\u{2066}"];
			// Text that is not UTF-8 must not become a bidi override or a CSI once a control byte is gone.
			$hostile['author'] .= "\xe2\x01\x80\xae\xc2\x01\x9b";

			return (object) (['error' => $GLOBALS['package_error'], 'files' => []] + $hostile);
		}

		return (object) ['error' => $GLOBALS['package_error'], 'name' => 'Sample', 'author' => 'Someone', 'version' => '1.3.0', 'files' => []];
	}

	public static function compareInspected(object $package) : object {
		if ($GLOBALS['hostile'] ?? false) {
			return (object) ['identical' => ["scripts/same\e[8m.php"], 'different' => ["scripts/\u{009b}1Aold\u{202e}php.txt", "scripts/\u{200f}a\u{2069}b.php"], 'missing' => [], 'refused' => []];
		}

		return (object) ['identical' => ['scripts/same.php'], 'different' => ['scripts/old.php'], 'missing' => [], 'refused' => []];
	}

	public static function compareWithInstalled(string $path) : object {
		return self::compareInspected(self::inspect($path));
	}
}

$mode  = $argv[1] ?? '';
$probe = ($argv[2] ?? '') === 'probe';

check(in_array($mode, ['trusted', 'untrusted', 'hostile', 'flag', 'info-flag', 'help'], true), 'The mode is known');

define('CACTI_PATH_LIBRARY', $root . '/lib');
\cacti_fixture_source_block($root . '/cli/import_package.php', __NAMESPACE__, '~^(require_once\(CACTI_PATH_LIBRARY \. ./CactiPackage\.php.\);)~m');
check(class_exists('\CactiPackage', false), 'The command loads the Package check');

if (in_array($mode, ['flag', 'info-flag'], true)) {
	$GLOBALS['package_error'] = null;
	$info_file                = $mode === 'info-flag' ? tempnam(sys_get_temp_dir(), 'cacti-package-info-') : null;
	register_shutdown_function(static function () use ($mode, $info_file) : void {
		$output = (string) ob_get_clean();

		if ($info_file !== null && is_file($info_file)) {
			unlink($info_file);
		}

		foreach (array_keys($GLOBALS['cacti_fixture_source_map'] ?? []) as $temporary) {
			if (is_file($temporary)) {
				unlink($temporary);
			}
		}

		if ($mode === 'flag') {
			check(str_contains($output, 'Package: Sample'), 'The parsed --verify option reaches Package inspection');
			check(str_contains($output, 'signed with a trusted key'), 'The parsed --verify option verifies the Package');
		} else {
			check($output === '{"name":"Sample"}', 'The parsed --info option returns package details');
		}

		print "PASS: $mode\n";
		exit(0);
	});
	ob_start();

	\cacti_fixture_source_block($root . '/cli/import_package.php', __NAMESPACE__, '~\n(if \(cacti_sizeof\(\$parms\)\) \{.*?\n\})~s', [
		'parms'    => $mode === 'flag' ? ['--verify'] : ['--filename=' . $info_file, '--info'],
		'filename' => $info_file ?? 'sample.xml.gz',
	]);

	check(false, 'The import option exits after running');
}

if ($mode === 'help') {
	function display_version() : void {
		print 'Cacti Import Template Utility, Version fixture, 2004-2026' . PHP_EOL;
	}

	\cacti_fixture_source_function($root . '/cli/import_package.php', 'display_help', __NAMESPACE__);
	ob_start();
	display_help();
	$output = (string) ob_get_clean();

	check(str_contains($output, 'usage: import_package.php --filename=[filename] [--info] [--verify]'), 'The usage names --verify');
	check(str_contains($output, '    --verify          Check the signatures and the key'), 'The help describes verification');
	check(str_contains($output, '                      the installed ones, do not import'), 'The help says verification does not import');
	print "PASS: help\n";

	exit(0);
}

$GLOBALS['package_error'] = $mode === 'untrusted' ? 'untrusted_key' : null;
$GLOBALS['hostile']       = $mode === 'hostile';

// the option ends the command, so the output is checked on the way out
register_shutdown_function(static function () use ($mode, $probe) : void {
	$output = (string) ob_get_clean();

	// exit() skips the slicer's own cleanup
	foreach (array_keys($GLOBALS['cacti_fixture_source_map'] ?? []) as $temporary) {
		if (is_file($temporary)) {
			unlink($temporary);
		}
	}

	check(($GLOBALS['inspections'] ?? 0) === 1, 'The Package is read once');
	check(preg_match('/[\x00-\x09\x0b-\x1f\x7f\x{0080}-\x{009f}\x{200b}-\x{200f}\x{202a}-\x{202e}\x{2066}-\x{2069}\x{feff}]/u', $output) === 0,
		'Text from the Package reaches the terminal without control, bidi or zero-width characters');

	if ($mode === 'hostile') {
		check(str_contains($output, 'Package: Sam[2J]0;ownedple') && str_contains($output, 'Author:  Someone31m'), 'The Package is described without its controls');
		check(str_contains($output, 'Version: 1.3.0' . PHP_EOL), 'The version is described without its controls');
		check(str_contains($output, 'identical scripts/same[8m.php') && str_contains($output, 'different scripts/1Aoldphp.txt')
		&& str_contains($output, 'different scripts/ab.php'), 'The file names are listed without their controls');
	} else {
		check(str_contains($output, 'Package: Sample') && str_contains($output, 'Author:  Someone'), 'The Package is described');
		check(str_contains($output, 'identical scripts/same.php') && str_contains($output, 'different scripts/old.php'), 'The files are compared');
	}

	check(str_contains($output, 'ERROR: The Package can not be imported: untrusted_key') === ($mode === 'untrusted'), 'Only an untrusted Package is an error');
	check(str_contains($output, 'signed with a trusted key') === ($mode !== 'untrusted'), 'Only a trusted Package is called trusted');

	print "PASS: $mode\n";

	// the command exits 1 for an untrusted Package, which a coverage run would read as a failure
	if ($probe) {
		exit(0);
	}
});

ob_start();

\cacti_fixture_source_block($root . '/cli/import_package.php', __NAMESPACE__, '~\n(\tif \(\$verify_only\) \{.*?\n\t\})\n~s', ['verify_only' => true, 'filename' => 'sample.xml.gz']);

check(false, 'The option ends the command');
