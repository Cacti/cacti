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
 * Source-level and contract tests for XSS and path-traversal advisories.
 *
 * GHSA-6233: Stored XSS in report tree titles (lib/reports.php)
 * GHSA-fwh3: Reflected XSS via rfilter in aggregate_graphs.php
 * GHSA-vp35: Path traversal in package import file write (lib/import.php)
 * GHSA-pr9x: Path traversal in package_import.php read
 * GHSA-mjvw: Path traversal via format_file in reports
 */

require_once __DIR__ . '/../../../Helpers/SourceSlice.php';
require_once __DIR__ . '/../../../../lib/html_utility.php';

$reportsPath         = __DIR__ . '/../../../../lib/reports.php';
$aggregateGraphsPath = __DIR__ . '/../../../../aggregate_graphs.php';
$importPath          = __DIR__ . '/../../../../lib/import.php';
$packageImportPath   = __DIR__ . '/../../../../package_import.php';
$htmlReportsPath     = __DIR__ . '/../../../../lib/html_reports.php';

// ---------------------------------------------------------------------------
// GHSA-6233: Stored XSS in report tree titles
// ---------------------------------------------------------------------------

test('GHSA-6233: reports.php escapes every name it puts into a title', function () use ($reportsPath) {
	$contents = file_get_contents($reportsPath);

	expect($contents)->not->toContain('<h3>$title</h3>');

	// every part that is added to a title is a fixed text or an escaped name
	preg_match_all('/^\s*\$(?:nested_)?title\s*\.?=\s*(.*);$/m', $contents, $matches);

	$parts = array_diff($matches[1], array("''", '$title'));

	expect(count($parts))->toBeGreaterThanOrEqual(5);

	foreach ($parts as $part) {
		expect($part)->toMatch('/^\$title_delimiter \. (?:__\(\'[A-Za-z]+:\'\) \. )?["\'] ["\'] \. html_escape\(\$\w+\)$/');
	}

	// and what is printed is that title
	preg_match_all('/\$outstr \.= "\\\\t+[^"]*\$(\w+)"/', $contents, $matches);

	foreach ($matches[1] as $variable) {
		expect($variable)->toBeIn(array('title', 'nested_title'));
	}
});

test('GHSA-6233: reports.php escapes the report name', function () use ($reportsPath) {
	$contents = file_get_contents($reportsPath);

	expect($contents)->toContain('$outstr .= "\t\t\t\t" . html_escape($report[\'name\']) . PHP_EOL;')
		->and($contents)->not->toMatch('/\$outstr \.=[^;]*(?<!html_escape\()\$report\[\'name\'\]/');
});

// ---------------------------------------------------------------------------
// GHSA-fwh3: Reflected XSS via rfilter in aggregate_graphs.php
// ---------------------------------------------------------------------------

test('GHSA-fwh3: aggregate_graphs.php keeps rfilter inside its value attribute', function () use ($aggregateGraphsPath) {
	$value   = '\' onfocus=\'alert(1)"><b id=injected>';
	$request = $_REQUEST;

	set_request_var('rfilter', $value);
	ob_start();

	try {
		cacti_fixture_source_block($aggregateGraphsPath, 'SecurityXssPathTest', '/(?=<input type=\'text\'[^\n]*id=\'rfilter\')(?:[^\n]*?value=\')<\?php (print .*?;)\s*\?>\'>/');
	} finally {
		$output   = ob_get_clean();
		$_REQUEST = $request;
		unset_request_var('rfilter');
	}

	expect(strpbrk($output, '\'"<>'))->toBeFalse()
		->and(html_entity_decode($output, ENT_QUOTES | ENT_HTML5))->toBe($value);
});

test('GHSA-fwh3: contract: rfilter output in HTML attributes must be escaped', function () use ($aggregateGraphsPath) {
	$contents = file_get_contents($aggregateGraphsPath);

	expect($contents)->not->toMatch('/value=[\'"]<\?php print get_(?:nfilter_|filter_)?request_var\(\'rfilter\'\)/')
		->and($contents)->toContain("value='<?php print html_escape_request_var('rfilter');?>'");
});

