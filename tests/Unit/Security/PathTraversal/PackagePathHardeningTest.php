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

/*
 * Tests for hardening of lib/package.php find_paths().
 *
 * Issue #6933: find_paths() accepted any file_exists() path with no check that
 * it falls within CACTI_PATH_BASE, allowing sensitive files to be bundled into
 * exported packages. Fixed with a realpath() boundary check.
 *
 * Issue #6934: str_contains args were reversed in the excluded_basenames loop —
 * str_contains($binary, basename($part)) always returned false. Fixed to
 * str_contains(basename($part), $binary).
 */

use Cacti\Tests\Helpers\PhpSource;

require_once __DIR__ . '/../../../Helpers/PhpSource.php';

function getPackageFindPathsSource(): string {
	$src = file_get_contents(__DIR__ . '/../../../../lib/package.php');
	expect($src)->not->toBeFalse('Failed to read lib/package.php');
	$start = strpos($src, 'function find_paths(');
	expect($start)->not->toBeFalse('find_paths() must exist in lib/package.php');
	$end = strpos($src, "\nfunction ", $start + 1);

	if ($end === false) {
		$end = strlen($src);
	}

	return substr($src, $start, $end - $start);
}

// --- Fix #6934: exact binary exclusion against basename() ---

// No file under scripts/ or resource/ is named like an excluded binary, so the
// rejection half of the exact match stays a text check; the keep half runs below.

test('find_paths binary exclusion does not use reversed str_contains args', function () {
	$source = getPackageFindPathsSource();
	$bad = '/str_contains\s*\(\s*\$binary\s*,\s*basename\s*\(\s*\$part\s*\)\s*\)/';
	expect($source)->not->toMatch($bad, 'str_contains($binary, basename($part)) is reversed — binary is never the haystack');
});

test('find_paths binary exclusion uses exact basename matching against excluded basenames', function () {
	$source = getPackageFindPathsSource();
	$good = '/in_array\s*\(\s*basename\s*\(\s*\$part\s*\)\s*,\s*\$excluded_basenames\s*,\s*true\s*\)/';
	expect($source)->toMatch($good, 'find_paths must use in_array(basename($part), $excluded_basenames, true)');
});

// --- Fix #6933: realpath boundary check ---

require_once __DIR__ . '/../../../../lib/package.php';

/** Run find_paths() on one entry and return the files it accepted and the ones it set aside. */
function package_path_find(string $entry) : array {
	$found = find_paths($entry);

	return [array_column($found['paths'], 'file'), array_column($found['missing_paths'], 'opath')];
}

test('find_paths resolves exported paths with realpath before accepting them', function () {
	// a path that wanders out and back in is accepted as its resolved form
	expect(package_path_find('<path_cacti>/scripts/../scripts/ping.pl'))
		->toBe([[realpath(CACTI_PATH_BASE . '/scripts/ping.pl')], []]);
});

test('find_paths uses a prefix guard to enforce the CACTI_PATH_BASE boundary', function () {
	// an existing file outside the install, reached by traversal or named outright
	foreach (['<path_cacti>/scripts/../../../../../../etc/passwd', '/etc/passwd'] as $entry) {
		expect(package_path_find($entry))->toBe([[], [$entry]], $entry);
	}

	// inside the install but outside scripts/ and resource/
	expect(package_path_find('<path_cacti>/scripts/../include/global.php'))
		->toBe([[], ['<path_cacti>/scripts/../include/global.php']]);

	// The scripts/resource check behind it rejects the same outside paths, so
	// only the source shows the base guard itself is still in place.
	expect(getPackageFindPathsSource())->toMatch('/!\s*str_starts_with\s*\(\s*\$path_prefix\s*,\s*\$base_prefix\s*\)/');
});

test('find_paths rejects paths where realpath returns false', function () {
	// a file that does not exist is never accepted, only reported as missing
	expect(package_path_find('<path_cacti>/scripts/no_such_script.pl'))
		->toBe([[], ['<path_cacti>/scripts/no_such_script.pl']]);

	// realpath() cannot fail for a path file_exists() accepted, so the
	// $real_part === false branch itself is only visible in the source
	expect(PhpSource::functionDefinition((string) file_get_contents(__DIR__ . '/../../../../lib/package.php'), 'find_paths')['code'])
		->toMatch('/\$real_part\s*===\s*false/');
});

