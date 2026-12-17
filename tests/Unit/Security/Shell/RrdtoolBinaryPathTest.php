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

/*
 * Cacti starts RRDtool through a shell in several places. escapeshellcmd() leaves a space alone, so
 * an RRDtool path with one ran another program. The path must reach the shell as one word.
 */

namespace RrdtoolBinaryPath;

require_once dirname(__DIR__, 4) . '/tests/Helpers/SourceSlice.php';

function read_config_option(string $name) : string {
	return $GLOBALS['rrdtool_binary_path'];
}

beforeAll(function () : void {
	foreach (['cacti_escapeshellarg', 'cacti_escapeshellcmd'] as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/functions.php', $function, __NAMESPACE__);
	}
});

afterAll(function () : void {
	unset($GLOBALS['rrdtool_binary_path']);
});

test('RRDtool is started by its whole path', function (string $file, int $launches) : void {
	$source = file_get_contents(dirname(__DIR__, 4) . '/' . $file);
	$binary = '(?:read_config_option\(\'path_rrdtool\'\)|\$rrdtool_bin|\$rrdtool)';

	expect(preg_match_all('/cacti_escapeshell(?:arg|cmd)\((?:\(string\) )?' . $binary . '\)/', $source, $matches))->toBe($launches);

	$GLOBALS['rrdtool_binary_path'] = $rrdtool = $rrdtool_bin = "/opt/rrd tool's/a;b \$HOME";

	foreach ($matches[0] as $expression) {
		$word = eval('namespace ' . __NAMESPACE__ . '; return ' . $expression . ';');

		expect(shell_exec('printf "[%s]" ' . $word))->toBe('[' . $rrdtool . ']');
	}
})->with([
	'version check'     => ['lib/functions.php', 2],
	'technical support' => ['support.php', 1],
	'spike removal'     => ['lib/spikekill.php', 2],
	'range change'      => ['cli/float_rrdfiles.php', 2],
	'heartbeat change'  => ['cli/update_heartbeat.php', 1],
	'splicing'          => ['cli/splice_rrd.php', 4]
]);
