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
 * cmd.php's get_max_column_width() parses the width out of the "output"
 * column type of poller_output and poller_output_boost. It expects a
 * "type(n)" column. The install schema and the 1.0.0 and 1.1.6 upgrades make
 * both columns varchar(512), so that is the shape it meets on a supported
 * database; the width only decides which values poller debug reports as long.
 */

namespace CmdMaxColumnWidthFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function db_fetch_row($sql, $log = true, $conn = false) {
	return $GLOBALS['cmd_width_columns'][strpos($sql, 'poller_output_boost') !== false ? 'boost' : 'output'];
}

test('the install schema gives both output columns a width', function () {
	$schema = file_get_contents(dirname(__DIR__, 4) . '/cacti.sql');

	foreach (array('poller_output', '`poller_output_boost`') as $table) {
		expect(preg_match('/CREATE TABLE ' . preg_quote($table, '/') . ' \((.*?)\n\)/s', $schema, $match))->toBe(1)
			->and($match[1])->toMatch('/^\s*`?output`? varchar\(512\)/m');
	}
});

test('the debug width is the narrower of the two output columns', function ($output, $boost, $width) {
	if (!function_exists(__NAMESPACE__ . '\\get_max_column_width')) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/cmd.php', 'get_max_column_width', __NAMESPACE__);
	}

	$GLOBALS['cmd_width_columns'] = array(
		'output' => array('Field' => 'output', 'Type' => $output),
		'boost'  => array('Field' => 'output', 'Type' => $boost),
	);

	expect((int) get_max_column_width())->toBe($width);
})->with(array(
	'install schema'     => array('varchar(512)', 'varchar(512)', 512),
	'narrower boost'     => array('varchar(512)', 'varchar(255)', 255),
));
