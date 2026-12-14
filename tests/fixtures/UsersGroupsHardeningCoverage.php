<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs every user, group, profile and password-change scenario in its own
 * process for the changed-line coverage gate. The account save scenarios need
 * the disposable cacti_dq_test MariaDB database (CACTI_DQ_DB_*).
 */

$arguments = [];

if (getenv('CACTI_PR_XDEBUG_EXTENSION')) {
	$arguments = ['-d', 'zend_extension=' . getenv('CACTI_PR_XDEBUG_EXTENSION')];
}

$runs = [];

foreach (['profile-setting-names', 'profile-graph-views', 'profile-2fa-referer', 'password-history', 'password-prompt',
	'referer-ip', 'referer-ipv6', 'referer-aaaa', 'referer-ip-mismatch', 'referer-no-address',
	'user-header', 'user-device-filter', 'user-group-form', 'user-tree-header', 'user-template-action',
	'group-remove', 'group-settings', 'group-edit', 'group-device-filter',
	'user-permission-reset', 'group-permission-reset', 'group-member-removed',
	'user-reset-graph', 'user-reset-template', 'user-reset-groups', 'user-reset-tree', 'user-reset-policy', 'user-reset-perm-remove',
	'group-reset-graph', 'group-reset-template', 'group-reset-tree', 'group-reset-policy', 'group-reset-perm-remove',
	'profile-get-clear', 'profile-get-reset', 'profile-post-clear'] as $scenario) {
	$runs[] = ['UsersGroupsPageProbe.php', $scenario];
}

if (!getenv('CACTI_DQ_DB_PORT')) {
	throw new RuntimeException('The account save scenarios need CACTI_DQ_DB_* for a cacti_dq_test MariaDB database');
}

foreach (['invalid-username', 'save-failure', 'unchanged', 'other-user', 'own-password'] as $scenario) {
	$runs[] = ['UserPasswordSessionProbe.php', $scenario];
}

foreach ($runs as [$probe, $scenario]) {
	$process = proc_open(array_merge([PHP_BINARY, '-d', 'display_errors=stderr'], $arguments, [__DIR__ . '/' . $probe, $scenario]), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$output  = stream_get_contents($pipes[1]);
	$error   = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	if (proc_close($process) !== 0 || !is_array(json_decode($output, true))) {
		throw new RuntimeException($probe . ' ' . $scenario . ': ' . $output . $error);
	}
}

print "PASS: user, group, profile and password-change scenarios\n";
