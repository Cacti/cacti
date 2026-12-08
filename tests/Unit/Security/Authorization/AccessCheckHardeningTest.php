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
 * Access check hardening ported to 1.2.x from #9017: automation credential
 * columns, tree/branch/site fail-closed filters, group realm enablement,
 * realtime enablement, graph source realm, report and tree node AJAX
 * actions, external links and guest account enablement.
 */

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function access_check_hardening_root() : string {
	return dirname(__DIR__, 4);
}

function access_check_hardening_source(string $file) : string {
	return (string) file_get_contents(access_check_hardening_root() . '/' . $file);
}

function access_check_hardening_slice(string $src, string $start, string $end) : string {
	$from = strpos($src, $start);

	if ($from === false) {
		return '';
	}

	$to = strpos($src, $end, $from + strlen($start));

	return $to === false ? '' : substr($src, $from, $to - $from);
}

function access_check_hardening_function(string $file, string $function) : string {
	$src = access_check_hardening_source($file);

	if (!preg_match('/^function ' . preg_quote($function, '/') . '\(.*?^\}/ms', $src, $match)) {
		return '';
	}

	return $match[0];
}

if (!function_exists('CactiAccessCheckHardening\\cacti_automation_is_sensitive_host_field')) {
	cacti_fixture_source_function(access_check_hardening_root() . '/lib/auth.php', 'cacti_automation_is_sensitive_host_field', 'CactiAccessCheckHardening');
}

test('#9017: automation rule fields reject sensitive host SNMP credential columns', function (string $field, bool $expected) {
	expect(\CactiAccessCheckHardening\cacti_automation_is_sensitive_host_field($field))->toBe($expected);
})->with(array(
	'community'           => array('snmp_community', true),
	'prefixed community'  => array('h.snmp_community', true),
	'mixed case password' => array('ht.SNMP_Password', true),
	'priv passphrase'     => array('h.snmp_priv_passphrase', true),
	'auth protocol'       => array('snmp_auth_protocol', true),
	'priv protocol'       => array('snmp_priv_protocol', true),
	'username'            => array('snmp_username', true),
	'context'             => array('snmp_context', true),
	'engine id'           => array('snmp_engine_id', true),
	'padded'              => array(' snmp_community ', true),
	'hostname'            => array('h.hostname', false),
	'snmp version'        => array('h.snmp_version', false),
	'description'         => array('description', false),
	'empty'               => array('', false),
));

test('#9017: every automation rule save path anchors the field and rejects credential columns', function (string $file, string $start, string $end) {
	$block = access_check_hardening_slice(access_check_hardening_source($file), $start, $end);

	expect($block)->not->toBe('')
		->and($block)->toContain('cacti_automation_is_sensitive_host_field($save[\'field\'])')
		->and($block)->toMatch('/preg_match\(\'\/\^\(\?:\(\?:[a-z|]+\)\\\\\.\)\?\[A-Za-z0-9_\]\+\$\/\', \$save\[\'field\'\]\)/')
		->and($block)->not->toContain("preg_replace('/[^a-zA-Z0-9_]/', '', \$field_name)");
})->with(array(
	'graph rule item'  => array('automation_graph_rules.php', "isset_request_var('save_component_automation_graph_rule_item')", 'sql_save($save, \'automation_graph_rule_items\')'),
	'graph match item' => array('automation_graph_rules.php', "isset_request_var('save_component_automation_match_item')", 'sql_save($save, \'automation_match_rule_items\')'),
	'tree match item'  => array('automation_tree_rules.php', "isset_request_var('save_component_automation_match_item')", 'sql_save($save, \'automation_match_rule_items\')'),
	'tree action item' => array('automation_tree_rules.php', "isset_request_var('save_component_automation_tree_rule_item')", 'sql_save($save, \'automation_tree_rule_items\')'),
));

test('#9017: cacti_authorize_has_realm() only honours realms from enabled groups', function () {
	$fn = access_check_hardening_function('lib/auth.php', 'cacti_authorize_has_realm');

	expect($fn)->toContain('INNER JOIN user_auth_group AS uag')
		->and($fn)->toContain('ON uag.id = ugr.group_id')
		->and($fn)->toContain("AND uag.enabled = 'on'");
});

test('#9017: get_allowed_tree_content() fails closed for no trees or a tree outside the allowed set', function () {
	$fn = access_check_hardening_function('lib/auth.php', 'get_allowed_tree_content');

	expect($fn)->toMatch('/if \(!cacti_sizeof\(\$trees\)\) \{\s*return array\(\);/')
		->and($fn)->toMatch('/if \(!isset\(\$trees\[\(int\) \$tree_id\]\)\) \{\s*return array\(\);/')
		->and($fn)->toContain("gt.enabled = 'on'")
		->and($fn)->not->toContain('} elseif (cacti_sizeof($trees)) {');
});

test('#9017: get_allowed_branches() fails closed and scopes device lookups to the user', function () {
	$fn = access_check_hardening_function('lib/auth.php', 'get_allowed_branches');

	expect($fn)->toContain('get_allowed_trees(false, false, \'\', \'\', \'\', $tree_rows, $user_id)')
		->and($fn)->toMatch('/if \(!cacti_sizeof\(\$trees\)\) \{\s*\$total_rows = 0;\s*return array\(\);/')
		->and($fn)->toContain("get_allowed_devices('', 'description', '', \$host_rows, \$user_id)")
		->and($fn)->not->toContain("get_allowed_devices('', 'description', '', \$total_rows)")
		->and($fn)->toContain("'AND 1 = 0'")
		->and($fn)->not->toMatch('/WHERE gti\.host_id > 0\s+AND \$sql_where/');
});

