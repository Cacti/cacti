<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

use Cacti\Console\Command\ImportPackageCommand;
use Cacti\Console\Testing\ConsoleTester;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/include/vendor/autoload.php';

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
	check(($arguments['info_only'] ?? false) === true, 'Verification must never run an import');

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
}

$mode  = $argv[1] ?? '';
$probe = ($argv[2] ?? '') === 'probe';

check(in_array($mode, ['trusted', 'untrusted', 'hostile', 'flag', 'info-flag', 'help'], true), 'The mode is known');

$directory = sys_get_temp_dir() . '/cacti-package-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
define('CACTI_PATH_LIBRARY', $directory);
define('POLLER_ID', 1);

foreach (['import.php', 'poller.php', 'utility.php', 'template.php', 'xml.php', 'CactiPackage.php', 'sample.xml.gz'] as $library) {
	touch($directory . '/' . $library);
}

register_shutdown_function(static function () use ($directory) : void {
	foreach (glob($directory . '/*') as $file) {
		unlink($file);
	}

	rmdir($directory);
});

$tester = ConsoleTester::of(new ImportPackageCommand());
$args   = ['package:import', '--filename=' . $directory . '/sample.xml.gz'];

if ($mode === 'help') {
	$run = $tester->run(['package:import', '--help']);
	check($run->status === 0 && str_contains($run->output, '--verify'), 'The help names --verify');
	check(str_contains($run->output, 'Check the signatures'), 'The help describes verification');
	check(str_contains($run->output, 'without importing'), 'The help says verification does not import');
	print "PASS: help\n";

	exit(0);
}

if ($mode === 'info-flag') {
	$run = $tester->run([...$args, '--info']);
	check($run->status === 0 && trim($run->output) === '{"name":"Sample"}', 'The parsed --info option returns package details');
	check(!isset($GLOBALS['inspections']), 'Information alone does not inspect the package');
	print "PASS: info-flag\n";

	exit(0);
}

$GLOBALS['package_error'] = $mode === 'untrusted' ? 'untrusted_key' : null;
$GLOBALS['hostile']       = $mode === 'hostile';

if ($mode === 'flag') {
	$args[] = '--info';
}

$run    = $tester->run([...$args, '--verify']);
$output = $run->output;
check($run->status === ($mode === 'untrusted' ? 1 : 0), 'Incorrect verification status: ' . $run->errors);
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

check(str_contains($run->errors, 'ERROR: The Package can not be imported: untrusted_key') === ($mode === 'untrusted'), 'Only an untrusted Package is an error');
check(str_contains($output, 'signed with a trusted key') === ($mode !== 'untrusted'), 'Only a trusted Package is called trusted');

print "PASS: $mode\n";

exit($probe ? 0 : $run->status);
