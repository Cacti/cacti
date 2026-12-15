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
 * Source-level test for cmd.php's reindex foreach. Each $reindex item
 * runs through a switch on $index_item['action']; the default branch
 * only logs and does not assign $output. Without an explicit reset the
 * assert comparison further down compares the new index against the
 * previous iteration's $output, leading to spurious assert pass/fail
 * decisions. $output is emptied at the top of the body, after
 * $assert_fail is reset, and before the action switch.
 */

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$source = file_get_contents(__DIR__ . '/../../../../cmd.php');

test('cmd.php parses and still contains the reindex foreach', function () use ($source) {
	expect($source)->toContain('foreach ($reindex as $index_item)');
	expect($source)->toContain('switch ($index_item[\'action\'])');
});

test('$output is emptied inside the reindex foreach before the action switch', function () use ($source) {
	$loopStart   = strpos($source, 'foreach ($reindex as $index_item)');
	expect($loopStart)->not->toBeFalse();

	$switchStart = strpos($source, 'switch ($index_item[\'action\'])', $loopStart);
	expect($switchStart)->not->toBeFalse();

	$body = substr($source, $loopStart, $switchStart - $loopStart);

	expect($body)->toMatch('/^\s*\$assert_fail = false;$/m')
		->and($body)->toMatch('/^\s*\$output = \'\';$/m');
});

test('an unhandled action compares an empty value and not the previous one', function () {
	$state = cacti_fixture_source_block(
		dirname(__DIR__, 4) . '/cmd.php',
		'CmdReindexLoopState',
		'/foreach \(\$reindex as \$index_item\) \{(.*?)\$log_arg1/s',
		array('output' => '42', 'assert_fail' => true)
	);

	expect($state['output'])->toBe('')
		->and($state['assert_fail'])->toBeFalse();
});
