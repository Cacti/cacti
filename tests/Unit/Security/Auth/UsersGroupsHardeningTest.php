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

declare(strict_types = 1);

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/*
 * The probes run checked-in regions of the user, group, profile and
 * password-change pages in their own processes and fail on any unexpected
 * result; see tests/Fixtures/UsersGroupsPageProbe.php and
 * tests/Fixtures/UserPasswordSessionProbe.php for the cases.
 */

test('the user, group, profile and password-change pages behave as hardened', function (string $scenario): void {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/UsersGroupsPageProbe.php', [$scenario]);

	expect($verdict['scenario'])->toBe($scenario);
})->with([
	'profile-setting-names', 'profile-graph-views', 'profile-2fa-referer',
	'password-history', 'password-prompt',
	'referer-ip', 'referer-ipv6', 'referer-aaaa', 'referer-ip-mismatch', 'referer-no-address',
	'user-header', 'user-device-filter', 'user-group-form', 'user-tree-header', 'user-template-action',
	'group-remove', 'group-settings', 'group-edit', 'group-device-filter',
	'user-permission-reset', 'group-permission-reset', 'group-member-removed',
	'user-reset-graph', 'user-reset-template', 'user-reset-groups', 'user-reset-tree', 'user-reset-policy', 'user-reset-perm-remove',
	'group-reset-graph', 'group-reset-template', 'group-reset-tree', 'group-reset-policy', 'group-reset-perm-remove',
	'profile-get-clear', 'profile-get-reset', 'profile-post-clear',
]);

test('an account save revokes sessions only once a new password is stored', function (string $scenario, array $sessions): void {
	if (!getenv('CACTI_DQ_DB_PORT')) {
		$this->markTestSkipped('Set CACTI_DQ_DB_* for an isolated cacti_dq_test MariaDB database');
	}

	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/UserPasswordSessionProbe.php', [$scenario]);

	expect($verdict['sessions'])->toBe($sessions);
})->with([
	'invalid user name'          => ['invalid-username', ['admin-current', 'admin-other', 'target-one', 'target-two']],
	'save failure'               => ['save-failure', ['admin-current', 'admin-other', 'target-one', 'target-two']],
	'no new password'            => ['unchanged', ['admin-current', 'admin-other', 'target-one', 'target-two']],
	'another user'               => ['other-user', ['admin-current', 'admin-other']],
	'own password, current kept' => ['own-password', ['admin-current', 'target-one', 'target-two']],
]);
