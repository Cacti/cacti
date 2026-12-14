<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Results of small helpers in lib/functions.php and lib/utility.php.
 */

namespace HelperResultsFixture;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function db_fetch_row_prepared($sql, $params = array()) {
	return array('name' => 'x', 'data_source_path' => '<path_rra>/' . $params[0] . '.rrd');
}

function data_source_path_within_rra($path) {
	return strpos($path, '/rra/') === 0;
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

	foreach (array('get_data_source_path', 'padleft', 'calculate_percentiles', 'recursive_chown') as $function) {
		\cacti_fixture_source_function($root . '/lib/functions.php', $function, __NAMESPACE__);
	}

	foreach (array('utility_get_formatted_bytes', 'utility_php_sort_extensions') as $function) {
		\cacti_fixture_source_function($root . '/lib/utility.php', $function, __NAMESPACE__);
	}

	set_time_limit(20);
});

afterAll(function () {
	set_time_limit(0);
});

test('a path with the variable is not returned as the expanded path', function () {
	$GLOBALS['config']['rra_path'] = '/rra';

	expect(get_data_source_path(7, false))->toBe('<path_rra>/7.rrd')
		->and(get_data_source_path(7, true))->toBe('/rra/7.rrd')
		->and(get_data_source_path(7, false))->toBe('<path_rra>/7.rrd');
});

test('percentile 1 and an empty data set are handled', function () {
	expect((float) calculate_percentiles(range(1, 101), 1))->toBe(2.0)
		->and((float) calculate_percentiles(range(1, 101), 95))->toBe(96.0)
		->and(calculate_percentiles(array(), 95))->toBeFalse()
		->and(calculate_percentiles(array(), 95, true))->toBeFalse();
});

test('a byte value is read with a lower-case unit', function ($value, $bytes, $text) {
	$output = '';

	expect(utility_get_formatted_bytes($value, 'M', $output))->toBe($bytes)
		->and($output)->toBe($text);
})->with(array(
	array('512M', 536870912, '512M'),
	array('512m', 536870912, '512M'),
	array('1g', 1073741824, '1024M'),
	array('-1', '-1', '-1M'),
));

test('PHP extensions are sorted by name', function () {
	$extensions = array('zlib' => 1, 'posix' => 1, 'PDO' => 1, 'pcntl' => 1);

	uksort($extensions, __NAMESPACE__ . '\\utility_php_sort_extensions');

	expect(array_keys($extensions))->toBe(array('pcntl', 'PDO', 'posix', 'zlib'));
});

test('the owner of a whole tree is changed and links are left alone', function ($refused, $expected, $count) {
	$root = sys_get_temp_dir() . '/cacti-chown-' . bin2hex(random_bytes(6));

	mkdir($root . '/a/b', 0700, true);
	mkdir($root . '/c');
	touch($root . '/a/b/f');
	touch($root . '/c/g');
	touch($root . '/h');
	symlink('/tmp', $root . '/link');

	$GLOBALS['helper_results_owned']   = array();
	$GLOBALS['helper_results_refused'] = $refused;

	try {
		$result = recursive_chown($root, 1, 1);
	} finally {
		foreach (array('link', 'a/b/f', 'c/g', 'h') as $file) {
			unlink($root . '/' . $file);
		}

		foreach (array('a/b', 'a', 'c', '') as $directory) {
			rmdir($root . '/' . $directory);
		}
	}

	expect($result)->toBe($expected);

	if ($count > 0) {
		expect($GLOBALS['helper_results_owned'])->toHaveCount($count)
			->and($GLOBALS['helper_results_owned'])->not->toContain($root . '/link');
	}
})->with(array(
	'all accepted' => array('', true, 7),
	'one refused'  => array('f', false, 0),
));

test('a value is padded to the requested length', function () {
	expect(padleft('0', '5', 3))->toBe('005')
		->and(padleft('0', '15', 2))->toBe('15')
		->and(padleft('', '5', 3))->toBe('5')
		->and(padleft('-', '5', 2))->toBe('-5');
});
