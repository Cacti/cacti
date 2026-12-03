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
 * Runs the output-context probe for the box header buttons, graph drilldown
 * icons, graph view tabs, graph detail views and report tabs in its own
 * process, so its stubs stay out of the suite.
 */

test('rendered header, graph and report markup keeps values in their output context', function () {
	$pipes   = [];
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/fixtures/Core/RenderOutputContext.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	expect(is_resource($process))->toBeTrue();
	$output = stream_get_contents($pipes[1]);
	$errors = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	expect(proc_close($process))->toBe(0)->and($errors)->toBe('');
	expect(json_decode($output, true, 512, JSON_THROW_ON_ERROR)['passed'])->toBe(8);
});

test('the tree pane encodes the host group data as a JavaScript literal', function () {
	$source = file_get_contents(dirname(__DIR__, 4) . '/lib/html_tree.php');

	expect($source)->toContain('var hgd         = <?php print cacti_js_encode($host_group_data); ?>;')
		->and($source)->not->toContain("'<?php print \$host_group_data; ?>'");
});
