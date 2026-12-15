<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// Request-coverage probe for the permission cache resets in user_admin.php and
// user_group_admin.php. Both pages dispatch a request when loaded, and their
// handlers end in exit, so each scenario runs in its own process: the unchanged
// handler is sliced out at its original line numbers, run against stand-ins for
// the request and database helpers, and a shutdown check requires that the
// handler reached the matching reset_*_perms() call with the right id before it
// left. RequestCoverage remaps the hits to the real files.
//
// Usage: PermissionCacheResetCoverage.php            run every scenario
//        PermissionCacheResetCoverage.php FILE NAME  run one scenario

namespace PermissionCacheResetFixture;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

const SCENARIOS = [
	'user_admin.php' => [
		['form_actions', 'priority', ['id' => '7', 'associate_host' => '1', 'associate_graph' => '1', 'drp_action' => '1'], 'user', 7, 3, 'permsd'],
		['form_actions', 'membership-priority', ['id' => '7', 'associate_groups' => '1', 'associate_tree' => '1', 'drp_action' => '1'], 'user', 7, 0, 'permsgr'],
		['update_policies', 'update_policies', ['id' => '7', 'policy_graphs' => '1'], 'user', 7],
		['form_actions', 'associate_host', ['id' => '7', 'associate_host' => '1', 'drp_action' => '1'], 'user', 7],
		['form_actions', 'associate_graph', ['id' => '7', 'associate_graph' => '1', 'drp_action' => '2'], 'user', 7],
		['form_actions', 'associate_template', ['id' => '7', 'associate_template' => '1', 'drp_action' => '1'], 'user', 7],
		['form_actions', 'associate_groups', ['id' => '7', 'associate_groups' => '1', 'drp_action' => '2'], 'user', 7],
		['form_actions', 'associate_tree', ['id' => '7', 'associate_tree' => '1', 'drp_action' => '1'], 'user', 7],
		['form_save', 'add_graph', ['id' => '7', 'save_component_graph_perms' => '1', 'add_graph_x' => '1', 'perm_graphs' => '3'], 'user', 7],
		// a save that raised an error message still stores the policies and resets
		['form_save', 'graph_policy_after_error', ['id' => '7', 'save_component_graph_perms' => '1', 'policy_graphs' => '2', 'policy_trees' => '1', 'policy_hosts' => '1', 'policy_graph_templates' => '1'], 'user', 7],
		['perm_remove', 'perm_remove', ['id' => '3', 'user_id' => '7', 'type' => 'graph'], 'user', 7],
	],
	'user_group_admin.php' => [
		['form_actions', 'priority', ['id' => '5', 'associate_host' => '1', 'associate_graph' => '1', 'drp_action' => '1'], 'group', 5, 3, 'permsd'],
		['form_actions', 'membership-priority', ['id' => '5', 'associate_member' => '1', 'associate_tree' => '1', 'drp_action' => '1'], 'group', 5, 2, 'permstr'],
		['user_group_remove', 'group_remove', ['id' => '5'], 'group', 5],
		['update_policies', 'update_policies', ['id' => '5', 'policy_hosts' => '2'], 'group', 5],
		['form_actions', 'associate_host', ['id' => '5', 'associate_host' => '1', 'drp_action' => '1'], 'group', 5],
		['form_actions', 'associate_graph', ['id' => '5', 'associate_graph' => '1', 'drp_action' => '2'], 'group', 5],
		['form_actions', 'associate_template', ['id' => '5', 'associate_template' => '1', 'drp_action' => '1'], 'group', 5],
		['form_actions', 'associate_tree', ['id' => '5', 'associate_tree' => '1', 'drp_action' => '2'], 'group', 5],
		['form_actions', 'associate_member', ['id' => '5', 'associate_member' => '1', 'drp_action' => '1'], 'user', 9],
		['perm_remove', 'perm_remove', ['id' => '3', 'group_id' => '5', 'type' => 'host'], 'group', 5],
	],
];

