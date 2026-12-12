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
 * Runs the checked-in auth_user_has_access() for AuthUserAccessQueryTest.php
 * against held realm counts and enabled groups' view rights, and prints
 * whether each account has access along with any warning raised. The
 * scenarios live here so tests/tools/run_request_coverage.sh can run the
 * probe on its own as coverage evidence.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__) . '/Helpers/FixtureCoverage.php';

$root = dirname(__DIR__, 2);

if (!defined('CACTI_PATH_INCLUDE')) {
	define('CACTI_PATH_INCLUDE', $root . '/include');
}

$GLOBALS['probe_scenario'] = [];

function cacti_sizeof(mixed $array) : int {
	return is_array($array) || $array instanceof Countable ? count($array) : 0;
}

function __(string $text, mixed ...$args) : string {
	return $args ? vsprintf($text, $args) : $text;
}

function read_config_option(string $name) : mixed {
	return $name === 'guest_user' ? $GLOBALS['probe_scenario']['guest_user'] : '';
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	if (str_contains($sql, 'user_auth_group_realm')) {
		return $GLOBALS['probe_scenario']['group_realms'];
	}

	return $GLOBALS['probe_scenario']['realms'];
}

// false stands for a failed read
function db_fetch_assoc_prepared(string $sql, array $params = []) : mixed {
	return $GLOBALS['probe_scenario']['groups'];
}

require_once $root . '/lib/auth.php';

function probe_group_views(string $tree, string $list, string $preview) : array {
	return ['show_tree' => $tree, 'show_list' => $list, 'show_preview' => $preview];
}

$deferring = probe_group_views('1', '1', '1');
$scenarios = [
	'direct realm'                            => ['realms' => 1],
	'enabled group realm'                     => ['group_realms' => 1],
	'no guest user ignores view rights'       => ['groups' => [probe_group_views('2', '2', '2')], 'user' => ['show_tree' => 'on']],
	'account checkbox'                        => ['guest_user' => 3, 'user' => ['show_tree' => 'on']],
	'account checkbox with deferring group'   => ['guest_user' => 3, 'groups' => [$deferring], 'user' => ['show_list' => 'on']],
	'group grants tree'                       => ['guest_user' => 3, 'groups' => [probe_group_views('2', '1', '1')]],
	'group grants list'                       => ['guest_user' => 3, 'groups' => [probe_group_views('1', '2', '1')]],
	'group grants preview'                    => ['guest_user' => 3, 'groups' => [probe_group_views('1', '1', '2')]],
	'legacy on value'                         => ['guest_user' => 3, 'groups' => [probe_group_views('on', '', '')]],
	'group defers'                            => ['guest_user' => 3, 'groups' => [$deferring]],
	'group restricts'                         => ['guest_user' => 3, 'groups' => [probe_group_views('3', '3', '3')]],
	'restrict beats another group grant'      => ['guest_user' => 3, 'groups' => [probe_group_views('2', '1', '1'), probe_group_views('3', '1', '1')]],
	'restrict beats account checkbox'         => ['guest_user' => 3, 'groups' => [probe_group_views('3', '1', '1')], 'user' => ['show_tree' => 'on']],
	'restrict on one view, grant another'     => ['guest_user' => 3, 'groups' => [probe_group_views('3', '2', '1')]],
	'failed group read uses account checkbox' => ['guest_user' => 3, 'groups' => false, 'user' => ['show_preview' => 'on']],
];

$cases = [];

foreach ($scenarios as $name => $scenario) {
	$GLOBALS['probe_scenario'] = $scenario + ['guest_user' => 0, 'realms' => 0, 'group_realms' => 0, 'groups' => []];
	$warnings                  = [];

	set_error_handler(function (int $severity, string $message) use (&$warnings) : bool {
		$warnings[] = $message;

		return true;
	});

	try {
		$access = auth_user_has_access(array_merge([
			'id'           => 42,
			'show_tree'    => '',
			'show_list'    => '',
			'show_preview' => '',
		], $scenario['user'] ?? []));
	} finally {
		restore_error_handler();
	}

	$cases[$name] = [$access, $warnings];
}

print json_encode(['cases' => $cases]);
