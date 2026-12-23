<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The join and sort buffers are allocated for each connection, so the
 * recommended size is an upper limit. The check compared bytes with megabytes
 * and in the wrong direction, so it never warned.
 */

namespace DatabaseBufferRecommendation;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

function __($text) {
	return $text;
}

function database_buffer_check($size, $memory, $connections, $allocated = 0, $name = 'join_buffer_size') {
	$locals = cacti_fixture_source_block(
		dirname(__DIR__, 3) . '/lib/utility.php',
		__NAMESPACE__,
		'/^(\t+\$remainingMem = .*?\$value_recommend = [^\n]*\n)/ms',
		array(
			'variables'       => array($name => $size),
			'name'            => $name,
			'totalMem'        => $memory,
			'totalMemorySans' => $allocated,
			'maxConnections'  => $connections,
		)
	);

	return array($locals['passed'], $locals['compare'], $locals['value_display'], $locals['value_recommend']);
}

test('a buffer passes up to the recommended size', function () {
	$memory = 10 * 1024 * 1024 * 1024;

	expect(database_buffer_check('262144', $memory, 100))->toBe(array(true, '<=', '0.25 M', '81.92 M'))
		->and(database_buffer_check('134217728', $memory, 100))->toBe(array(false, '<=', '128 M', '81.92 M'))
		->and(database_buffer_check('262144', 512000, '100'))->toBe(array(false, '<=', '0.25 M', '4096 B'))
		->and(database_buffer_check('262144', $memory, 0)[0])->toBeFalse();
});

test('a buffer warns without suggesting a size when its budget is exhausted or unknown', function ($name) {
	$warning = array(false, '', '0.25 M', 'N/A');

	expect(database_buffer_check(262144, 100000000, 100, 90000000, $name))->toBe($warning)
		->and(database_buffer_check(262144, 100000000, 100, 80000000, $name))->toBe($warning)
		->and(database_buffer_check(262144, 100000000, 0, 0, $name))->toBe($warning)
		->and(database_buffer_check(262144, 100000000, false, 0, $name))->toBe($warning)
		->and(database_buffer_check(262144, 100000000, 100, false, $name))->toBe($warning);
})->with(array('join_buffer_size', 'sort_buffer_size'));
