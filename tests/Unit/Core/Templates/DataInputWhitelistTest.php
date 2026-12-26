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
 * Graph creation, the Data Input page and the poller cache read the same
 * whitelist file, so they must agree on it.  Without $input_whitelist in config.php the feature
 * is off and every Data Input is allowed.  Once it is configured, a file that
 * is missing, empty or not a JSON object allows no Data Input that runs a
 * command.  Data Inputs without a command, such as SNMP, still collect.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('graph creation, the Data Input page and the poller agree on the whitelist file', function (string $mode, bool $allowed, int $parse_errors, int $poller_errors, int $refused_warnings) {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/DataInputWhitelistProbe.php', [$mode]);

	// a readable file lists no indexed script query Data Input, which has no input string, so
	// it is refused only when the file cannot be used
	$usable = in_array($mode, ['unset', 'valid', 'mismatch'], true);

	// graph creation, the Data Input page and the poller each read the file once
	expect($verdict)->toBe([
		'graph'            => $allowed,
		'data_input'       => $allowed,
		'repeat'           => $allowed,
		'poller'           => [$allowed, $allowed],
		'poller_snmp'      => [true, true],
		'poller_indexed'   => [$usable, $usable],
		'graph_snmp'       => true,
		'graph_indexed'    => [$usable, $usable],
		'parse_errors'     => $parse_errors,
		'refused_warnings' => $refused_warnings,
		'poller_errors'    => $poller_errors,
	]);
})->with([
	'not configured'  => ['unset', true, 0, 0, 0],
	'listed command'  => ['valid', true, 0, 0, 0],
	'changed command' => ['mismatch', false, 0, 0, 1],
	'missing file'    => ['missing', false, 0, 1, 3],
	'empty file'      => ['empty', false, 3, 1, 3],
	'corrupt file'    => ['garbage', false, 3, 1, 3],
	'not an object'   => ['scalar', false, 3, 1, 3],
]);
