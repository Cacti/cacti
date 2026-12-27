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
 */

/**
 * Built-in resource definition as rest_api_builtin_resources(true) returns it.
 *
 * @param array<string,mixed> $extra Keys to override.
 *
 * @return array<string,mixed>
 */
function rest_api_test_builtin_res(array $extra = []) : array {
	return $extra + ['plugin' => 'backup', 'realm' => ['restapi'], 'fields' => ['id' => [], 'display_name' => []], '_reason' => '', '_hidden' => false, '_dropped' => []];
}

/**
 * Row of rest_api_plugin_resources.
 *
 * @param array<string,mixed> $extra Keys to override.
 *
 * @return array<string,mixed>
 */
function rest_api_test_hook_row(array $extra = []) : array {
	return $extra + ['plugin' => 'testplugin', 'resource' => 'items', 'last_error' => '', 'approved' => '', 'approved_fp' => '', 'fingerprint' => 'abc'];
}

describe('plugin resource rows', function () {
	it('labels built-in resources with the api publisher and their status', function () {
		$rows = rest_api_resource_rows([], [], [
			'plugins/backup/jobs'  => rest_api_test_builtin_res(['_dropped' => ['size']]),
			'plugins/backup/files' => rest_api_test_builtin_res(['_hidden' => true]),
			'plugins/backup/logs'  => rest_api_test_builtin_res(['_reason' => 'Table missing']),
		]);

		expect(array_column($rows, 'path'))->toBe(['plugins/backup/files', 'plugins/backup/jobs', 'plugins/backup/logs'])
			->and(array_unique(array_column($rows, 'publisher')))->toBe(['api'])
			->and(array_column($rows, 'status'))->toBe(['hidden', 'served', 'unavailable'])
			->and($rows[0]['detail'])->toBe('')
			->and($rows[1]['detail'])->toContain('size')
			->and($rows[2]['detail'])->toBe('Table missing')
			->and($rows[1]['realm'])->toBe('restapi')
			->and($rows[1]['fields'])->toBe('id, displayName');
	});

	it('labels hook resources with the plugin publisher and their approval state', function () {
		$published = [
			'plugins/testplugin/approved' => ['realm' => ['restapi'], 'fields' => ['id' => [], 'battery_charge' => []]],
			'plugins/testplugin/changed'  => ['realm' => ['restapi']],
			'plugins/testplugin/invalid'  => ['realm' => ['restapi']],
			'plugins/testplugin/pending'  => ['realm' => ['restapi']],
			'plugins/offplugin/items'     => ['realm' => ['restapi']],
		];

		$rows = rest_api_resource_rows([
			rest_api_test_hook_row(['resource' => 'approved', 'approved' => 'on', 'approved_fp' => 'abc']),
			rest_api_test_hook_row(['resource' => 'changed', 'approved' => 'on', 'approved_fp' => 'old']),
			rest_api_test_hook_row(['resource' => 'invalid', 'last_error' => 'Bad field']),
			rest_api_test_hook_row(['resource' => 'pending']),
			rest_api_test_hook_row(['resource' => 'gone']),
			rest_api_test_hook_row(['plugin' => 'offplugin']),
		], $published, []);

		$status = array_column($rows, 'status', 'path');

		expect(array_unique(array_column($rows, 'publisher')))->toBe(['plugin'])
			->and($status)->toBe([
				'plugins/offplugin/items'     => 'disabled',
				'plugins/testplugin/approved' => 'approved',
				'plugins/testplugin/changed'  => 'changed',
				'plugins/testplugin/gone'     => 'disabled',
				'plugins/testplugin/invalid'  => 'invalid',
				'plugins/testplugin/pending'  => 'pending',
			])
			->and($rows[1]['fields'])->toBe('id, batteryCharge')
			->and($rows[3]['realm'])->toBe('')
			->and($rows[4]['detail'])->toBe('Bad field');
	});

	it('merges both publishers into one sorted list and filters by plugin and publisher', function () {
		$hook    = [rest_api_test_hook_row(['plugin' => 'backup', 'resource' => 'jobs', 'approved' => 'on', 'approved_fp' => 'abc'])];
		$pub     = ['plugins/backup/jobs' => ['realm' => ['restapi']]];
		$builtin = [
			'plugins/backup/jobs'   => rest_api_test_builtin_res(),
			'plugins/apcupsd/ups'   => rest_api_test_builtin_res(['plugin' => 'apcupsd']),
		];

		$all = rest_api_resource_rows($hook, $pub, $builtin);

		expect(array_map(fn ($r) => $r['path'] . ':' . $r['publisher'], $all))->toBe(['plugins/apcupsd/ups:api', 'plugins/backup/jobs:api', 'plugins/backup/jobs:plugin'])
			->and(array_column(rest_api_resource_rows($hook, $pub, $builtin, 'backup'), 'publisher'))->toBe(['api', 'plugin'])
			->and(array_column(rest_api_resource_rows($hook, $pub, $builtin, '', 'plugin'), 'path'))->toBe(['plugins/backup/jobs'])
			->and(rest_api_resource_rows($hook, $pub, $builtin, 'apcupsd', 'plugin'))->toBe([]);
	});
});
