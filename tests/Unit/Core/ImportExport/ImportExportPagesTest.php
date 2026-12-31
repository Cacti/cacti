<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The import and export pages cannot be included in the test process, so each
 * scenario runs tests/fixtures/Core/ImportExportPages.php in a child process,
 * which loads the page functions from the checked-in source.
 */

test('import and export page scenario passes', function (string $mode): void {
	$pipes   = [];
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/fixtures/Core/ImportExportPages.php', $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	expect(is_resource($process))->toBeTrue();
	$output = stream_get_contents($pipes[1]);
	$errors = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	expect($errors)->toBe('')
		->and(proc_close($process))->toBe(0)
		->and($output)->toContain("PASS: $mode");
})->with([
	'data source profile import result lines' => ['profile-messages'],
	'package key details before verification' => ['public-key-details'],
	'template import result message'          => ['template-import-result'],
	'template preview'                        => ['template-import-preview'],
	'template preview with a damaged object'  => ['template-import-preview-damaged'],
	'template preview dependencies'           => ['template-dependencies'],
	'import column headings'                  => ['import-column-headers'],
	'unreadable uploaded package preview'     => ['package-preview-failure'],
	'unreadable repository package details'   => ['package-details-failure'],
	'repository import of part of a package'  => ['repository-import-selection'],
	'unknown template export type'            => ['export-type'],
	'template export output to the browser'   => ['export-browser'],
	'results of every imported snmp option'   => ['snmp-option-results'],
	'import of other data as snmp options'    => ['snmp-option-other-type'],
	'template temporary directory'            => ['template-temp-directory'],
	'package temporary directory'             => ['package-temp-directory'],
	'package differences link'                => ['package-diff-link'],
	'tree rule import form'                   => ['tree-rule-import-form'],
	'package import option values'            => ['import-flags'],
]);

test('the results of every template file of a package are kept', function (): void {
	$pipes   = [];
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/fixtures/Core/PackageTemplateResults.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	expect(is_resource($process))->toBeTrue();
	$output = stream_get_contents($pipes[1]);
	$errors = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	expect($errors)->toBe('')
		->and(proc_close($process))->toBe(0)
		->and($output)->toContain('PASS: package-results');
});

test('a package is not built when a dependent file is missing', function (): void {
	$pipes   = [];
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/fixtures/Core/PackageMissingFile.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	expect(is_resource($process))->toBeTrue();
	$output = stream_get_contents($pipes[1]);
	$errors = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	expect($errors)->toBe('')
		->and(proc_close($process))->toBe(0)
		->and($output)->toContain('PASS: package-missing-file');
});

test('command line import arguments are handled', function (string $mode): void {
	$pipes   = [];
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/fixtures/Core/CliImportArguments.php', $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	expect(is_resource($process))->toBeTrue();
	$output = stream_get_contents($pipes[1]);
	$errors = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	expect($errors)->toBe('')
		->and(proc_close($process))->toBe(0)
		->and($output)->toContain("PASS: $mode");
})->with([
	'template profile selection' => ['template-profile'],
	'package information'        => ['package-info'],
	'template import result'     => ['template-import-result'],
	'template import failure'    => ['template-import-failure'],
	'template import library'    => ['template-import-library'],
]);

test('the import and export libraries keep their results and encode what they report', function (): void {
	$pipes   = [];
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/fixtures/Core/ImportExportLibraries.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	expect(is_resource($process))->toBeTrue();
	$output = stream_get_contents($pipes[1]);
	$errors = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	expect($errors)->toBe('')
		->and(proc_close($process))->toBe(0)
		->and($output)->toBe("PASS: import-export-libraries (21 checks)\n");
});
