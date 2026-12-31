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

beforeEach(function (): void {
	rest_api_test_reset();
});

/**
 * Every built-in definition, loaded without touching a database.
 *
 * @return array<string,array<string,mixed>> plugin => descriptor
 */
function builtin_test_descriptors() : array {
	$out = [];

	foreach (array_keys(rest_api_builtin_catalog()) as $plugin) {
		$out[$plugin] = rest_api_builtin_descriptor($plugin);
	}

	return $out;
}

test('built-in resources share the device columns and the join they need', function () {
	expect(array_map(fn (array $field): string => $field['sql'], rest_api_builtin_device_fields('t')))->toBe(['host_id' => 't.host_id', 'device' => 'h.description']);
	expect(rest_api_builtin_device_fields('t')['host_id']['link'])->toBe('devices');
	expect(rest_api_builtin_device_fields('t', 'plugins/hmib/systems')['host_id']['link'])->toBe('plugins/hmib/systems');

	expect(preg_replace('/\s+/', ' ', rest_api_builtin_device_join('some_table', 't')))->toBe('some_table AS t INNER JOIN host AS h ON h.id = t.host_id');
	expect(rest_api_builtin_device_join('some_table', 't', 'LEFT'))->toContain('LEFT JOIN host AS h');
});

test('from clauses map aliases to tables', function () {
	$from = 'plugin_hmib_hrSystem AS hs
		INNER JOIN host AS h
		ON h.id = hs.host_id
		LEFT JOIN plugin_hmib_hrSystemTypes AS ht
		ON ht.id = hs.host_type';

	expect(rest_api_from_tables($from))->toBe(['hs' => 'plugin_hmib_hrSystem', 'h' => 'host', 'ht' => 'plugin_hmib_hrSystemTypes']);
	expect(rest_api_from_tables('backups AS b'))->toBe(['b' => 'backups']);
});

test('column references ignore string literals and accept backticks', function () {
	expect(rest_api_sql_column_refs("CASE WHEN x.a = 'y.z' THEN r.`index` END"))->toBe([['x', 'a'], ['r', 'index']]);
});

test('fitting drops columns the installed version lacks', function () {
	$res = [
		'from'           => 't AS t',
		'id'             => 't.id',
		'fields'         => [
			'id'  => ['sql' => 't.id'],
			'old' => ['sql' => 't.old_col'],
			'new' => ['sql' => 't.new_col'],
		],
		'default_fields' => ['id', 'new'],
		'default_sort'   => '-new',
	];

	[$fitted, $reason] = rest_api_builtin_fit($res, ['t' => ['id' => true, 'old_col' => true]]);

	expect($reason)->toBe('');
	expect(array_keys($fitted['fields']))->toBe(['id', 'old']);
	expect($fitted['default_fields'])->toBe(['id']);
	expect($fitted)->not->toHaveKey('default_sort');
	expect($fitted['_dropped'])->toBe(['new']);
});

test('fitting rejects a resource whose table or id is missing', function () {
	$res = ['from' => 't AS t LEFT JOIN u AS u ON u.id = t.uid', 'id' => 't.id', 'fields' => ['id' => ['sql' => 't.id']]];

	expect(rest_api_builtin_fit($res, ['t' => ['id' => true], 'u' => []])[1])->toContain('table u not found');
	expect(rest_api_builtin_fit($res, ['t' => ['other' => true], 'u' => ['id' => true]])[1])->not->toBe('');
});

test('collection only resources need no id field', function () {
	$res = ['from' => 't AS t', 'id' => 't.host_id', 'item' => false, 'fields' => ['host_id' => ['sql' => 't.host_id']]];

	expect(rest_api_builtin_fit($res, ['t' => ['host_id' => true]])[1])->toBe('');
});

test('every built-in definition passes the plugin resource validator', function () {
	$descriptors = builtin_test_descriptors();

	expect(count($descriptors))->toBeGreaterThanOrEqual(25);

	$realms = [];

	foreach ($descriptors as $descriptor) {
		foreach ($descriptor['resources'] as $res) {
			foreach ((array) ($res['realm'] ?? $descriptor['realm'] ?? []) as $file) {
				$realms[$file] = 200 + count($realms);
			}

			foreach ($res['fields'] as $field) {
				foreach ((array) ($field['realm'] ?? []) as $file) {
					$realms[$file] = 200 + count($realms);
				}
			}
		}
	}

	$GLOBALS['user_auth_realm_filenames'] += $realms;

	foreach ($descriptors as $plugin => $descriptor) {
		expect($descriptor)->not->toBeNull();

		foreach ($descriptor['resources'] as $name => $res) {
			$res['realm'] = $res['realm'] ?? $descriptor['realm'];

			expect(rest_api_validate_plugin_resource($plugin, $name, $res, true))->toBe([], $plugin . '/' . $name);
		}
	}
});

