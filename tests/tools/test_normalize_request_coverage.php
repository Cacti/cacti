<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Driver\Selector;
use SebastianBergmann\CodeCoverage\Filter;

require dirname(__DIR__, 2) . '/include/vendor/autoload.php';

$root       = dirname(__DIR__, 2);
$fixture    = $root . '/tests/fixtures/Core/RequestCoverageNormalization.php';
$temporary  = sys_get_temp_dir() . '/cacti-normalize-' . bin2hex(random_bytes(8));
$assertions = 0;

/** Count one assertion and throw with the message when the condition is false. */
function normalization_expect(bool $condition, string $message): void {
	global $assertions;
	$assertions++;

	if (!$condition) {
		throw new RuntimeException($message);
	}
}

/** Run the normalizer in a child process and return its exit status. */
function normalization_run(string $input, string $output, ?string $clover = null): int {
	global $temporary;
	$process = proc_open([PHP_BINARY, __DIR__ . '/normalize_request_coverage.php', $input, $output, $clover ?? $temporary . '/coverage.xml'],
		[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

	if (!is_resource($process)) {
		throw new RuntimeException('Could not start the normalizer.');
	}
	fclose($pipes[0]);
	$stdout = stream_get_contents($pipes[1]);
	$stderr = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$status = proc_close($process);

	if ($status !== 0) {
		print $stdout . $stderr;
	}

	return $status;
}

try {
	normalization_expect(mkdir($temporary, 0700), 'Test owns its temporary directory');
	normalization_expect(mkdir($temporary . '/raw', 0700), 'Test owns its input directory');
	file_put_contents($temporary . '/coverage.xml', '<coverage><project><file name="' . htmlspecialchars($fixture, ENT_QUOTES | ENT_XML1) . '"/></project></coverage>');
	$filter = new Filter();
	$filter->includeFile($fixture);
	$coverage = new CodeCoverage((new Selector())->forLineCoverage($filter), $filter);
	$coverage->start('admitted');
	require $fixture;
	$result = request_coverage_normalization(true);
	$raw    = xdebug_get_code_coverage();
	$coverage->stop();
	normalization_expect($result === 'first admitted last', 'The real multiline expression executed');
	$report = ['root' => $root, 'coverage' => [$fixture => $raw[$fixture]],
		'hashes'         => [$fixture => hash_file('sha256', $fixture)], 'contract' => null];
	$bytes = json_encode($report, JSON_THROW_ON_ERROR);
	file_put_contents($temporary . '/raw/request.json', $bytes);
	normalization_expect(normalization_run($temporary . '/raw', $temporary . '/normalized') === 0, 'Actual Xdebug report normalizes');
	$normalized = json_decode(file_get_contents($temporary . '/normalized/request.json'), true, 512, JSON_THROW_ON_ERROR);
	$actual     = array_keys(array_filter($normalized['coverage'][$fixture], static fn (int $hits): bool => $hits > 0));
	$expected   = array_keys(array_filter($coverage->getData()->lineCoverage()[$fixture], static fn (?array $tests): bool => !empty($tests)));
	sort($actual);
	sort($expected);
	normalization_expect($actual === $expected && count($actual) > 0, 'Normalized lines match PHPUnit processing of the same real execution');
	$source = file($fixture);

	foreach ($source as $index => $line) {
		if (str_contains($line, 'throw new RuntimeException')) {
			normalization_expect(!in_array($index + 1, $actual, true), 'An unexecuted denial remains uncovered');
		}

		if (str_contains($line, "'first',") || str_contains($line, "'last',")) {
			normalization_expect(in_array($index + 1, $actual, true), 'Executed multiline arguments receive coverage');
		}
	}
	normalization_expect($normalized['hashes'] === $report['hashes'], 'Production source hashes are preserved');
	normalization_expect($normalized['normalization']['input_sha256'] === hash('sha256', $bytes), 'Original raw evidence remains identifiable');
	normalization_expect(file_get_contents($temporary . '/raw/request.json') === $bytes, 'Raw evidence is unchanged');
	$windowsRoot = 'D:/a/cacti/cacti';
	$windowsFile = $windowsRoot . '/tests/fixtures/Core/RequestCoverageNormalization.php';
	$windows     = ['root' => $windowsRoot, 'coverage' => [$windowsFile => $raw[$fixture]],
		'hashes'              => [$windowsFile => hash_file('sha256', $fixture)]];
	mkdir($temporary . '/windows');
	file_put_contents($temporary . '/windows/request.json', json_encode($windows, JSON_THROW_ON_ERROR));
	normalization_expect(normalization_run($temporary . '/windows', $temporary . '/windows-normalized') === 0, 'Native Windows source paths relocate to the same checkout');
	$relocated   = json_decode(file_get_contents($temporary . '/windows-normalized/request.json'), true, 512, JSON_THROW_ON_ERROR);
	$windowsHits = array_keys(array_filter($relocated['coverage'][$windowsFile], static fn (int $hits): bool => $hits > 0));
	sort($windowsHits);
	normalization_expect($windowsHits === $expected, 'Relocated Windows evidence has the same executable line model');
	// A reused coverage directory holds the normalizer's own earlier output; a second run replaces it.
	copy($temporary . '/normalized/request.json', $temporary . '/normalized/stale.json');
	normalization_expect(normalization_run($temporary . '/raw', $temporary . '/normalized') === 0, 'A previous normalized output directory is replaced');
	normalization_expect(!file_exists($temporary . '/normalized/stale.json'), 'The replaced output keeps nothing from the earlier run');
	normalization_expect(is_file($temporary . '/normalized/request.json'), 'The replaced output holds the new report');
	// Anything that is not the normalizer's own output is never deleted.
	mkdir($temporary . '/foreign', 0700);
	file_put_contents($temporary . '/foreign/keep.txt', 'mine');
	normalization_expect(normalization_run($temporary . '/raw', $temporary . '/foreign') !== 0, 'A directory with foreign files is refused');
	normalization_expect(file_get_contents($temporary . '/foreign/keep.txt') === 'mine', 'A refused directory is left intact');
	file_put_contents($temporary . '/not-a-directory', 'mine');
	normalization_expect(normalization_run($temporary . '/raw', $temporary . '/not-a-directory') !== 0, 'An existing file is refused');
	normalization_expect(file_get_contents($temporary . '/not-a-directory') === 'mine', 'A refused file is left intact');
	mkdir($temporary . '/raw-json-dir', 0700);
	copy($temporary . '/raw/request.json', $temporary . '/raw-json-dir/request.json');
	normalization_expect(normalization_run($temporary . '/raw', $temporary . '/raw-json-dir') !== 0, 'Unprocessed raw reports are not mistaken for earlier output');
	normalization_expect(is_file($temporary . '/raw-json-dir/request.json'), 'Raw evidence in a refused directory survives');
	$report['hashes'][$fixture] = str_repeat('0', 64);
	file_put_contents($temporary . '/raw/z-stale.json', json_encode($report, JSON_THROW_ON_ERROR));
	normalization_expect(normalization_run($temporary . '/raw', $temporary . '/invalid') !== 0, 'Stale source is rejected');
	normalization_expect(!file_exists($temporary . '/invalid'), 'Failure removes partial normalized evidence');
	unlink($temporary . '/raw/z-stale.json');
	$report['root'] = $root . '/outside';
	file_put_contents($temporary . '/raw/z-outside.json', json_encode($report, JSON_THROW_ON_ERROR));
	normalization_expect(normalization_run($temporary . '/raw', $temporary . '/outside') !== 0, 'Files outside the recorded root are rejected');
	// A probe that ran no in-scope source still writes a report. The merge step
	// in run_pr_change_tests.sh iterates coverage and hashes as JSON objects.
	mkdir($temporary . '/unused');
	file_put_contents($temporary . '/unused/request.json', json_encode(['root' => $root, 'coverage' => new stdClass(), 'hashes' => new stdClass()], JSON_THROW_ON_ERROR));
	normalization_expect(normalization_run($temporary . '/unused', $temporary . '/unused-normalized') === 0, 'A report without in-scope evidence normalizes');
	$unused = json_decode(file_get_contents($temporary . '/unused-normalized/request.json'), false, 512, JSON_THROW_ON_ERROR);
	normalization_expect($unused->coverage instanceof stdClass && $unused->hashes instanceof stdClass, 'Empty coverage and hashes stay JSON objects');
	// PHPUnit writes no Clover report when no production PHP changed, as in a test-only pull request.
	normalization_expect(normalization_run($temporary . '/raw', $temporary . '/no-scope', $temporary . '/absent.xml') === 0, 'Request reports without a Clover report pass when no production PHP changed');
	normalization_expect(!file_exists($temporary . '/no-scope'), 'Without a Clover report nothing is normalized');
	file_put_contents($temporary . '/unreadable.xml', 'not xml');
	normalization_expect(normalization_run($temporary . '/raw', $temporary . '/bad-scope', $temporary . '/unreadable.xml') !== 0, 'An unreadable Clover report is still rejected');
	mkdir($temporary . '/empty');
	normalization_expect(normalization_run($temporary . '/empty', $temporary . '/missing') !== 0, 'Empty discovery is a failure');
	printf("PASS: request coverage normalization (%d assertions)\n", $assertions);
} finally {
	if (is_dir($temporary)) {
		$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temporary, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

		foreach ($files as $file) {
			$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
		}
		rmdir($temporary);
	}
}
