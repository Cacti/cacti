<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

beforeAll(function () {
	// Start request coverage before the source slice loads so its lines are credited to cli/show_perms.php.
	require_once dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';

	// cli/show_perms.php runs when loaded, so load only its formatting function.
	cacti_fixture_source_function(dirname(__DIR__, 3) . '/cli/show_perms.php', 'format_permissions', '');
});

test('format_permissions prints every grant of the nested db_get_permissions() shape', function () {
	$output = format_permissions([
		'cacti' => ['SELECT' => true, 'INSERT' => false, 'SELECT ON poller_item' => true],
		'mysql' => ['SELECT' => false],
	]);

	expect($output)
		->toContain(' cacti' . PHP_EOL)
		->toContain(' mysql' . PHP_EOL)
		->toMatch('/SELECT\s+Yes/')
		->toMatch('/INSERT\s+No/')
		->toMatch('/SELECT ON poller_item\s+Yes/');

	// two permissions per line, and a trailing newline closes an odd row
	$lines = array_values(array_filter(explode(PHP_EOL, $output), 'strlen'));

	expect($lines)->toHaveCount(5)
		->and(substr_count($lines[1], 'Yes') + substr_count($lines[1], 'No'))->toBe(2)
		->and(substr_count($lines[2], 'Yes') + substr_count($lines[2], 'No'))->toBe(1);
});

test('format_permissions keeps each permission under its own database', function () {
	$blocks = array_values(array_filter(preg_split('/^ (?:cacti|mysql)$/m', format_permissions([
		'cacti' => ['SELECT' => true],
		'mysql' => ['DELETE' => false],
	])), 'trim'));

	// the heading lines delimit one block per database
	expect($blocks)->toHaveCount(2)
		->and($blocks[0])->toContain('SELECT')->not->toContain('DELETE')
		->and($blocks[1])->toContain('DELETE')->not->toContain('SELECT');
});

test('format_permissions prints nothing for an empty permission set', function () {
	expect(format_permissions([]))->toBe('');
});

/**
 * Run the unchanged output section of cli/show_perms.php for a permission set
 * and return what it printed.
 *
 * @param array $perms  Permissions as returned by db_get_permissions()
 * @param bool  $json   Whether the --json option was given
 *
 * @return string The printed output
 */
function show_perms_output(array $perms, bool $json) : string {
	$region = cacti_fixture_source_region(
		dirname(__DIR__, 3) . '/cli/show_perms.php',
		'/^(if \(\$output_json\) \{.*?^\}\n)/ms',
		''
	);

	$output_json   = $json;
	$output_grants = false;

	ob_start();

	try {
		require $region;
	} finally {
		$output = ob_get_clean();
	}

	return $output;
}

test('the command prints the formatted permissions of every database', function () {
	$output = show_perms_output(['cacti' => ['SELECT' => true], 'mysql' => ['DELETE' => false]], false);

	expect($output)->toBe(format_permissions(['cacti' => ['SELECT' => true], 'mysql' => ['DELETE' => false]]))
		->and($output)->toContain(' mysql' . PHP_EOL);
});

test('the command prints the permissions as lowercase JSON with --json', function () {
	$output = show_perms_output(['Cacti' => ['SELECT' => true]], true);

	expect(json_decode($output, true))->toBe(['cacti' => ['select' => true]]);
});
