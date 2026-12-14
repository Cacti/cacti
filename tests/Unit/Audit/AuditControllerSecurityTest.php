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
 * Static checks that audit.php, lib/audit.php and include/js/audit.js keep the
 * guards that make the Audit Log controller and its admin actions safe
 * (POST-only mutation, CSRF checks, Audit Log Admin authorization and
 * request-operation verification), and that core calls the Audit Log
 * directly where the plugin used to hook in.
 */

$root       = dirname(__DIR__, 3);
$controller = file_get_contents($root . '/audit.php');
$functions  = file_get_contents($root . '/lib/audit.php');
$javascript = file_get_contents($root . '/include/js/audit.js');

test('audit.php keeps the controller security guards', function () use ($controller) {
	foreach ([
		"\$_SERVER['REQUEST_METHOD'] !== 'POST'",
		'audit_user_is_admin()',
		'csrf_check(false)',
		'html_escape($data',
		"__('Outcome Reason:')",
		"header('Content-Type: text/csv; charset=UTF-8')",
		'fputcsv(',
		"case 'syslog_test':",
		"case 'syslog_retry':",
		'audit_syslog_test_delivery()',
		'audit_syslog_retry_dead_letters()',
		'if (!is_array($data) || cacti_sizeof($data) === 0)',
		"if (db_table_exists('audit_syslog_delivery'))",
		'cacti_sizeof($syslog) > 0',
	] as $guard) {
		expect($controller)->toContain($guard);
	}

	// Purge, the Syslog test and the dead-letter retry each check the admin realm and the CSRF token
	expect(substr_count($controller, 'audit_user_is_admin()'))->toBeGreaterThanOrEqual(4)
		->and(substr_count($controller, 'csrf_check(false)'))->toBeGreaterThanOrEqual(3);
});

test('a manual purge keeps events whose Syslog delivery is still in flight', function () use ($controller) {
	$start = strpos($controller, 'function audit_purge(');
	$body  = substr($controller, $start, strpos($controller, "\n}\n", $start) - $start);

	// A claimed send that fails must stay retryable, as the retention purge in lib/audit.php keeps it
	expect(substr_count($body, "state IN ('pending', 'retry', 'sending', 'dead_letter')"))->toBe(2);
});

test('the list reads only the columns it shows, not the request data or details', function () use ($controller) {
	$start = strpos($controller, 'function audit_log(');
	$body  = substr($controller, $start, strpos($controller, "\n}\n", $start) - $start);

	expect($body)->not->toContain('SELECT audit_log.*')
		->toContain('audit_log.event_type, audit_log.target_type, user_auth.username')
		->not->toContain('audit_log.post')
		->not->toContain('audit_log.details');
});

test('selecting the cli user filters the list, the export and the search on user 0', function () use ($controller) {
	// isempty_request_var() takes 0 for empty, which left the cli choice unfiltered
	expect(substr_count($controller, "get_request_var('user_id') != '-1'"))->toBe(3)
		->and($controller)->not->toContain("isempty_request_var('user_id')");
});

test('the manual and retention purges keep events still waiting to be queued for Syslog, running requests included', function () use ($controller) {
	$start = strpos($controller, 'function audit_purge(');
	$body  = substr($controller, $start, strpos($controller, "\n}\n", $start) - $start);
	$lib   = file_get_contents(CACTI_PATH_BASE . '/lib/audit.php');

	// An enqueue that failed leaves only syslog_status for the poller to reconcile from
	expect($body)->toContain("OR (? = 1 AND syslog_status = 'pending' AND (request_status <> 'started' OR event_time > DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 DAY)))")
		->toContain("AND NOT (? = 1 AND syslog_status = 'pending' AND (request_status <> 'started' OR event_time > DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 DAY)))")
		->toContain('$awaiting_syslog = audit_syslog_enabled() ? 1 : 0;')
		->and($lib)->toContain("AND NOT (? = 1 AND syslog_status = 'pending' AND (request_status <> 'started' OR event_time > DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 DAY)))\n\t\t\t\t\tORDER BY id\n\t\t\t\t\tLIMIT 10000\",\n\t\t\t\t\t[\$cutoff->format('Y-m-d H:i:s'), audit_syslog_enabled() ? 1 : 0]);");
});

