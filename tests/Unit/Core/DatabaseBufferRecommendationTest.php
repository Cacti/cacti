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

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

function database_buffer_check($size, $memory, $connections) {
	$locals = cacti_fixture_source_block(
		dirname(__DIR__, 3) . '/lib/utility.php',
		'DatabaseBufferRecommendation',
		'/^(\t+\$remainingMem = .*?\$value_recommend = [^\n]*\n)/ms',
		array(
			'variables'       => array('join_buffer_size' => $size),
			'name'            => 'join_buffer_size',
			'totalMem'        => $memory,
			'totalMemorySans' => 0,
			'maxConnections'  => $connections,
		)
	);

	return array($locals['passed'], $locals['compare'], $locals['value_display'], $locals['value_recommend']);
}

test('a buffer passes up to the recommended size', function () {
	$memory = 10 * 1024 * 1024 * 1024;

	expect(database_buffer_check('262144', $memory, 100))->toBe(array(true, '<=', '0.25 M', '81.92 M'))
		->and(database_buffer_check('134217728', $memory, 100))->toBe(array(false, '<=', '128 M', '81.92 M'))
		->and(database_buffer_check('262144', $memory, 0)[0])->toBeFalse();
});
