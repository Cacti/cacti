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
 * The 1.3.0 upgrade adds the HTTP JSON data input method.  A system that ran
 * an earlier build of the step keeps its rows, so the step must also bring
 * the Timeout field's regexp up to date, and must leave a regexp an
 * administrator changed alone.  The step runs twice against an in-memory
 * database in a child process, which runs as the installer.
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

function upgrade_http_data_input_probe(string $scenario) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/Fixtures/Installer/Upgrade130HttpDataInputProbe.php', [$scenario], true);
}

function upgrade_http_timeout_regexp() : string {
	preg_match("/'c0375ea5153e802f09700bb54cce49b5' => \\['[^']*', '[^']*', \\d+, '[^']*', '([^']*)'/", (string) file_get_contents(CACTI_PATH_BASE . '/install/upgrades/1_3_0.php'), $match);

	return $match[1];
}

test('a fresh upgrade adds the method and its four fields once', function () {
	$result = upgrade_http_data_input_probe('fresh');

	expect($result['methods'])->toBe(1)
		->and(array_keys($result['fields']))->toBe(['http_url', 'http_json_pointer', 'http_scale', 'http_timeout'])
		->and($result['fields']['http_timeout'])->toBe(upgrade_http_timeout_regexp());
});

test('the Timeout regexp an earlier build stored is replaced', function () {
	$result = upgrade_http_data_input_probe('earlier');

	expect($result['methods'])->toBe(1)
		->and($result['fields'])->toHaveCount(4)
		->and($result['fields']['http_timeout'])->toBe(upgrade_http_timeout_regexp())
		->and($result['fields']['http_timeout'])->not->toBe('^(|[0-9]+[.]?[0-9]*|[.][0-9]+)$');
});

test('a Timeout regexp an administrator changed is kept', function () {
	expect(upgrade_http_data_input_probe('edited')['fields']['http_timeout'])->toBe('^(|[1-9])$');
});