test('find_paths string type declaration prevents non-string inputs', function () {
	expect(fn () => find_paths(['<path_cacti>/scripts/ping.pl']))->toThrow(TypeError::class);
});

test('find_paths boundary check uses DIRECTORY_SEPARATOR to prevent prefix collision', function () {
	// A sibling such as <base>-evil would need a directory beside the install,
	// so the separator in both prefixes stays a text check.
	$source = getPackageFindPathsSource();

	expect($source)->toContain('$base_prefix = $real_base . DIRECTORY_SEPARATOR;')
		->toContain('$real_part . DIRECTORY_SEPARATOR');
});

test('find_paths records skipped out-of-bounds files and logs the drop', function () {
	expect(find_paths('<path_cacti>/../outside.xml /etc/passwd')['missing_paths'])
		->toContain(['opath' => '/etc/passwd', 'file' => '/etc/passwd']);

	// the warning goes to cacti_log(), which the unit suite does not capture
	expect(getPackageFindPathsSource())->toContain('Skipping package path outside CACTI_PATH_BASE');
});

test('find_paths keeps a script whose name only contains an excluded binary name', function () {
	// diskfree.sh contains 'sh', and ping.pl and loadavg.pl are perl scripts:
	// only a file named exactly like a binary is left out
	expect(package_path_find('<path_cacti>/scripts/diskfree.sh <path_cacti>/scripts/ping.pl')[0])
		->toBe([realpath(CACTI_PATH_BASE . '/scripts/diskfree.sh'), realpath(CACTI_PATH_BASE . '/scripts/ping.pl')]);
});

// --- inline boundary logic with real temp filesystem ---

/*
 * Replicates the realpath boundary guard from find_paths() so it can be
 * exercised against a real temp filesystem without the Cacti bootstrap.
 */
function findPathsBoundaryAllowed(string $base, string $part): bool {
	$real_base = realpath($base);
	$real_part = realpath($part);

	if ($real_base === false || $real_part === false) {
		return false;
	}

	return strpos($real_part . DIRECTORY_SEPARATOR, $real_base . DIRECTORY_SEPARATOR) === 0;
}

function makeFindPathsTempBase(): string {
	$tmp = sys_get_temp_dir() . '/cacti_fp_test_' . bin2hex(random_bytes(4));
	mkdir($tmp . '/scripts', 0755, true);
	touch($tmp . '/scripts/query.xml');
	return $tmp;
}

function removeFindPathsTempBase(string $base): void {
	if (file_exists($base . '/scripts/query.xml')) {
		unlink($base . '/scripts/query.xml');
	}

	if (is_dir($base . '/scripts')) {
		rmdir($base . '/scripts');
	}

	if (is_dir($base)) {
		rmdir($base);
	}
}

// --- happy path ---

test('find_paths boundary allows valid existing file inside base directory', function () {
	$base = makeFindPathsTempBase();
	$part = $base . '/scripts/query.xml';
	expect(findPathsBoundaryAllowed($base, $part))->toBeTrue();
	removeFindPathsTempBase($base);
});

// --- dotdot paths that canonicalize inside the base ---

test('find_paths boundary allows dotdot path that resolves inside base', function () {
	$base = makeFindPathsTempBase();
	// scripts/../scripts/query.xml resolves to $base/scripts/query.xml — still inside.
	$part = $base . '/scripts/../scripts/query.xml';
	expect(findPathsBoundaryAllowed($base, $part))->toBeTrue();
	removeFindPathsTempBase($base);
});

// --- dotdot paths that canonicalize outside the base ---

test('find_paths boundary blocks dotdot path that resolves outside base', function () {
	$base = makeFindPathsTempBase();
	// scripts/../../etc/passwd escapes the base; realpath resolves to /etc/passwd.
	$part = $base . '/scripts/../../etc/passwd';
	expect(findPathsBoundaryAllowed($base, $part))->toBeFalse();
	removeFindPathsTempBase($base);
});

// --- path exactly equal to the base directory ---

test('find_paths boundary allows path exactly equal to base directory', function () {
	$base = makeFindPathsTempBase();
	// realpath($base) == $real_base; str_starts_with(X . DS, X . DS) is true.
	expect(findPathsBoundaryAllowed($base, $base))->toBeTrue();
	removeFindPathsTempBase($base);
});
