<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The graph wrapper title font size is free text in the settings and is
 * escaped.  The probe loads the production html_graph_area() unchanged and
 * replaces only its I/O boundaries; graph.php prints the same attribute from
 * its page body, so its two sinks are checked in source.
 */

test('graph wrapper title font size stays inside its attribute', function () {
	$root = dirname(__DIR__, 4);
	$out  = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tests/fixtures/Core/FollowupSinkMarkup.php') . ' 2>&1');

	expect($out)->toContain('"passed":1');

	$source = (string) file_get_contents($root . '/graph.php');

	expect(substr_count($source, "title_font_size='<?php print html_escape("))->toBe(2);
	expect($source)->not->toContain("title_font_size='<?php print ((read_user_setting");
});
