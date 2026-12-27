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

require_once dirname(__DIR__, 2) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 3) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/database.php';

/* db_connect_real() short-circuits and returns false when the pdo_mysql
   extension is not loaded (PDO::MYSQL_ATTR_FOUND_ROWS is undefined), which
   would let these tests pass without exercising the retry path. They skip
   instead, so green output reflects real coverage. */
it('returns false without throwing when MySQL is unreachable', function () {
	// 127.0.0.1:1 is reserved (tcpmux) and effectively guaranteed closed
	// on dev hosts. The function loops $retries+1 times and applies a 2s
	// PDO::ATTR_TIMEOUT internally; with retries=1 the worst-case wall
	// time is ~4s for a refused-connection failure.
	$start = microtime(true);

	$result = db_connect_real(
		'127.0.0.1',
		'invalid_user',
		'invalid_pass',
		'invalid_db',
		'mysql',
		1,
		1
	);

	$elapsed = microtime(true) - $start;

	if ($elapsed > 10) {
		// Known only once the connection attempt has been timed.
		test()->markTestSkipped(
			sprintf('db_connect_real took %.1fs to fail; environment may be '
				. 'rerouting 127.0.0.1:1.', $elapsed)
		);
	}

	expect($result)->toBeFalse();
})->skip(fn () => !extension_loaded('pdo_mysql'), 'pdo_mysql extension not loaded; retry path cannot be exercised.');

it('builds the SSL driver options before failing on an unreachable MySQL', function (string $ca, string $capath) {
	// Any existing file or directory satisfies the existence checks; the
	// connection is refused before TLS, so their contents never matter.
	$result = db_connect_real(
		'127.0.0.1',
		'invalid_user',
		'invalid_pass',
		'invalid_db',
		'mysql',
		1,
		0,
		true,
		__FILE__,
		__FILE__,
		$ca,
		$capath,
		true
	);

	expect($result)->toBeFalse();
})->skip(fn () => !extension_loaded('pdo_mysql'), 'pdo_mysql extension not loaded; SSL options cannot be exercised.')->with([
	'CA file' => [__FILE__, ''],
	'CA path' => ['', __DIR__],
]);