test('the CSV export reads the log in bounded batches up to a fixed last id', function () use ($controller) {
	$start = strpos($controller, 'function audit_export_rows(');
	$body  = substr($controller, $start, strpos($controller, "\n}\n", $start) - $start);

	expect($body)->toContain("\$last_id = (int) db_fetch_cell('SELECT MAX(id) FROM audit_log');")
		->toContain("WHERE audit_log.id > ?\n\t\t\tAND audit_log.id <= ?")
		->toContain("ORDER BY audit_log.id\n\t\t\tLIMIT \$batch_size\"")
		->toContain("SELECT audit_log.*, user_auth.username\n\t\t\tFROM audit_log\n\t\t\tLEFT JOIN user_auth")
		->toContain('} while (cacti_sizeof($events) == $batch_size);');

	// csrf.php buffers the page, which would hold the whole file in memory
	expect(strpos($body, "while (ob_get_level() > 0) {\n\t\tob_end_clean();\n\t}"))->toBeLessThan(strpos($body, "fopen('php://output', 'w')"))
		->and(strpos($body, 'ob_end_clean();'))->not->toBeFalse();

	// The export's own event is recorded after the snapshot, so it is not part of the export
	expect(strpos($body, '$last_id ='))->toBeLessThan(strpos($body, 'audit_export_record('));
});

test('an anonymous or CLI event is never shown as the viewing user', function () use ($controller) {
	// get_username(0) returns the current session user, so events name their user through audit_event_actor_name()
	expect($controller)->toContain('$name = audit_event_actor_name($data);')
		->toContain("\t\taudit_event_actor_name(\$event),\n")
		->not->toContain("get_username(\$data['user_id'])")
		->not->toContain("get_username(\$event['user_id'])");
});

test('plugin_manage.php refuses an integrated plugin before loading it', function () use ($root) {
	$source = file_get_contents($root . '/cli/plugin_manage.php');
	$guard  = strpos($source, 'if (in_array($plugin, $plugins_integrated, true)) {');

	expect($guard)->not->toBeFalse()
		->and($guard)->toBeLessThan(strpos($source, 'plugin_installer()->install($plugin)'))
		->and($guard)->toBeLessThan(strpos($source, 'plugin_installer()->upgrade($plugin)'))
		->and($guard)->toBeLessThan(strpos($source, 'plugin_installer()->uninstall($plugin)'));
});

test('audit.php is a core page that loads its script from include/js', function () use ($controller) {
	expect($controller)->toContain("require('./include/auth.php');")
		->toContain("get_md5_include_js('include/js/audit.js')")
		->not->toContain('plugins/audit')
		->not->toContain("chdir('../../')");
});

test('audit.php sanitizes the filter and escapes values written into attributes', function () use ($controller, $functions) {
	// Each filter control has a label and the layout table is presentational
	expect($controller)->toContain("<table class='filterTable' role='presentation'>")
		->toContain("<label for='filter'>")
		->toContain("<label for='event_page'>")
		->toContain("<label for='user_id'>")
		->toContain("<label for='rows'>");
	expect($controller)->toContain("'filter'  => FILTER_CALLBACK,\n\t\t\t'pageset' => true,\n\t\t\t'default' => '',\n\t\t\t'options' => ['options' => 'sanitize_search_string']")
		->toContain("value='<?php print html_escape_attr(get_request_var('filter')); ?>'")
		->toContain("print \"<option value='\" . html_escape_attr(\$page) . \"'\";")
		->not->toMatch("/(value|title|data-confirm)='[^']*\\b(html_escape|__esc)\\(/")
		->not->toContain('html_escape_request_var(');

	// Redirects go through cacti_redirect(), which only allows local paths
	expect($functions)->toContain("cacti_redirect('settings.php', ['tab' => 'audit']);")
		->not->toContain("header('Location");
});

