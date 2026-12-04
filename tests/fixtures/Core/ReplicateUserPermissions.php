<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\ReplicateUserPermissions;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * Issue #8780: replicate_out() sends direct user permissions to remote
 * collectors with the other auth tables.  An empty result truncates the
 * collector's table, so a failed read must skip the table instead.
 */

$root = dirname(__DIR__, 3);

function check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new \RuntimeException($message);
	}
}

function db_fetch_assoc(string $sql) : array|false {
	$table = preg_replace('/^SELECT \* FROM /', '', $sql);

	return $GLOBALS['fixture_tables'][$table] ?? [];
}

function replicate_out_table(mixed $db_conn, array &$data, string $table, int $remote_poller_id) : void {
	$GLOBALS['fixture_replicated'][$table] = $data;
}

function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP') : void {
	$GLOBALS['fixture_logs'][] = $message;
}

$pattern = "/^(\\tif \\(\\\$class == 'all' \\|\\| \\\$class == 'auth'\\) \\{\\n.*?\\n\\t\\}\\n)/ms";
$locals  = ['class' => 'auth', 'rcnn_id' => new \stdClass(), 'remote_poller_id' => 2];

foreach ([[['user_id' => 1, 'item_id' => 4, 'type' => 1]], [], false] as $perms) {
	$GLOBALS['fixture_tables']     = ['user_auth_perms' => $perms];
	$GLOBALS['fixture_replicated'] = [];
	$GLOBALS['fixture_logs']       = [];

	\cacti_fixture_source_block($root . '/lib/poller.php', __NAMESPACE__, $pattern, $locals);

	if ($perms === false) {
		check(!array_key_exists('user_auth_perms', $GLOBALS['fixture_replicated']), 'a failed read is not replicated');
		check(count($GLOBALS['fixture_logs']) === 1 && str_contains($GLOBALS['fixture_logs'][0], 'user_auth_perms'), 'a failed read is logged');
	} else {
		check(($GLOBALS['fixture_replicated']['user_auth_perms'] ?? null) === $perms, 'user permissions replicated');
		check($GLOBALS['fixture_logs'] === [], 'a successful read is not logged');
	}

	check(array_key_exists('user_auth_group_perms', $GLOBALS['fixture_replicated']), 'group permissions still replicated');
}

print json_encode(['passed' => 'replicate-user-permissions'], JSON_THROW_ON_ERROR) . "\n";