if (!isset($argv[2])) {
	foreach (SCENARIOS as $file => $scenarios) {
		foreach ($scenarios as $scenario) {
			$arguments = getenv('CACTI_PR_XDEBUG_EXTENSION') ? ['-d', 'zend_extension=' . getenv('CACTI_PR_XDEBUG_EXTENSION')] : [];
			$process   = proc_open(array_merge([PHP_BINARY, '-d', 'display_errors=stderr'], $arguments, [__FILE__, $file, $scenario[1]]), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
			stream_get_contents($pipes[1]);
			$errors = stream_get_contents($pipes[2]);
			fclose($pipes[1]);
			fclose($pipes[2]);

			if (proc_close($process) !== 0) {
				fwrite(STDERR, $file . ' ' . $scenario[1] . ': ' . $errors);
				exit(1);
			}
		}
	}
	print "PASS: permission cache reset scenarios\n";
	exit(0);
}

[$file, $name] = [$argv[1], $argv[2]];
$scenario      = null;

foreach (SCENARIOS[$file] ?? [] as $candidate) {
	if ($candidate[1] === $name) {
		$scenario = $candidate;
	}
}

if ($scenario === null) {
	fwrite(STDERR, "Unknown scenario\n");
	exit(2);
}

[$function, , $request, $kind, $expected_id] = $scenario;
$GLOBALS['request']                          = $request;
$GLOBALS['resets']                           = [];
$GLOBALS['permission_writes']                = [];
$GLOBALS['permission_redirect']              = '';
$GLOBALS['error_message']                    = str_ends_with($name, '_after_error');
$_POST                                       = ['chk_9' => 'on', 'unrelated' => 'control'];

// Checked before RequestCoverage publishes its report. A handler that leaves
// without resetting the cache fails here and publishes no coverage.
register_shutdown_function(static function () use ($kind, $expected_id, $scenario) : void {
	$expected = [[$kind, $expected_id]];

	if ($scenario[1] === 'associate_member') {
		$expected[] = ['group', (int) $scenario[2]['id']];
	}

	if ($GLOBALS['resets'] !== $expected) {
		fwrite(STDERR, 'Expected resets ' . json_encode($expected) . ', saw ' . json_encode($GLOBALS['resets']) . "\n");
		exit(1);
	}

	if (isset($scenario[5])) {
		$writes = $GLOBALS['permission_writes'];
		$type   = $scenario[5];

		if (count($writes) !== 1 || count($writes[0][1]) !== ($type === 0 ? 2 : 3)
			|| ($type !== 0 && $writes[0][1][2] !== $type)
			|| !str_contains($GLOBALS['permission_redirect'], 'tab=' . $scenario[6] . '&id=')) {
			fwrite(STDERR, "Association priority or redirect changed\n");
			exit(1);
		}
	}
});

require dirname(__DIR__) . '/Helpers/RequestCoverage.php';
require_once dirname(__DIR__) . '/Helpers/SourceSlice.php';

function gnrv($key, $default = '') {
	return $GLOBALS['request'][$key] ?? $default;
}

function grv($key, $default = '') {
	return gnrv($key, $default);
}

function gfrv($key, $default = 0) {
	return (int) gnrv($key, $default);
}

function isrv($key) {
	return isset($GLOBALS['request'][$key]);
}

function is_error_message() {
	return $GLOBALS['error_message'];
}

function input_validate_input_number(...$arguments) {
}

function csrf_require_post() {
}

function db_execute_prepared($sql, $params = [], $log = true, $db_conn = false, $execute_name = 'Exec', $default_value = true, $return_func = 'no_return_function', $return_params = [], $timeout = 0) {
	$GLOBALS['permission_writes'][] = [$sql, $params];

	return true;
}

function header(string $header) : void {
	$GLOBALS['permission_redirect'] = $header;
}

function reset_user_perms($id) {
	$GLOBALS['resets'][] = ['user', (int) $id];
}

function reset_group_perms($id) {
	$GLOBALS['resets'][] = ['group', (int) $id];
}

cacti_fixture_source_function(dirname(__DIR__, 2) . '/lib/auth.php', 'auth_permission_association_queries', __NAMESPACE__);
cacti_fixture_source_function(dirname(__DIR__, 2) . '/lib/auth.php', 'auth_update_permission_associations', __NAMESPACE__);
cacti_fixture_source_function(dirname(__DIR__, 2) . '/' . $file, $function, __NAMESPACE__);

$handler = __NAMESPACE__ . '\\' . $function;

// user_group_remove() takes the group id; the other handlers read the request
if ($function === 'user_group_remove') {
	$handler((int) $request['id']);
} else {
	$handler();
}
