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

declare(strict_types = 1);

/**
 * Deterministic property-based invariants for shell escaping, identifier
 * sanitization, and search-string normalization helpers.
 *
 * @return array<string, array{string}>
 */
function cacti_security_property_inputs(int $count = 200): array {
	$fragments = [
		'', ' ', "\t", "\n", "\r", ';', '|', '&', '&&', '||', '`', '$(id)',
		'${IFS}', '"', "'", "\\", '<', '>', '(', ')', '[', ']', '{', '}',
		'*', '?', '#', '!', '=', ',', '../', 'eth0', '10.0.0.1', 'http://example.com/a?b=1',
		'&nbsp;', 'alert(1)', 'CPU_Usage_01', "a'b\"c", "line1\r\nline2",
	];

	mt_srand(20261219);

	$cases = [
		'empty'          => [''],
		'single quote'   => ["'"],
		'newline inject' => ["foo\n; id\r\nbar"],
	];

	for ($i = 0; $i < $count; $i++) {
		$s = '';
		for ($k = mt_rand(1, 8); $k > 0; $k--) {
			$s .= $fragments[mt_rand(0, count($fragments) - 1)];
		}
		$cases['generated #' . $i] = [$s];
	}

	return $cases;
}

describe('shell and identifier sanitization properties', function (): void {
	it('strips CR/LF and preserves single-quoted shell safety in cacti_escapeshellarg()', function (string $input): void {
		$escaped = cacti_escapeshellarg($input, true);

		expect($escaped)->not->toContain("\n")
			->not->toContain("\r");

		if (CACTI_SERVER_OS === 'unix') {
			expect($escaped)->toStartWith("'")
				->toEndWith("'");

			// Strip outer single quotes and unescape '\'' back to ' to verify exact round-trip of CR/LF-stripped input.
			$unquoted = str_replace("'\\''", "'", substr($escaped, 1, -1));
			expect($unquoted)->toBe(str_replace(["\n", "\r"], '', $input));
		}
	})->with(cacti_security_property_inputs(200));

	it('produces only [a-zA-Z0-9_] and is idempotent in clean_up_name()', function (string $input): void {
		$once  = clean_up_name($input);
		$twice = clean_up_name($once);

		expect($once)->toMatch('/^[a-zA-Z0-9_]*$/')
			->and($twice)->toBe($once);
	})->with(cacti_security_property_inputs(200));

	it('strips metacharacters and is idempotent in sanitize_search_string()', function (string $input): void {
		$once  = sanitize_search_string($input);
		$twice = sanitize_search_string($once);

		expect($twice)->toBe($once)
			->not->toContain("\n")
			->not->toContain("\r");

		foreach (['(', ')', '^', '$', '<', '>', '`', '\'', '"', '|', ',', '?', '+', '[', ']', '{', '}', '#', ';', '!', '=', '*'] as $forbidden) {
			expect($once)->not->toContain($forbidden);
		}
	})->with(cacti_security_property_inputs(200));
});
