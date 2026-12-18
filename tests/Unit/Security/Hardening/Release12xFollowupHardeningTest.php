<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

$root = dirname(__DIR__, 4);

test('host.php filters bulk selected_items with is_device_allowed()', function () use ($root) {
	$source = file_get_contents($root . '/host.php');
	$pos = strpos($source, 'function form_actions()');
	$body = substr($source, $pos, 1200);

	expect($body)->toContain('is_device_allowed(');
});

test('api_graph_remove_multi() uses prepared DELETE statements with intval-cast IDs', function () use ($root) {
	$source = file_get_contents($root . '/lib/api_graph.php');
	$pos = strpos($source, 'function api_graph_remove_multi(');
	$body = substr($source, $pos, 1600);

	expect($body)->toContain('db_execute_prepared(')
		->and($body)->toContain("array_map('intval'")
		->and($body)->not->toContain('DELETE FROM graph_local WHERE id IN ($ids_to_delete)');
});

test('clog_admin() and clog_authorized() recompute realm permissions instead of trusting stale session cache', function () use ($root) {
	$source = file_get_contents($root . '/lib/functions.php');
	$authPos = strpos($source, 'function clog_authorized()');
	$authBody = substr($source, $authPos, 600);

	expect($authBody)->not->toContain("if (!isset(\$_SESSION['sess_clog_level']))")
		->and($authBody)->toContain('is_realm_allowed(18)');
});

test('lib/functions.php escapes email_test() HTML output and redacts dsv_log() data', function () use ($root) {
	$source = file_get_contents($root . '/lib/functions.php');

	$emailPos = strpos($source, 'function email_test(');
	$emailBody = substr($source, $emailPos, 3500);
	expect($emailBody)->toContain('html_escape($errors)')
		->and($emailBody)->toContain('html_escape($ping_results)');

	$dsvPos = strpos($source, 'function dsv_log(');
	$dsvBody = substr($source, $dsvPos, 400);
	expect($dsvBody)->toContain('cacti_redact_sensitive');
});

test('auth_changepassword.php validates ref host without untrusted gethostbyname() DNS lookup', function () use ($root) {
	$source = file_get_contents($root . '/auth_changepassword.php');

	expect($source)->not->toContain('gethostbyname($ref_parts[\'host\'])');
});
