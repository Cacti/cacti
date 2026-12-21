<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// Loaded only by the disposable E2E image when coverage is explicitly enabled.
$requestCoverageDirectory = getenv('CACTI_PR_RAW_COVERAGE');

if ($requestCoverageDirectory !== false && $requestCoverageDirectory !== '') {
	if (!function_exists('xdebug_start_code_coverage')) {
		throw new RuntimeException('Request coverage requires Xdebug.');
	}
	xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE);
	register_shutdown_function(static function () use ($requestCoverageDirectory) : void {
		$contract = $GLOBALS['cacti_fixture_contract'] ?? null;

		if ($contract !== null && ($contract['complete'] !== true || $contract['assertions'] < 1)) {
			throw new RuntimeException('An incomplete fixture cannot publish request coverage.');
		}
		$data = xdebug_get_code_coverage();

		foreach ($GLOBALS['cacti_fixture_request_coverage'] ?? [] as $file => $lines) {
			foreach ($lines as $line => $hits) {
				$data[$file][$line] = max($hits, $data[$file][$line] ?? -2);
			}
		}

		foreach ($GLOBALS['cacti_fixture_source_map'] ?? [] as $temporary => $original) {
			foreach ($data[$temporary] ?? [] as $line => $hits) {
				$data[$original][$line] = max($hits, $data[$original][$line] ?? -2);
			}
			unset($data[$temporary]);
		}
		$root      = str_replace('\\', '/', realpath(dirname(__DIR__, 2)));
		$hashes    = [];
		$htmlSpans = [];
		$portable  = [];

		foreach ($data as $file => $lines) {
			$file = str_replace('\\', '/', $file);

			if (!str_starts_with($file, $root . '/') || str_contains($file, '/vendor/')) {
				continue;
			}
			$portable[$file]  = $lines;
			$hashes[$file]    = hash_file('sha256', $file);
			$htmlSpans[$file] = [];

			// A full token array can exhaust the launcher's 8 MB limit at shutdown.
			// A file that starts and stays in PHP mode has no inline HTML.
			$source = file_get_contents($file);

			if (preg_match('/^<\?php[ \t\r\n]/', $source) === 1 && !str_contains($source, '?>') && stripos($source, '__halt_compiler') === false) {
				continue;
			}

			// Zend records a literal HTML output opcode at the end of its block.
			foreach (token_get_all($source) as $token) {
				if (is_array($token) && $token[0] === T_INLINE_HTML) {
					$htmlSpans[$file][] = [$token[2], $token[2] + substr_count($token[1], "\n")];
				}
			}
		}
		$data = $portable;

		if ($contract !== null) {
			$contract['hashes'] = [];

			foreach ($contract['producers'] as $producer) {
				$contract['hashes'][$producer] = hash_file('sha256', $root . '/' . $producer);
			}
		}
		$prefix = $contract !== null ? $contract['name'] . '-' : '';
		$path   = $requestCoverageDirectory . '/' . $prefix . getmypid() . '-' . bin2hex(random_bytes(8)) . '.json';

		if (file_put_contents($path, json_encode(['root' => $root, 'coverage' => $data, 'hashes' => $hashes, 'html_spans' => $htmlSpans, 'contract' => $contract], JSON_THROW_ON_ERROR)) === false) {
			throw new RuntimeException('Could not preserve request coverage.');
		}
	});
}
