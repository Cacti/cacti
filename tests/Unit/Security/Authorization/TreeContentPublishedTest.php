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

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('the tree content pane renders only a published tree the user may see', function () : void {
	$probe = dirname(__DIR__, 3) . '/fixtures/Core/TreeContentPublishedProbe.php';

	expect(cacti_test_isolated_probe($probe, ['published']))->toBe(['denied' => false, 'rendered' => [7]])
		->and(cacti_test_isolated_probe($probe, ['unpublished']))->toBe(['denied' => true, 'rendered' => []])
		->and(cacti_test_isolated_probe($probe, ['forbidden']))->toBe(['denied' => true, 'rendered' => []]);
});

test('the tree content pane refuses a branch or device the tree navigation hides', function () : void {
	$probe = dirname(__DIR__, 3) . '/fixtures/Core/TreeContentPublishedProbe.php';

	expect(cacti_test_isolated_probe($probe, ['node']))->toBe(['denied' => false, 'rendered' => [7]])
		->and(cacti_test_isolated_probe($probe, ['hidden_node']))->toBe(['denied' => true, 'rendered' => []]);
});