// ---------------------------------------------------------------------------
// GHSA-vp35: Path traversal in package import file write (lib/import.php)
// ---------------------------------------------------------------------------

test('GHSA-vp35: str_contains scripts/ prefix check is bypassable with directory traversal', function () {
	// The guard in import.php line 655 accepts any $name that contains the
	// substring 'scripts/'. A crafted name satisfies the check while the
	// resolved path escapes the base directory.
	$name = 'scripts/../../../etc/passwd';

	expect(str_contains($name, 'scripts/'))->toBeTrue();
});

test('GHSA-vp35: traversal payload resolves outside CACTI_PATH_BASE', function () {
	$base     = '/var/www/cacti';
	$name     = 'scripts/../../../etc/passwd';
	$filename = $base . '/' . $name;

	// realpath() would expose the escape; the current code skips this check.
	$resolved = realpath($filename);

	// On a real filesystem the path resolves to /etc/passwd (outside $base).
	// In unit context realpath() returns false for non-existent paths, but
	// the arithmetic remains: stripping the traversal segments leaves a path
	// that does not begin with $base.
	$normalized = implode('/', array_reduce(
		explode('/', $filename),
		function (array $parts, string $seg): array {
			if ($seg === '..') {
				array_pop($parts);
			} elseif ($seg !== '.' && $seg !== '') {
				$parts[] = $seg;
			}

			return $parts;
		},
		[]
	));

	expect(str_starts_with('/' . $normalized, $base . '/'))->toBeFalse();
});

test('GHSA-vp35: contract — import file paths are validated with validate_relative_path_within', function () use ($importPath) {
	$contents = file_get_contents($importPath);

	// The fix must validate the path before writing.
	expect($contents)->toContain('validate_relative_path_within');
});

// ---------------------------------------------------------------------------
// GHSA-pr9x: Path traversal in package_import.php read
// ---------------------------------------------------------------------------

test('GHSA-pr9x: package_import.php validates filename with validate_relative_path_within', function () use ($packageImportPath) {
	$contents = file_get_contents($packageImportPath);

	// The fix validates the name the package lists for the requested file before reading.
	expect($contents)->toContain('$validated_path = validate_relative_path_within($listed_name, $config[\'base_path\']);');
	// The old unvalidated file_get_contents must use the validated path.
	expect($contents)->toContain('file_get_contents($validated_path)');
});

// ---------------------------------------------------------------------------
// GHSA-mjvw: Path traversal via format_file in reports
// ---------------------------------------------------------------------------

test('GHSA-mjvw: html_reports.php saves format_file with basename() validation', function () use ($htmlReportsPath) {
	$contents = file_get_contents($htmlReportsPath);

	// The fix applies basename() to strip directory traversal.
	expect($contents)->toContain("\$save['format_file']   = basename(get_nfilter_request_var('format_file'));");
	// The old unvalidated assignment must not exist.
	expect($contents)->not->toMatch('/\$save\[\'format_file\'\]\s*=\s*+(?!basename\()/');
});

test('GHSA-mjvw: a traversal format_file resolves outside CACTI_PATH_FORMATS', function () {
	// reports_load_format_file() prepends CACTI_PATH_FORMATS without
	// sanitizing the stored value, so a stored traversal sequence escapes
	// the formats directory at read time.
	$formatsDir  = '/var/www/cacti/formats';
	$formatFile  = '../../include/config.php';
	$resolved    = $formatsDir . '/' . $formatFile;

	$normalized = implode('/', array_reduce(
		explode('/', $resolved),
		function (array $parts, string $seg): array {
			if ($seg === '..') {
				array_pop($parts);
			} elseif ($seg !== '.' && $seg !== '') {
				$parts[] = $seg;
			}

			return $parts;
		},
		[]
	));

	expect(str_starts_with('/' . $normalized, $formatsDir . '/'))->toBeFalse();
});
