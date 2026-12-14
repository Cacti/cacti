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
 * Requires line coverage of the PHP lines a plugin branch adds or changes.
 *
 * Whole-file coverage is not a useful gate for a plugin: most of it only runs
 * inside a live Cacti. What a reviewer needs is whether the changed lines are
 * exercised. Run it from the plugin's repository:
 *
 *   php patch-coverage.php <clover.xml> <base-ref> <minimum-percent> [<unmeasured-file>...]
 *
 * A changed production file that is absent from the Clover report fails the
 * check unless it is listed as unmeasured, for example a web entry point that
 * a unit process cannot load. Files under tests/ and vendor/ are not counted.
 *
 * Exits 1 when coverage is below the minimum or a changed file is unmeasured,
 * and 2 on bad input, a missing report or a git failure.
 */

/**
 * @return array<string, array<int, true>> changed line numbers by repository-relative path
 */
function patch_coverage_changed_lines(string $base_ref) : array {
	$output = [];
	$status = 0;

	// git would read a leading dash as an option
	if ($base_ref === '' || $base_ref[0] === '-') {
		throw new RuntimeException('Invalid base ref ' . $base_ref);
	}

	exec('git diff --no-ext-diff --no-textconv --unified=0 --no-color --diff-filter=AMR ' . escapeshellarg($base_ref . '...HEAD') . ' -- "*.php" 2>&1', $output, $status);

	if ($status !== 0) {
		throw new RuntimeException('git diff failed: ' . implode("\n", $output));
	}

	$changed = [];
	$file    = null;

	foreach ($output as $line) {
		if (str_starts_with($line, '+++ ')) {
			$file = str_starts_with($line, '+++ b/') ? substr($line, 6) : null;

			if ($file !== null && preg_match('#^(tests|vendor)/#', $file)) {
				$file = null;
			}

			if ($file !== null) {
				$changed[$file] = [];
			}
		} elseif ($file !== null && str_starts_with($line, '@@') && preg_match('/\+(\d+)(?:,(\d+))?/', $line, $match)) {
			$start = (int) $match[1];
			$count = isset($match[2]) ? (int) $match[2] : 1;

			for ($i = 0; $i < $count; $i++) {
				$changed[$file][$start + $i] = true;
			}
		}
	}

	return array_filter($changed);
}

/**
 * @param array<string, array<int, true>> $changed
 * @param list<string>                    $unmeasured_allowed
 *
 * @return array{covered: int, total: int, missing: list<string>, unmeasured: list<string>, failures: list<string>}
 */
function patch_coverage_evaluate(SimpleXMLElement $clover, array $changed, float $minimum, array $unmeasured_allowed) : array {
	$covered  = 0;
	$total    = 0;
	$missing  = [];
	$measured = [];

	foreach ($clover->xpath('//file') as $file) {
		$path     = str_replace('\\', '/', (string) $file['name']);
		$relative = null;

		// the longest matching changed path, so that functions.php does not claim includes/functions.php
		foreach (array_keys($changed) as $candidate) {
			if (($path === $candidate || str_ends_with($path, '/' . $candidate)) && ($relative === null || strlen($candidate) > strlen($relative))) {
				$relative = $candidate;
			}
		}

		if ($relative === null) {
			continue;
		}

		$measured[$relative] = true;

		foreach ($file->line as $line) {
			$number = (int) $line['num'];

			// method markers would count a line twice
			if ((string) $line['type'] !== 'stmt' || !isset($changed[$relative][$number])) {
				continue;
			}

			$total++;

			if ((int) $line['count'] > 0) {
				$covered++;
			} else {
				$missing[] = $relative . ':' . $number;
			}
		}
	}

	$unmeasured = array_values(array_diff(array_keys($changed), array_keys($measured)));
	$failures   = [];

	foreach (array_diff($unmeasured, $unmeasured_allowed) as $file) {
		$failures[] = 'changed production file is not in the coverage report and not listed as unmeasured: ' . $file;
	}

	if ($total > 0 && ($covered / $total) * 100 + 0.005 < $minimum) {
		$failures[] = sprintf('patch coverage %.2f%% is below the %.2f%% minimum', ($covered / $total) * 100, $minimum);
	}

	return ['covered' => $covered, 'total' => $total, 'missing' => $missing, 'unmeasured' => $unmeasured, 'failures' => $failures];
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
	if ($argc < 4 || !is_numeric($argv[3]) || $argv[3] < 0 || $argv[3] > 100) {
		fwrite(STDERR, "usage: patch-coverage.php <clover.xml> <base-ref> <minimum-percent> [<unmeasured-file>...]\n");

		exit(2);
	}

	$clover = is_readable($argv[1]) ? @simplexml_load_file($argv[1]) : false;

	if ($clover === false) {
		fwrite(STDERR, 'Cannot read the coverage report ' . $argv[1] . "\n");

		exit(2);
	}

	try {
		$changed = patch_coverage_changed_lines($argv[2]);
	} catch (RuntimeException $e) {
		fwrite(STDERR, $e->getMessage() . "\n");

		exit(2);
	}

	$result = patch_coverage_evaluate($clover, $changed, (float) $argv[3], array_slice($argv, 4));

	if ($result['unmeasured'] !== []) {
		print "Changed production files absent from the coverage report:\n  " . implode("\n  ", $result['unmeasured']) . "\n";
	}

	if ($result['total'] === 0) {
		print "Patch coverage: no measured lines changed.\n";
	} else {
		printf("Patch coverage: %.2f%% (%d/%d lines)\n", ($result['covered'] / $result['total']) * 100, $result['covered'], $result['total']);
	}

	if ($result['missing'] !== []) {
		print "Uncovered changed lines:\n  " . implode("\n  ", $result['missing']) . "\n";
	}

	foreach ($result['failures'] as $failure) {
		print 'FAIL: ' . $failure . "\n";
	}

	exit($result['failures'] === [] ? 0 : 1);
}
