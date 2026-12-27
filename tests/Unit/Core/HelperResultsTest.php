<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

// Results of small helpers in lib/functions.php and lib/utility.php.

namespace HelperResultsFixture;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

// Start request coverage before the functions are compiled, so their lines are credited to lib/.
require_once dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function cacti_strtoupper($value) {
	return strtoupper($value);
}

function cacti_log(...$arguments) {
}

function chown($file, $user) {
	$GLOBALS['helper_results_owned'][] = $file;

	return basename($file) !== $GLOBALS['helper_results_refused'];
}

function chgrp($file, $group) {
	return true;
}

beforeAll(function () {
	$root = dirname(__DIR__, 3);

	foreach (['calculate_percentiles', 'recursive_chown'] as $function) {
		\cacti_fixture_source_function($root . '/lib/functions.php', $function, __NAMESPACE__);
	}

	foreach (['utility_get_formatted_bytes', 'utility_php_sort_extensions'] as $function) {
		\cacti_fixture_source_function($root . '/lib/utility.php', $function, __NAMESPACE__);
	}

	set_time_limit(20);
});

afterAll(function () {
	set_time_limit(0);
});

test('percentile 1 and an empty data set are handled', function () {
	expect((float) calculate_percentiles(range(1, 101), 1))->toBe(2.0)
		->and((float) calculate_percentiles(range(1, 101), 95))->toBe(96.0)
		->and(calculate_percentiles([], 95))->toBeFalse()
		->and(calculate_percentiles([], 95, true))->toBeFalse();
});

test('a byte value is read with a lower-case unit', function ($value, float|string $bytes, string $text) {
	$output = '';

	expect(utility_get_formatted_bytes($value, 'M', $output))->toBe($bytes)
		->and($output)->toBe($text);
})->with([
	['512M', 536870912.0, '512M'],
	['512m', 536870912.0, '512M'],
	['1g', 1073741824.0, '1024M'],
	['-1', '-1', '-1M'],
]);

test('PHP extensions are sorted by name', function () {
	$extensions = ['zlib' => 1, 'posix' => 1, 'PDO' => 1, 'pcntl' => 1];

	uksort($extensions, __NAMESPACE__ . '\\utility_php_sort_extensions');

	expect(array_keys($extensions))->toBe(['pcntl', 'PDO', 'posix', 'zlib']);
});

test('the owner of a whole tree is changed and links are left alone', function ($refused, $expected, $count) {
	$root = sys_get_temp_dir() . '/cacti-chown-' . bin2hex(random_bytes(6));

	mkdir($root . '/a/b', 0700, true);
	mkdir($root . '/c');
	touch($root . '/a/b/f');
	touch($root . '/c/g');
	touch($root . '/h');
	symlink('/tmp', $root . '/link');

	$GLOBALS['helper_results_owned']   = [];
	$GLOBALS['helper_results_refused'] = $refused;

	try {
		$result = recursive_chown($root, 1, 1);
	} finally {
		foreach (['link', 'a/b/f', 'c/g', 'h'] as $file) {
			unlink($root . '/' . $file);
		}

		foreach (['a/b', 'a', 'c', ''] as $directory) {
			rmdir($root . '/' . $directory);
		}
	}

	expect($result)->toBe($expected);

	if ($count > 0) {
		expect($GLOBALS['helper_results_owned'])->toHaveCount($count)
			->and($GLOBALS['helper_results_owned'])->not->toContain($root . '/link');
	}
})->with([
	'all accepted' => ['', true, 7],
	'one refused'  => ['f', false, 0],
]);
