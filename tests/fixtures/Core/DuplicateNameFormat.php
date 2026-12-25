<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs DuplicateNameFormatProbe.php once per page and checks that every name
 * or title format the Duplicate dialogs offer accepts as many characters as
 * the name column in cacti.sql holds. form_continue_confirmation() renders
 * 'width' as the input's maxlength. Prints a JSON verdict and exits 1 on any
 * failure.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/CactiSqlSchema.php';

$pages     = require __DIR__ . '/DuplicateNameFormatPages.php';
$schema    = Cacti\Tests\Helpers\CactiSqlSchema::parse(file_get_contents(dirname(__DIR__, 3) . '/cacti.sql'));
$arguments = ['-d', 'display_errors=stderr'];

if (getenv('CACTI_PR_XDEBUG_EXTENSION')) {
	$arguments = array_merge($arguments, ['-d', 'zend_extension=' . getenv('CACTI_PR_XDEBUG_EXTENSION')]);
}

// run_pr_change_tests.sh collects one coverage file per runner. Each probe
// process writes its own file and the runner merges them into that one.
$coverageFile  = getenv('CACTI_COVERAGE_FILE');
$coverageParts = [];
$environment   = null;

if ($coverageFile !== false && $coverageFile !== '') {
	$environment                = getenv();
	$environment['XDEBUG_MODE'] = 'coverage';
}

$verdict = ['pages' => [], 'failures' => []];

foreach (array_keys($pages) as $index => $page) {
	if ($environment !== null) {
		$coverageParts[]                    = $coverageFile . '.' . $index;
		$environment['CACTI_COVERAGE_FILE'] = $coverageFile . '.' . $index;
	}
	$process = proc_open(array_merge([PHP_BINARY], $arguments, [__DIR__ . '/DuplicateNameFormatProbe.php', $page]), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
	$output  = stream_get_contents($pipes[1]);
	$error   = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$decoded = json_decode((string) $output, true);

	if (proc_close($process) !== 0 || !is_array($decoded)) {
		$verdict['failures'][] = $page . ': the probe failed: ' . trim($error);

		continue;
	}
	$formats = array_values(array_filter($decoded['fields'], static fn (array $field) : bool => preg_match('/^<\w+>/', $field['default']) === 1));

	$verdict['pages'][$page] = $formats;

	if ($formats === []) {
		$verdict['failures'][] = $page . ': no name format was offered';
	}

	$type = $schema[$pages[$page]['table']]['columns']['name']['type'];
	$size = (int) filter_var($type, FILTER_SANITIZE_NUMBER_INT);

	foreach ($formats as $field) {
		if ($field['width'] !== $size) {
			$verdict['failures'][] = $page . ': ' . $field['name'] . ' accepts ' . $field['width'] . " characters, its column is $type";
		}
	}
}

if ($environment !== null) {
	$merged = [];

	foreach ($coverageParts as $part) {
		if (!is_file($part)) {
			continue;
		}

		foreach (json_decode((string) file_get_contents($part), true, 512, JSON_THROW_ON_ERROR) as $file => $entry) {
			$merged[$file]['functions'] = array_merge($merged[$file]['functions'] ?? [], $entry['functions'] ?? []);

			foreach ($entry['lines'] as $line => $hits) {
				$merged[$file]['lines'][$line] = max($hits, $merged[$file]['lines'][$line] ?? -2);
			}
		}
		unlink($part);
	}
	file_put_contents($coverageFile, json_encode($merged, JSON_THROW_ON_ERROR));
}

print json_encode($verdict, JSON_THROW_ON_ERROR) . "\n";

exit($verdict['failures'] === [] ? 0 : 1);
