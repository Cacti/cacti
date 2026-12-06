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

require_once dirname(__DIR__, 3) . '/Helpers/SecurityTestHelpers.php';

test('the content pane checks the publication of the selected tree before rendering', function (string $case, bool $denied) : void {
	$probe = var_export(dirname(__DIR__, 3) . '/fixtures/Core/TreeContentPublishedProbe.php', true);
	$input = var_export($case, true);

	$result = cacti_test_run_isolated_php_json("\$argv = ['probe', $input]; require $probe;");

	expect($result['denied'])->toBe($denied)
		->and($result['rendered'])->toBe($denied ? [] : [7]);
})->with([
	'published and permitted'   => ['published', false],
	'unpublished and permitted' => ['unpublished', true],
	'published and forbidden'   => ['forbidden', true],
	'missing and permitted'     => ['missing', true],
]);