test('Audit Log Admin is core realm 32', function () use ($functions) {
	expect($functions)->toContain("function audit_user_is_admin(): bool {\n\treturn is_realm_allowed(32);\n}")
		->not->toContain('api_plugin_user_realm_auth(')
		->not->toContain("'audit_purge.php'");
});

test('lib/audit.php keeps operation verification and authentication auditing', function () use ($functions) {
	foreach ([
		'audit_operation_verifier_for_request',
		"'user_realm_permissions'",
		"'realm_permissions_verified'",
		"register_shutdown_function('audit_finalize_on_connection', \$connection, \$audit_id, \$started_at, \$verifier, audit_connection_details(\$connection))",
		'function audit_poll_user_log',
		'function audit_detect_failed_login_volume',
		'function audit_access_denied',
		'function audit_logout_post_session_destroy',
		"'cacti.auth.authorization.denied'",
		"'authentication.logout.completed'",
		"'audit.configuration.denied'",
		"'audit.syslog.configuration.denied'",
		'audit_enforce_syslog_settings_request()',
	] as $fragment) {
		expect($functions)->toContain($fragment);
	}
});

test('include/js/audit.js only changes state with POST requests', function () use ($javascript) {
	expect($javascript)->not->toContain("loadPageNoHeader('audit.php?action=purge")
		->toContain("loadPageUsingPost('audit.php?action=purge")
		->toContain("loadPageUsingPost('audit.php?action=syslog_test")
		->toContain("loadPageUsingPost('audit.php?action=syslog_retry");
});

test('the event details can be reached from the keyboard and show what an event recorded', function () use ($controller, $javascript) {
	expect(substr_count($controller, 'class="linkEditMain" tabindex="0" role="button" aria-haspopup="dialog"'))->toBe(2)
		->and($javascript)->toContain(".on('mouseenter focus', function(event) {")
		->toContain("if (event.key === 'Enter' || event.key === ' ') {")
		->toContain(".on('mouseleave blur', function(event) {")
		->toContain("if (event.type === 'blur' && $(event.relatedTarget).closest('.ui-dialog').find('#audit').length) {")
		->toContain("}).on('focusin', function() {")
		->toContain("if (event.type === 'focus' && auditRestoring) {");

	// An authentication event keeps its user name and result in details, not in the request
	$start = strpos($controller, 'function audit_render_event_details(');
	$body  = substr($controller, $start, strpos($controller, "\n}\n", $start) - $start);

	expect($body)->toContain("audit_json_decode((string) (\$data['details'] ?? ''), \$details_error);")
		->toContain('audit_render_value(audit_redact_sensitive_data($details))');
});

test('include/js/audit.js applies the filter once and keeps the event details open while hovered', function () use ($javascript) {
	// Go is a submit button, so a click handler of its own sent a second request
	expect($javascript)->not->toContain("$('#refresh').click(")
		->toContain("$('#form_audit').submit(function(event) {")
		->not->toContain("$('#dialog')")
		->toContain("$('#audit').closest('.ui-dialog').hover(")
		->toContain('if (auditRequest !== id) {')
		->toContain("encodeURIComponent(id)")
		->not->toContain('title="Audit Event Details"');
});

test('a non-admin save of the Audit settings tab is refused even when it posts no Audit fields', function () use ($functions) {
	$start = strpos($functions, 'function audit_enforce_syslog_settings_request(');
	$body  = substr($functions, $start, strpos($functions, "\n}\n", $start) - $start);

	// settings.php resets every unposted checkbox of the tab, so the admin check comes first
	expect(strpos($body, 'if (!audit_user_is_admin()) {'))->toBeLessThan(strpos($body, 'if (!$has_syslog_fields && !$has_auth_fields) {'));
});

