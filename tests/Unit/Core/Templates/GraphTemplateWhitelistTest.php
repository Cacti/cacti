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

/*
 * The data input whitelist pins the command line a data input method may run.
 * A graph template is allowed only while every data input behind it still has
 * the command line the whitelist lists. The path is a constant and the checks
 * cache their state, so each scenario runs in its own process.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

beforeEach(function (): void {
	$this->dir = sys_get_temp_dir() . '/cacti-whitelist-' . bin2hex(random_bytes(6));
	mkdir($this->dir);

	$this->probe = fn (string $scenario, string $file = '-'): array => cacti_test_isolated_probe(
		dirname(__DIR__, 3) . '/Fixtures/Core/graph_template_whitelist_probe.php',
		[$scenario, $file]
	);

	$this->whitelist = function (string $json): string {
		$file = $this->dir . '/whitelist.json';
		file_put_contents($file, $json);

		return $file;
	};
});

afterEach(function (): void {
	array_map('unlink', glob($this->dir . '/*') ?: []);
	rmdir($this->dir);
});

describe('without a whitelist', function () {
	test('every template and command line is allowed', function () {
		$result = ($this->probe)('whitelist');

		expect($result)->toMatchArray(['tpl_match' => true, 'tpl_mismatch' => true, 'verify_ok' => true, 'verify_bad' => true, 'verify_new' => true]);
	});
});

describe('with a whitelist', function () {
	test('allows a template whose data input still has the listed command line', function () {
		$file   = ($this->whitelist)(json_encode(['aaaa' => 'script.sh <host>', 'bbbb' => 'other.sh']));
		$result = ($this->probe)('whitelist', $file);

		expect($result['tpl_match'])->toBeTrue()
			->and($result['tpl_mismatch'])->toBeTrue();
	});

	test('refuses a template whose data input command line was changed after listing', function () {
		$file   = ($this->whitelist)(json_encode(['aaaa' => 'script.sh <host>', 'bbbb' => 'other.sh --listed-form']));
		$result = ($this->probe)('whitelist', $file);

		expect($result['tpl_match'])->toBeTrue()
			->and($result['tpl_mismatch'])->toBeFalse();
	});

	test('tells a matching command line from a changed one and from an unlisted data input', function () {
		$file   = ($this->whitelist)(json_encode(['aaaa' => 'script.sh <host>']));
		$result = ($this->probe)('whitelist', $file);

		expect($result['verify_ok'])->toBeTrue()
			->and($result['verify_bad'])->toBeFalse()
			->and($result['verify_new'])->toBe(-1);
	});

	test('treats a whitelist file that does not exist as listing nothing', function () {
		$result = ($this->probe)('whitelist', $this->dir . '/missing.json');

		expect($result['tpl_match'])->toBeFalse();
	});
});

describe('data_input_field_always_checked', function () {
	test('marks the index, value and output type fields of data queries and nothing else', function () {
		$result = ($this->probe)('always_checked');

		expect($result['by_hash'])->toBeTrue()
			->and($result['by_code'])->toBeTrue()
			->and($result['output'])->toBeTrue()
			->and($result['ordinary'])->toBeFalse()
			->and($result['plain'])->toBeFalse()
			->and($result['unknown'])->toBeFalse()
			->and($result['ids'])->toEqualCanonicalizing([1, 2, 3]);
	});
});