test('#9017: get_allowed_sites() casts the site id and restricts non-simple permissions to permitted devices', function () {
	$fn = access_check_hardening_function('lib/auth.php', 'get_allowed_sites');

	expect($fn)->toContain("' s.id=' . (int) \$site_id")
		->and($fn)->toMatch('/if \(\$auth_method > 0 && \$user_id === 0\) \{\s*if \(!isset\(\$_SESSION\[\'sess_user_id\'\]\)\) \{\s*return array\(\);/')
		->and($fn)->toContain('!get_simple_device_perms($user_id)')
		->and($fn)->toContain("array_map('intval', array_column(\$hosts, 'id'))")
		->and($fn)->toContain("'h.id IN ('");
});

test('#9017: graph source output requires the graph source realm', function () {
	$block = access_check_hardening_slice(access_check_hardening_source('graph.php'), "case 'properties':", "\$graph_data_array['print_source'] = true;");

	expect($block)->toContain('if (!is_realm_allowed(27)) {')
		->and($block)->toContain('http_response_code(403)')
		->and($block)->toContain('exit;');

	foreach (array('graph_image.php', 'graph_json.php', 'graph_xport.php', 'graph_realtime.php') as $file) {
		$src = access_check_hardening_source($file);

		expect($src)->toContain("if (!isempty_request_var('show_source') && is_realm_allowed(27)) {")
			->and($src)->not->toContain("if (!isempty_request_var('show_source')) {");
	}
});

test('#9017: graph_realtime.php refuses every action with 403 while realtime is disabled', function () {
	$src        = access_check_hardening_source('graph_realtime.php');
	$enabledPos = strpos($src, "if (read_config_option('realtime_enabled') != 'on') {");
	$switchPos  = strpos($src, "switch (get_request_var('action')) {");

	expect($enabledPos)->not->toBeFalse()
		->and($enabledPos)->toBeLessThan($switchPos)
		->and(substr($src, $enabledPos, $switchPos - $enabledPos))->toContain('http_response_code(403)')
		->and(substr_count($src, "read_config_option('realtime_enabled')"))->toBe(1)
		->and($src)->toContain('cacti_validate_realtime_hash(');
});

test('#9017: graph_view.php ajax_reports requires POST, CSRF, a reports realm and graph access', function () {
	$src   = access_check_hardening_source('graph_view.php');
	$block = access_check_hardening_slice($src, "case 'ajax_reports':", "case 'update_timespan':");

	expect($block)->toContain("\$_SERVER['REQUEST_METHOD'] !== 'POST'")
		->and($block)->toContain("header('Allow: POST');")
		->and($block)->toContain('http_response_code(405)')
		->and($block)->toContain('csrf_check(false)')
		->and($block)->toContain('!is_realm_allowed(21) && !is_realm_allowed(22)')
		->and($block)->toContain('$local_graph_id = (int) trim($item);')
		->and($block)->toContain('!is_graph_allowed($local_graph_id)')
		->and(strpos($block, '!is_graph_allowed($local_graph_id)'))->toBeLessThan(strpos($block, 'reports_add_graphs('))
		->and($src)->toContain('loadPageUsingPost(strURL, { __csrf_magic: csrfMagicToken });');
});

test('#9017: graph_view.php get_node requires the tree view before resolving the tree', function () {
	$block = access_check_hardening_slice(access_check_hardening_source('graph_view.php'), "case 'get_node':", "case 'tree_content':");

	expect($block)->toContain("if (!is_view_allowed('show_tree')) {")
		->and(strpos($block, "is_view_allowed('show_tree')"))->toBeLessThan(strpos($block, 'read_user_setting('))
		->and(strpos($block, '!is_tree_allowed($tree_id)'))->toBeLessThan(strpos($block, 'api_tree_get_main('));
});

test('#9017: link.php authenticates before loading the external link', function () {
	$src     = access_check_hardening_source('link.php');
	$authPos = strpos($src, "include('./include/auth.php');");

	expect($src)->toContain("\$user_auth_realm_filenames['link.php'] = -1;")
		->and($authPos)->not->toBeFalse()
		->and($authPos)->toBeLessThan(strpos($src, 'FROM external_links'))
		->and($src)->toContain('is_realm_allowed($page[\'id\']+10000)')
		->and($src)->toContain('cacti_path_is_within($file, $basepath)');
});

test('#9017: include/auth.php only binds an enabled guest account and ends disabled guest sessions', function () {
	$block = access_check_hardening_slice(access_check_hardening_source('include/auth.php'), 'if (isset($guest_account)) {', 'If we are a guest user in a non-guest area');

	/* get_guest_account() returns 0 for a disabled guest, which would skip revocation */
	expect($block)->not->toContain('(int) get_guest_account()')
		->and($block)->toMatch('/\$guest_user_id = \(int\) db_fetch_cell_prepared\(\'SELECT id\s+FROM user_auth\s+WHERE username = \?\s+OR id = \?\'/')
		->and($block)->toContain('AND enabled = "on"')
		->and($block)->toMatch('/if \(cacti_sizeof\(\$guest_user\)\) \{\s*\$_SESSION\[\'sess_user_id\'\] = \$guest_user_id;/')
		->and($block)->toContain("\$current_user['enabled'] != 'on'")
		->and($block)->toContain('cacti_session_destroy();')
		->and($block)->not->toMatch('/\breturn\s+true\s*;/');
});
