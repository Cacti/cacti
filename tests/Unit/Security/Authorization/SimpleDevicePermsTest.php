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
 * #9454: get_simple_device_perms() must count Device exceptions (type 3), the
 * ones get_policy_where() applies, not tree exceptions (type 2). Otherwise a
 * Device policy of Allow with Device deny exceptions is reported as full
 * access and get_allowed_devices() skips the policy filter.
 */

namespace SimpleDevicePermsFixture;

require_once dirname(__DIR__, 4) . '/tests/Helpers/SourceSlice.php';

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

/** Answer the graph permission method, Permissive unless a test sets another. */
function read_config_option($name) {
	return $name === 'graph_auth_method' ? (string) ($GLOBALS['simple_device_perms']['method'] ?? 1) : '';
}

/** Answer the policy, or the user's exceptions of the type the query asks for. */
function db_fetch_cell_prepared($sql, $params = array()) {
	$GLOBALS['simple_device_perms']['queries'][] = $sql;

	if (str_contains($sql, 'SELECT policy_hosts')) {
		return $GLOBALS['simple_device_perms']['policy'];
	}

	preg_match('/type = (\d)/', $sql, $match);

	return count(array_keys($GLOBALS['simple_device_perms']['user_perms'], (int) $match[1], true));
}

/** Answer the groups that have exceptions of the type the query asks for. */
function db_fetch_assoc_prepared($sql, $params = array()) {
	$GLOBALS['simple_device_perms']['queries'][] = $sql;

	preg_match('/uagp\.type = (\d)/', $sql, $match);

	$rows = array();

	foreach ($GLOBALS['simple_device_perms']['groups'] as $group) {
		$exceptions = count(array_keys($group['perms'], (int) $match[1], true));

		if ($exceptions > 0) {
			$rows[] = array('policy_hosts' => $group['policy'], 'exceptions' => $exceptions);
		}
	}

	return $rows;
}

cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', 'get_simple_device_perms', __NAMESPACE__);

/**
 * @param int   $policy     The user's Device policy: 1 allow, 2 deny.
 * @param int[] $user_perms The types of the user's exceptions.
 * @param array $groups     Each group's policy and exception types.
 * @param int   $method     The graph permission method: 1 to 4.
 */
function simple_device_perms($policy, array $user_perms, array $groups = array(), $method = 1) {
	$GLOBALS['simple_device_perms'] = array('policy' => $policy, 'user_perms' => $user_perms, 'groups' => $groups, 'method' => $method, 'queries' => array());

	return get_simple_device_perms(7);
}

test('#9454: a Device policy of Allow with a Device deny exception is not full access', function () {
	expect(simple_device_perms(1, array(3)))->toBeFalse();
});

test('#9454: tree exceptions alone leave full Device access', function () {
	expect(simple_device_perms(1, array(2, 2)))->toBeTrue()
		->and(simple_device_perms(1, array()))->toBeTrue()
		->and(simple_device_perms(2, array()))->toBeFalse();
});

test('#9454: both the user and group queries count Device exceptions', function () {
	simple_device_perms(2, array(), array(array('policy' => 1, 'perms' => array(3))));

	$queries = implode("\n", $GLOBALS['simple_device_perms']['queries']);

	expect($queries)->toContain('AND type = 3')
		->and($queries)->toContain('uagp.type = 3')
		->and($queries)->not->toMatch('/type = 2\b/');
});

test('Device access alone is full access only under Permissive and Device Based graph permissions', function () {
	expect(simple_device_perms(1, array(), array(), 1))->toBeTrue()
		->and(simple_device_perms(1, array(), array(), 3))->toBeTrue()
		->and(simple_device_perms(1, array(), array(), 2))->toBeFalse()
		->and($GLOBALS['simple_device_perms']['queries'])->toBe(array())
		->and(simple_device_perms(1, array(), array(), 4))->toBeFalse()
		->and($GLOBALS['simple_device_perms']['queries'])->toBe(array());
});