test('built-in field expressions only use aliases from their FROM clause', function () {
	foreach (builtin_test_descriptors() as $plugin => $descriptor) {
		foreach ($descriptor['resources'] as $name => $res) {
			$aliases = rest_api_from_tables($res['from']);

			foreach ($res['fields'] as $fname => $field) {
				foreach (rest_api_sql_column_refs($field['sql']) as [$alias]) {
					expect(isset($aliases[$alias]))->toBeTrue($plugin . '/' . $name . '.' . $fname . ' uses unknown alias ' . $alias);
				}
			}

			foreach ($res['children'] ?? [] as $rel) {
				expect($descriptor['resources'])->toHaveKey($rel['resource']);
				expect($descriptor['resources'][$rel['resource']]['fields'])->toHaveKey($rel['field']);
			}
		}
	}
});

test('credential columns never appear in built-in definitions', function () {
	$secret = '/\.(snmp_community|snmp_password|snmp_priv_passphrase|snmp_readstrings?|password|nut_password|enablepw|user_password|private_key_path|export_password|ingestion_token|payload|post|object_data|oquery|parameters|command|trigger_cmd_\w+|email\w*|notify_extra|emails|debug)\b/';

	foreach (builtin_test_descriptors() as $plugin => $descriptor) {
		foreach ($descriptor['resources'] as $name => $res) {
			foreach ($res['fields'] as $fname => $field) {
				expect(preg_match($secret, $field['sql']))->toBe(0, $plugin . '/' . $name . '.' . $fname);
			}
		}
	}
});

test('per user row filters are scoped to the caller', function () {
	rest_api_builtin_descriptor('weathermap');
	rest_api_builtin_descriptor('intropage');

	expect(rest_api_builtin_weathermap_acl(7))->toContain('IN (0, 7)');
	expect(rest_api_builtin_intropage_acl(7))->toBe('t.user_id IN (0, 7)');
});

test('hidden paths saved before the camelCase rename still hide their collection', function () {
	$GLOBALS['rest_api_test_settings']['rest_api_builtin_hidden'] = 'plugins/thold/notification-lists, plugins/syslog/alert-rules,plugins/syslog/alertRules,plugins/backup/backups';

	expect(rest_api_builtin_hidden())->toBe(['plugins/thold/notificationLists', 'plugins/syslog/alertRules', 'plugins/backup/backups']);

	// the plugin directory keeps its name, underscores included
	$GLOBALS['rest_api_test_settings']['rest_api_builtin_hidden'] = 'plugins/flow_view/dhcp-leases';

	expect(rest_api_builtin_hidden())->toBe(['plugins/flow_view/dhcpLeases']);
});

it('gives threshold history the row permissions of the thresholds', function () : void {
	$thold = rest_api_builtin_descriptor('thold');

	// thold's own log follows graph permission: one device can hold graphs a user may not see
	expect($thold['resources']['thresholds']['acl'])->toBe(['graph' => 'td.local_graph_id'])
		->and($thold['resources']['log']['acl'])->toBe(['graph' => 'tl.local_graph_id']);
});

it('does not call a threshold acknowledged while thold waits for someone', function () : void {
	$field = rest_api_builtin_descriptor('thold')['resources']['thresholds']['fields']['acknowledged'];

	// thold sets the column to 'on' when it alerts and clears it when a user acknowledges the alert
	expect($field['sql'])->toBe("td.acknowledgment <> 'on'")
		->and($field['description'])->toStartWith('False while');
});

it('reads whether a threshold is enabled and in alert as thold does', function () : void {
	$fields = rest_api_builtin_descriptor('thold')['resources']['thresholds']['fields'];

	$db = new PDO('sqlite::memory:');
	$db->exec("CREATE TABLE thold_data (thold_per_enabled TEXT, thold_template_id INT, template_enabled TEXT, thold_enabled TEXT, thold_type INT, thold_alert INT, bl_alert INT)");

	// per threshold switch, template id, follows the template, enabled by the template, type, alert, baseline alert
	$cases = [
		[['on', 0, '', 'on', 0, 0, 0], true, 'normal'],
		[['', 0, '', 'on', 0, 2, 0], false, 'high'],
		[['on', 0, '', 'off', 2, 1, 0], true, 'low'],
		[['on', 5, 'on', 'off', 1, 0, 2], false, 'high'],
		[['on', 5, '', 'off', 1, 0, 1], true, 'low'],
		[['', 5, 'on', 'on', 1, 0, -1], false, 'normal'],
		// was a baseline threshold in alert once
		[['on', 0, '', 'on', 0, 0, 2], true, 'normal'],
	];

	foreach ($cases as [$row, $enabled, $state]) {
		$db->exec('DELETE FROM thold_data');
		$db->prepare('INSERT INTO thold_data VALUES (?, ?, ?, ?, ?, ?, ?)')->execute($row);

		$found = $db->query('SELECT ' . $fields['enabled']['sql'] . ' AS enabled, ' . $fields['state']['sql'] . ' AS state FROM thold_data AS td')->fetch(PDO::FETCH_ASSOC);

		expect([(bool) $found['enabled'], $found['state']])->toBe([$enabled, $state]);
	}
})->skip(!extension_loaded('pdo_sqlite'), 'needs pdo_sqlite');
