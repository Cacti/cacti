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
 * Source-scan and logic tests for the import_package() path-traversal guard
 * in lib/import.php (GHSA-vp35-4h28-r883).
 *
 * The guard resolves the target directory with realpath() and verifies it
 * falls within CACTI_PATH_BASE/scripts or CACTI_PATH_BASE/resource before
 * allowing any file write.  These tests run that check on a temporary tree.
 */

require_once dirname(__DIR__, 4) . '/lib/import.php';

test('import_package() asks for the destination of every file and rejects a refused one', function () {
	$source = (string) file_get_contents(dirname(__DIR__, 4) . '/lib/import.php');

	expect($source)->toMatch('/\$filename = import_package_file_destination\(\$name\);\s+if \(\$filename === false\) \{[^}]+continue;\s+\}/');
});

function importBoundaryAllowed(string $base, string $name): bool {
	return is_string(import_package_file_destination($name, $base));
}

/*
 * Create a temporary directory tree that mirrors CACTI_PATH_BASE:
 *   $tmp/scripts/
 *   $tmp/resource/
 *   $tmp/webroot/   (must not be reachable by the guard)
 */
function makeTempBase(): string {
	$tmp = sys_get_temp_dir() . '/cacti_import_test_' . bin2hex(random_bytes(4));
	mkdir($tmp . '/scripts',  0755, true);
	mkdir($tmp . '/resource', 0755, true);
	mkdir($tmp . '/webroot',  0755, true);

	return $tmp;
}

function removeTempBase(string $base): void {
	foreach (['scripts', 'resource', 'webroot'] as $dir) {
		$full = $base . "/$dir";

		if (is_dir($full)) {
			rmdir($full);
		}
	}

	if (is_dir($base)) {
		rmdir($base);
	}
}

// --- happy paths ---

test('valid scripts/ path within boundary is allowed', function () {
	$base = makeTempBase();
	expect(importBoundaryAllowed($base, 'scripts/myscript.sh'))->toBeTrue();
	removeTempBase($base);
});

test('valid resource/ path within boundary is allowed', function () {
	$base = makeTempBase();
	expect(importBoundaryAllowed($base, 'resource/host.xml'))->toBeTrue();
	removeTempBase($base);
});

test('new nested scripts/ subdirectory is allowed when its first existing ancestor is in bounds', function () {
	$base = makeTempBase();
	expect(importBoundaryAllowed($base, 'scripts/vendor/foo/bar.sh'))->toBeTrue();
	removeTempBase($base);
});

test('new nested resource/ subdirectory is allowed when its first existing ancestor is in bounds', function () {
	$base = makeTempBase();
	expect(importBoundaryAllowed($base, 'resource/snmp/vendor/query.xml'))->toBeTrue();
	removeTempBase($base);
});

test('trailing slash on scripts/ resolves to directory itself which is within boundary', function () {
	$base = makeTempBase();
	// dirname("$base/scripts/") resolves to $base, so the boundary guard rejects
	// it before any write attempt.
	expect(importBoundaryAllowed($base, 'scripts/'))->toBeFalse();
	removeTempBase($base);
});

// --- path traversal attacks ---

test('traversal from scripts/ via ../ to webroot is blocked', function () {
	$base = makeTempBase();
	// scripts/../../webroot/evil.php; dirname resolves to $base/webroot, not scripts/.
	expect(importBoundaryAllowed($base, 'scripts/../../webroot/evil.php'))->toBeFalse();
	removeTempBase($base);
});

test('traversal from resource/ via ../ to webroot is blocked', function () {
	$base = makeTempBase();
	expect(importBoundaryAllowed($base, 'resource/../../webroot/evil.php'))->toBeFalse();
	removeTempBase($base);
});

test('deep traversal escaping base directory is blocked', function () {
	$base = makeTempBase();
	expect(importBoundaryAllowed($base, 'scripts/../../../etc/passwd'))->toBeFalse();
	removeTempBase($base);
});

test('a name with .. is blocked even when it stays inside the allowed bases', function () {
	$base = makeTempBase();
	expect(importBoundaryAllowed($base, 'scripts/../resource/host.xml'))->toBeFalse();
	removeTempBase($base);
});

test('excessive traversal segments are blocked', function () {
	$base = makeTempBase();
	$name = 'scripts/' . str_repeat('../', 20) . 'evil.php';
	expect(importBoundaryAllowed($base, $name))->toBeFalse();
	removeTempBase($base);
});

// --- edge cases ---

test('null byte in path is blocked', function () {
	$base = makeTempBase();
	// Import hardening rejects NUL before attempting any path resolution.
	$name = "scripts/\x00../evil";
	expect(importBoundaryAllowed($base, $name))->toBeFalse();
	removeTempBase($base);
});

test('empty name is blocked', function () {
	$base = makeTempBase();
	// dirname('') == '.'; realpath('.') resolves to cwd, not under scripts/ or resource/.
	expect(importBoundaryAllowed($base, ''))->toBeFalse();
	removeTempBase($base);
});

test('absolute path embedding scripts/ substring is blocked', function () {
	$base = makeTempBase();
	// $base . "//tmp/scripts/evil.php"; dirname resolves outside the base.
	expect(importBoundaryAllowed($base, '/tmp/scripts/evil.php'))->toBeFalse();
	removeTempBase($base);
});

// --- failure paths ---

test('non-existent nested subdirectory under scripts/ is allowed when it stays within scripts/', function () {
	$base = makeTempBase();
	expect(importBoundaryAllowed($base, 'scripts/does/not/exist/file.php'))->toBeTrue();
	removeTempBase($base);
});

test('non-existent nested subdirectory under resource/ is allowed when it stays within resource/', function () {
	$base = makeTempBase();
	expect(importBoundaryAllowed($base, 'resource/deep/missing/file.xml'))->toBeTrue();
	removeTempBase($base);
});

test('missing scripts/ directory in base causes scripts/ writes to be blocked', function () {
	// Unique random suffix per test run; avoids collisions on parallel/failed cleanup.
	$base = sys_get_temp_dir() . '/cacti_import_noscripts_' . bin2hex(random_bytes(4));
	mkdir($base . '/resource', 0755, true);
	// No scripts/ dir; realpath($base/scripts) returns false; $in_scripts always false.
	expect(importBoundaryAllowed($base, 'scripts/file.sh'))->toBeFalse();
	rmdir($base . '/resource');
	rmdir($base);
});

test('a directory that links outside the allowed bases is blocked', function () {
	$base = makeTempBase();
	symlink($base . '/webroot', $base . '/scripts/out');

	expect(importBoundaryAllowed($base, 'scripts/out/evil.php'))->toBeFalse();

	unlink($base . '/scripts/out');
	removeTempBase($base);
});

test('a file outside scripts and resource is read as a template, not written', function () {
	expect(import_package_file_destination('Sample.xml', sys_get_temp_dir()))->toBeNull();
});
