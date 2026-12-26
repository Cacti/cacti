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
 * form_continue_confirmation() renders an 'extra' textbox's 'width' as the
 * input's maxlength.  The Duplicate dialogs' name and title format inputs
 * were given 'width' => 25, so a name such as 'udp/net - udp In Datagrams'
 * could not be typed.  1.2.x allowed 255 characters in all of them.  The
 * probe runs each page's unchanged bulk-action handler up to its dialogs.
 */

test('duplicate dialogs accept names as long as 1.2.x did', function () {
	$pipes   = [];
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/Fixtures/Core/DuplicateNameFormat.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	expect(is_resource($process))->toBeTrue();
	$output = stream_get_contents($pipes[1]);
	$errors = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$status = proc_close($process);

	$verdict = json_decode((string) $output, true, 512, JSON_THROW_ON_ERROR);

	expect($verdict['failures'])->toBe([])
		->and($status)->toBe(0, $errors)
		->and(array_keys($verdict['pages']))->toHaveCount(14)
		->and($verdict['pages']['data_templates'][0])->toMatchArray(['name' => 'title_format', 'width' => 255, 'size' => 30]);
});