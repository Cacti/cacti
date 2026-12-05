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

declare(strict_types=1);

/*
 * tests/fixtures/UsersGroupsPageProbe.php runs the changed regions of the user,
 * group, domain, profile and password-change pages in its own process for
 * each scenario and exits non-zero when a check fails.
 */

test('the user, group, domain, profile and password-change pages behave as hardened', function (string $scenario): void {
	$pipes   = array();
	$process = proc_open(
		array(PHP_BINARY, '-d', 'display_errors=stderr', dirname(__DIR__) . '/fixtures/UsersGroupsPageProbe.php', $scenario),
		array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
		$pipes
	);

	$output = stream_get_contents($pipes[1]);
	$error  = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	expect(proc_close($process))->toBe(0, $error);
	expect(json_decode((string) $output, true)['scenario'] ?? null)->toBe($scenario);
})->with(array(
	'domain-sort-request', 'domain-sort-session', 'domain-sort-allowed', 'domain-nav-filter', 'domain-header',
	'profile-graph-views', 'password-history', 'password-prompt',
	'referer-ip', 'referer-ipv6', 'referer-aaaa', 'referer-ip-mismatch', 'referer-no-address',
	'user-group-form', 'user-legacy-realms', 'group-legacy-realms',
	'group-remove', 'group-settings', 'group-header', 'group-edit-hook',
	'group-policy-get', 'group-policy-post', 'group-member-removed',
	'group-reset-host', 'group-reset-graph', 'group-reset-template', 'group-reset-tree', 'group-reset-perm-remove',
));