test('core calls the Audit Log where the plugin hooked in', function () use ($root) {
	$sites = [
		'include/global.php'    => ["audit_capture_request();\n\napi_plugin_hook('config_insert');"],
		'logout.php'            => ["audit_logout_pre_session_destroy();\n\n\tapi_plugin_hook('logout_pre_session_destroy');", "audit_logout_post_session_destroy();\n\n\tapi_plugin_hook('logout_post_session_destroy');"],
		'include/auth.php'      => ["audit_access_denied();\n\n\t\t\tif (api_plugin_hook_function('custom_denied'"],
		'permission_denied.php' => ["audit_access_denied();\n"],
	];

	foreach ($sites as $file => $calls) {
		$source = file_get_contents($root . '/' . $file);

		foreach ($calls as $call) {
			expect($source)->toContain($call);
		}
	}

	// Once per poller run, on the main and on every remote data collector
	expect(substr_count(file_get_contents($root . '/poller.php'), "\tpoller_maintenance();\n\t"))->toBe(2)
		->and(substr_count(file_get_contents($root . '/poller.php'), "\taudit_poller_bottom();\n\tapi_plugin_hook('poller_bottom');"))->toBe(2);
});

test('no core file registers the Audit plugin hooks or realms', function () use ($root) {
	foreach (['lib/audit.php', 'lib/audit_database.php', 'lib/audit_syslog.php', 'audit.php', 'install/upgrades/1_3_0.php'] as $file) {
		$source = file_get_contents($root . '/' . $file);

		expect($source)->not->toContain('api_plugin_register_hook(')
			->not->toContain('api_plugin_register_realm(')
			->not->toContain('function plugin_audit_')
			->not->toMatch("/,\\s*'audit'\\)/");
	}

	expect(file_get_contents($root . '/include/plugins.php'))->toMatch("/\\\$plugins_integrated = \\[[^\\]]*'audit'\\];/");
});

test('the Audit Log page has a core menu entry, breadcrumb, realm and role', function () use ($root) {
	// The unit bootstrap does not load the arrays at global scope
	$arrays = (function () {
		include CACTI_PATH_INCLUDE . '/global_arrays.php';

		return compact('menu', 'navigation', 'user_auth_realms', 'user_auth_realm_filenames', 'user_auth_roles', 'audit_retentions');
	})();

	expect($arrays['menu'][__('Utilities')]['audit.php'] ?? null)->toBe(__('Audit Log'))
		->and($arrays['navigation']['audit.php:']['url'] ?? null)->toBe('audit.php')
		->and($arrays['user_auth_realms'][31] ?? null)->toBe(__('Audit Log User'))
		->and($arrays['user_auth_realms'][32] ?? null)->toBe(__('Audit Log Admin'))
		->and($arrays['user_auth_realms'])->not->toHaveKey(30)
		->and($arrays['user_auth_realm_filenames']['audit.php'] ?? null)->toBe(31)
		->and($arrays['user_auth_roles'][__('System Administration')])->toContain(31)
		->and($arrays['user_auth_roles'][__('System Administration')])->toContain(32)
		->and($arrays['audit_retentions'])->toHaveKey(90);

	$settings = file_get_contents($root . '/include/global_settings.php');

	expect($settings)->toContain("\t'audit'          => __('Audit')\n")
		->toContain("\$settings['audit'] = [\n")
		->toContain("'array'         => \$audit_retentions")
		->toContain("'default'       => CACTI_PATH_LOG . '/audit.log',");
});

test('every core table the bulk action lookup reads exists in cacti.sql', function () use ($root, $functions) {
	$schema = file_get_contents($root . '/cacti.sql');
	$start  = strpos($functions, 'function audit_process_page_data(');
	$body   = substr($functions, $start, strpos($functions, "\n}\n", $start) - $start);

	preg_match_all('/\bFROM\s+([a-z_]+)\s/i', $body, $matches);

	// The Thold tables belong to the plugin, which may not be installed
	$tables = array_diff(array_unique($matches[1]), ['thold_data', 'thold_template']);

	expect($tables)->toContain('aggregate_graph_templates');

	foreach ($tables as $table) {
		expect($schema)->toContain("CREATE TABLE `$table` (");
	}
});
