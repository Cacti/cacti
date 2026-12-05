<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// The same native fixtures also provide evidence to the repository-wide gate.
if (getenv('CACTI_PR_RAW_COVERAGE') && !getenv('CACTI_COVERAGE_FILE')) {
	require_once __DIR__ . '/RequestCoverage.php';
}

$fixtureCoveragePath = getenv('CACTI_COVERAGE_FILE');

if ($fixtureCoveragePath !== false && $fixtureCoveragePath !== '') {
	if (!function_exists('xdebug_start_code_coverage')) {
		throw new RuntimeException('Xdebug coverage required');
	}
	xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE | XDEBUG_CC_BRANCH_CHECK);
	register_shutdown_function(static function () use ($fixtureCoveragePath) : void {
		$data = xdebug_get_code_coverage();

		// Child probes contribute statement coverage; no branch coverage is inferred.
		foreach ($GLOBALS['cacti_fixture_child_coverage'] ?? [] as $file => $entry) {
			$data[$file] ??= ['lines' => [], 'functions' => []];

			foreach ($entry['lines'] ?? [] as $line => $hits) {
				$data[$file]['lines'][$line] = max($hits, $data[$file]['lines'][$line] ?? -2);
			}
		}

		foreach ($GLOBALS['cacti_fixture_source_map'] ?? [] as $temporary => $original) {
			if (isset($data[$temporary])) {
				$existing = $data[$original] ?? ['lines' => [], 'functions' => []];

				foreach ($data[$temporary]['lines'] as $line => $hits) {
					$existing['lines'][$line] = max($hits, $existing['lines'][$line] ?? -2);
				}
				$existing['functions'] = array_merge($existing['functions'], $data[$temporary]['functions'] ?? []);
				$data[$original]       = $existing;
				unset($data[$temporary]);
			}
		}

		// Fold in line hits from child processes listed by the fixture. Merging
		// here reuses the in-memory data; decoding this file again afterwards
		// needs about ten times its size and exceeds the 1G coverage limit.
		foreach ($GLOBALS['cacti_child_coverage'] ?? [] as $childPath) {
			foreach (json_decode(file_get_contents($childPath), true, 512, JSON_THROW_ON_ERROR) as $file => $child) {
				foreach ($child['lines'] as $line => $hits) {
					$data[$file]['lines'][$line] = max($hits, $data[$file]['lines'][$line] ?? -2);
				}
			}
			unlink($childPath);
		}
		file_put_contents($fixtureCoveragePath, json_encode($data, JSON_THROW_ON_ERROR));
	});
}
