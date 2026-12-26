<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * GHSA-5x27-wqpm-m24v: reports.php's format_file value was written verbatim
 * into reports.format_file and later concatenated onto CACTI_PATH_FORMATS in
 * reports_load_format_file() without a directory component check, letting a
 * traversal sequence (e.g. ../../../../etc/passwd) escape the formats
 * directory and read arbitrary files the web user could access. 1.2.x
 * already fixed the same sink under GHSA-g37j-39f4-6r4j/GHSA-mjvw-mhj5-9jcj;
 * develop had lost the guard. The fix confines the value with basename() at
 * both the save site (lib/html_reports.php) and the load site
 * (lib/reports.php), rejecting a bare '.'/'..'/empty result at the load site.
 */

require_once __DIR__ . '/../../../../lib/reports.php';

$htmlReportsSource = file_get_contents(__DIR__ . '/../../../../lib/html_reports.php');

test('GHSA-5x27: reports_load_format_file confines the value to a bare filename', function () {
	// README.md sits one level above the formats directory; a traversal that
	// reached it would load its text as the report format
	expect(CACTI_PATH_FORMATS . '/../README.md')->toBeFile();

	foreach (['../README.md', '../../../../formats/../README.md', CACTI_PATH_BASE . '/README.md'] as $payload) {
		$output = 'untouched';

		expect(reports_load_format_file($payload, $output))->toBeFalse($payload)
			->and($output)->not->toContain('Cacti', $payload);
	}

	// a directory component is stripped, so the bare name still loads from the formats directory
	$output = '';

	expect(reports_load_format_file('../../somewhere/else/default.format', $output))->toBeTrue()
		->and($output)->toBe((function () : string {
			$plain = '';

			reports_load_format_file('default.format', $plain);

			return $plain;
		})());
});

test('GHSA-5x27: reports_load_format_file rejects a traversal-only result before any file IO', function () {
	foreach (['..', '.', 'formats/..', '../.', '/'] as $payload) {
		$output = 'untouched';

		// the early return leaves $output as it was, so no file was read
		expect(reports_load_format_file($payload, $output))->toBeFalse($payload)
			->and($output)->toBe('untouched', $payload);
	}
});

// reports_form_save() needs a request and a database, so the save site stays a text check
test('GHSA-5x27: the save path confines format_file to a bare filename before it reaches the database', function () use ($htmlReportsSource) {
	expect($htmlReportsSource)->toContain("\$save['format_file']   = basename((string) (\$post['format_file'] ?? ''));");
});

test('GHSA-5x27: a traversal payload resolves to a harmless bare filename', function () {
	$payload = '../../../../../../etc/passwd';

	expect(basename($payload))->toBe('passwd');
});
