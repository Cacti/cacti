<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Output-layer follow-ups: the stored base_url setting shown in the login
 * provider field descriptions is escaped, the graph wrapper title font size is
 * escaped, and form_continue_confirmation() falls back to action id 1 under the
 * 'general' key it later reads.  The probe loads the production functions
 * unchanged and replaces only their I/O boundaries.
 */

test('login provider, confirmation form and graph wrapper output stays inert', function () {
	$root = dirname(__DIR__, 4);
	$out  = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tests/fixtures/Core/FollowupSinkMarkup.php') . ' 2>&1');

	expect($out)->toContain('"passed":4');
});
