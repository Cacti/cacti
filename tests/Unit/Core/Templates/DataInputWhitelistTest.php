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

/*
 * Graph creation and the Data Input page read the same whitelist file, so
 * they must agree on it.  Without $input_whitelist in config.php the feature
 * is off and every Data Input is allowed.  Once it is configured, a file that
 * is missing, empty or not a JSON object allows nothing.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('graph creation and the Data Input page agree on the whitelist file', function (string $mode, bool $allowed, int $parse_errors) {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/DataInputWhitelistProbe.php', [$mode]);

	// the Data Input page reads the file once more, so a bad file is logged twice in all
	expect($verdict)->toBe(['graph' => $allowed, 'data_input' => $allowed, 'repeat' => $allowed, 'parse_errors' => $parse_errors]);
})->with([
	'not configured'  => ['unset', true, 0],
	'listed command'  => ['valid', true, 0],
	'changed command' => ['mismatch', false, 0],
	'missing file'    => ['missing', false, 0],
	'empty file'      => ['empty', false, 2],
	'corrupt file'    => ['garbage', false, 2],
	'not an object'   => ['scalar', false, 2],
]);
