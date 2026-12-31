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
 * #9017: graph source output, real-time, report additions, tree nodes,
 * external links, disabled guest sessions and permission resets must be
 * gated on the server before the action runs.
 */

namespace GraphTreeAndPermissionGatesTest;

$root = dirname(__DIR__, 4);

/**
 * Returns a top level function body from a source file.
 *
 * @param string $file     Source file contents.
 * @param string $function Function name.
 *
 * @return string Function source.
 */
function graph_access_gate_function(string $file, string $function) : string {
	$matched = preg_match('/^function ' . preg_quote($function, '/') . '\(.*?^}\R/ms', $file, $matches);

	expect($matched)->toBe(1);

	return $matches[0];
}

test('RRDtool graph source requires the graph action icons realm', function () use ($root) : void {
	foreach (['graph_image.php', 'graph_json.php', 'graph_xport.php', 'graph_realtime.php'] as $page) {
		$source = file_get_contents($root . '/' . $page);

		expect($source)->toContain("if (!ierv('show_source') && is_realm_allowed(27)) {")
			->and($source)->not->toContain("if (!ierv('show_source')) {");
	}

	$properties = graph_access_gate_function(file_get_contents($root . '/lib/html_graph.php'), 'html_graph_properties');

	expect(strpos($properties, 'is_realm_allowed(27)'))->toBeLessThan(strpos($properties, "print_source'] = true"))
		->and($properties)->toContain('http_response_code(403)');
});

test('disabled real-time is refused before any action is dispatched', function () use ($root) : void {
	$source = file_get_contents($root . '/graph_realtime.php');
	$check  = strpos($source, "read_config_option('realtime_enabled') != 'on'");

	expect($check)->not->toBeFalse()
		->and($check)->toBeLessThan(strpos($source, 'set_default_action();'))
		->and(substr_count($source, "read_config_option('realtime_enabled')"))->toBe(1)
		->and(substr($source, $check, 200))->toContain('http_response_code(403)');
});

test('adding graphs to a report requires a CSRF protected POST, a reports realm and graph access', function () use ($root) : void {
	$source  = file_get_contents($root . '/lib/html_graph.php');
	$reports = graph_access_gate_function($source, 'html_graph_get_reports');
	$add     = strpos($reports, 'reports_add_graphs(');

	expect(strpos($reports, 'csrf_require_post();'))->toBeLessThan($add)
		->and(strpos($reports, '!is_realm_allowed(21) && !is_realm_allowed(22)'))->toBeLessThan($add)
		->and(strpos($reports, 'is_graph_allowed($local_graph_id)'))->toBeLessThan($add)
		->and($reports)->toContain('$local_graph_id <= 0');

	expect($source)->toContain("postUrl({ url: 'graph_view.php?action=ajax_reports&header=false' }, {")
		->and($source)->toContain('__csrf_magic: csrfMagicToken,')
		->and($source)->not->toContain("strURL = 'graph_view.php?action=ajax_reports'");
});

test('tree nodes require tree view access before any lookup', function () use ($root) : void {
	$node = graph_access_gate_function(file_get_contents($root . '/lib/html_tree.php'), 'html_tree_get_node');

	expect(strpos($node, "is_view_allowed('show_tree')"))->toBeLessThan(strpos($node, "isrv('tree_id')"))
		->and($node)->toContain('http_response_code(403)');
});

test('external links authenticate before loading the link and keep the per-link realm', function () use ($root) : void {
	$source = file_get_contents($root . '/link.php');
	$auth   = strpos($source, "require('./include/auth.php');");

	expect($auth)->not->toBeFalse()
		->and(strpos($source, "\$user_auth_realm_filenames['link.php'] = -1;"))->toBeLessThan($auth)
		->and($auth)->toBeLessThan(strpos($source, 'FROM external_links'))
		->and($source)->toContain("is_realm_allowed(\$page['id'] + 10000)");
});

test('a session bound to a disabled guest account is ended without a guest pass-through', function () use ($root) : void {
	$source = file_get_contents($root . '/include/auth.php');
	$start  = strpos($source, '$disabled_guest_id');
	$guest  = strpos($source, 'if (isset($guest_account)) {');

	expect($start)->not->toBeFalse()
		->and($start)->toBeLessThan($guest)
		->and(substr($source, $start, 600))->toContain("AND enabled != 'on'")
		->and(substr($source, $start, 600))->toContain('cacti_session_destroy();');

	$block = substr($source, $guest, strpos($source, 'If we are a guest user in a non-guest area') - $guest);

	expect($block)->not->toContain('return true');
});

test('permission changes from the command line reset cached permissions', function () use ($root) : void {
	$source = file_get_contents($root . '/lib/Console/Command/AddPermsCommand.php');

	expect(strpos($source, 'reset_user_perms((int) $id);'))->toBeGreaterThan(strpos($source, 'REPLACE INTO user_auth_perms'));
});

test('an invalid path name stops a file path setting from being saved', function () use ($root) : void {
	$source = file_get_contents($root . '/settings.php');

	expect($source)->toMatch('/if \(\$continue && gnrv\(\$field_name\) != \'\' && !is_valid_pathname\(gnrv\(\$field_name\)\)\) \{.*?\$errors\[36\]\s*= 36;\s*\$continue\s*= false;/s');
});

test('group copies are all or nothing and report failure', function () use ($root) : void {
	$source = file_get_contents($root . '/user_group_admin.php');
	$copy   = graph_access_gate_function($source, 'user_group_copy');

	expect($copy)->toContain(': bool {')
		->and($copy)->toContain('db_begin_transaction()')
		->and($copy)->toContain('db_rollback_transaction();')
		->and($copy)->toContain('return db_commit_transaction();')
		->and($copy)->toContain('SELECT ?, item_id, type')
		->and($copy)->toContain('SELECT ?, realm_id')
		->and($source)->toContain("if (!user_group_copy(\$selected_items[\$i], gnrv('group_prefix'))) {");
});

test('the basic mapfile warning is only logged while signing in', function () use ($root) : void {
	$basic = graph_access_gate_function(file_get_contents($root . '/lib/auth.php'), 'get_basic_auth_username');

	expect($basic)->toContain('if (!$found && !isset($_SESSION[SESS_USER_ID])) {');
});
