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
 |                                                                         |
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__) . '/Helpers/FakeMySQLPDO.php';
require_once CACTI_PATH_LIBRARY . '/auth.php';
require_once CACTI_PATH_LIBRARY . '/plugin_api.php';

/*
 * cacti_device_dataset() lists Devices through get_allowed_devices(), so a
 * plugin sees what the user could see on the Devices page. User 9107 may see
 * every Device. User 9108 is denied Graphs, Graph Templates and Devices by
 * default, with Device exceptions for Devices 1 and 3, under Device Based
 * graph permissions.
 *
 * auth_valid_user() remembers for the whole process which users exist, so the
 * IDs must not be ones that another test looks up without creating the user.
 */
const PLUGIN_API_USER_ALL    = 9107;
const PLUGIN_API_USER_DENIED = 9108;

function plugin_api_seed_permissions() : FakeMySQLPDO {
	global $config;

	$conn = new FakeMySQLPDO();
	$conn->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$conn->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, enabled TEXT, policy_graphs INTEGER, policy_hosts INTEGER, policy_graph_templates INTEGER, policy_trees INTEGER)');
	$conn->exec('CREATE TABLE user_auth_perms (user_id INTEGER, item_id INTEGER, type INTEGER)');
	$conn->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, name TEXT, enabled TEXT, policy_graphs INTEGER, policy_hosts INTEGER, policy_graph_templates INTEGER, policy_trees INTEGER)');
	$conn->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
	$conn->exec('CREATE TABLE user_auth_group_perms (group_id INTEGER, item_id INTEGER, type INTEGER)');
	$conn->exec('CREATE TABLE host (id INTEGER PRIMARY KEY, description TEXT, hostname TEXT, site_id INTEGER, poller_id INTEGER, status INTEGER, disabled TEXT, deleted TEXT, host_template_id INTEGER)');
	$conn->exec('CREATE TABLE host_template (id INTEGER PRIMARY KEY, name TEXT)');
	$conn->exec('CREATE TABLE graph_local (id INTEGER PRIMARY KEY, host_id INTEGER, graph_template_id INTEGER)');
	$conn->exec('CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, name TEXT)');

	$conn->exec('INSERT INTO user_auth (id, policy_graphs, policy_hosts, policy_graph_templates, policy_trees) VALUES (' . PLUGIN_API_USER_ALL . ', 1, 1, 1, 1), (' . PLUGIN_API_USER_DENIED . ', 2, 2, 2, 1)');
	$conn->exec('INSERT INTO user_auth_perms VALUES (' . PLUGIN_API_USER_DENIED . ', 1, 3), (' . PLUGIN_API_USER_DENIED . ', 3, 3)');
	$conn->exec("INSERT INTO host VALUES
		(1, 'alpha', 'alpha.example', 1, 1, 3, '', '', 0),
		(2, 'bravo', 'bravo.example', 1, 1, 1, '', '', 0),
		(3, 'charlie', 'charlie.example', 2, 2, 3, 'on', '', 0),
		(4, 'delta', 'delta.example', 1, 1, 3, '', 'on', 0)");

	$config[OPTIONS_CLI]['auth_method']       = AUTH_METHOD_CACTI;
	$config[OPTIONS_CLI]['graph_auth_method'] = '3';

	return $conn;
}

describe('core plugin decoupling APIs', function () {
	beforeEach(function () {
		global $config, $settings_user, $database_sessions, $database_hostname, $database_port, $database_default;

		$this->previous_config  = $config;
		$this->previous_session = $_SESSION ?? null;
		$this->previous_setting = $settings_user ?? null;
		$this->db_key           = "$database_hostname:$database_port:$database_default";
		$this->previous_db      = $database_sessions[$this->db_key] ?? null;

		// No user has a saved setting, so each one gets the default. Cacti ships hide_disabled as 'on';
		// it is off here, except where a test sets it, so the lists show the permissions alone.
		$settings_user                        = ['general' => ['hide_disabled' => ['default' => '']]];
		$_SESSION[OPTIONS_USER]               = ['hide_disabled' => ''];
		$database_sessions[$this->db_key]     = plugin_api_seed_permissions();
	});

	afterEach(function () {
		global $config, $settings_user, $database_sessions;

		$config        = $this->previous_config;
		$settings_user = $this->previous_setting;

		if ($this->previous_session === null) {
			unset($_SESSION);
		} else {
			$_SESSION = $this->previous_session;
		}

		if ($this->previous_db === null) {
			unset($database_sessions[$this->db_key]);
		} else {
			$database_sessions[$this->db_key] = $this->previous_db;
		}
	});

	it('advertises only capabilities core implements', function () {
		expect(cacti_supports('device_dataset'))->toBeTrue()
			->and(cacti_supports('unknown_capability'))->toBeFalse();

		foreach (['safe_process', 'event_bus', 'template_registry', 'theme_tokens', 'schema_helpers'] as $removed) {
			expect(cacti_plugin_capabilities())->not->toHaveKey($removed);
		}
	});

	it('offers one entry point per helper and no unused registries', function () {
		expect(class_exists('Cacti\\Plugin\\PluginApi'))->toBeFalse();

		foreach ([
			'cacti_plugin_process_command', 'cacti_theme_tokens', 'cacti_register_query_dir',
			'cacti_registered_query_dirs', 'cacti_plugin_event_bus', 'cacti_plugin_event_subscribe',
			'cacti_plugin_event_emit', 'cacti_plugin_event_reset', 'cacti_device_dataset_query',
		] as $removed) {
			expect(function_exists($removed))->toBeFalse();
		}

		expect(is_file(CACTI_PATH_INCLUDE . '/css/cacti-tokens.css'))->toBeFalse();
	});

	it('lists only the Devices the user may see', function () {
		expect(array_column(cacti_device_dataset(PLUGIN_API_USER_ALL), 'id'))->toBe([1, 2, 3])
			->and(array_column(cacti_device_dataset(PLUGIN_API_USER_DENIED), 'id'))->toBe([1, 3]);
	});

	it('applies filters inside the permission scope', function () {
		expect(array_column(cacti_device_dataset(PLUGIN_API_USER_ALL, ['site_id' => 1, 'status' => 3]), 'id'))->toBe([1])
			->and(array_column(cacti_device_dataset(PLUGIN_API_USER_ALL, ['poller_id' => 2]), 'id'))->toBe([3])
			->and(array_column(cacti_device_dataset(PLUGIN_API_USER_ALL, ['enabled_only' => true]), 'id'))->toBe([1, 2])
			->and(array_column(cacti_device_dataset(PLUGIN_API_USER_DENIED, ['host_ids' => [2, 3]]), 'id'))->toBe([3])
			->and(cacti_device_dataset(PLUGIN_API_USER_DENIED, ['host_ids' => [0, -4]]))->toBe([])
			->and(array_column(cacti_device_dataset(PLUGIN_API_USER_ALL, ['limit' => 1, 'offset' => 1]), 'id'))->toBe([2]);

		expect(cacti_device_dataset(PLUGIN_API_USER_DENIED, ['host_ids' => [1]]))->toBe([[
			'id'          => 1,
			'description' => 'alpha',
			'hostname'    => 'alpha.example',
			'site_id'     => 1,
			'poller_id'   => 1,
			'status'      => 3,
			'disabled'    => '',
		]]);
	});

	it('needs an explicit user and never falls back to the session', function () {
		$_SESSION[SESS_USER_ID] = PLUGIN_API_USER_ALL;

		expect(cacti_device_dataset(0))->toBe([])
			->and(cacti_device_dataset(-1))->toBe([])
			->and(cacti_device_dataset(99))->toBe([]);
	});

	it('applies the listed user\'s hide_disabled setting, not the signed-in user\'s', function () {
		// The signed-in user hides disabled Devices; the listed one has no such setting.
		$_SESSION[SESS_USER_ID] = PLUGIN_API_USER_DENIED;
		$_SESSION[OPTIONS_USER] = ['hide_disabled' => 'on'];

		expect(array_column(cacti_device_dataset(PLUGIN_API_USER_ALL), 'id'))->toBe([1, 2, 3])
			->and(array_column(cacti_device_dataset(PLUGIN_API_USER_DENIED), 'id'))->toBe([1])
			->and($_SESSION[OPTIONS_USER])->toBe(['hide_disabled' => 'on']);
	});

	it('hides disabled Devices from a listed user who has the shipped default', function () {
		global $settings_user;

		// The signed-in user shows disabled Devices; the listed one never saved the setting.
		$settings_user['general']['hide_disabled']['default'] = 'on';

		$_SESSION[SESS_USER_ID] = PLUGIN_API_USER_DENIED;
		$_SESSION[OPTIONS_USER] = ['hide_disabled' => ''];

		expect(array_column(cacti_device_dataset(PLUGIN_API_USER_ALL), 'id'))->toBe([1, 2])
			->and(array_column(cacti_device_dataset(PLUGIN_API_USER_DENIED), 'id'))->toBe([1, 3])
			->and($_SESSION[OPTIONS_USER])->toBe(['hide_disabled' => '']);
	});

	it('reads the signed-in user when no user is given', function (mixed $user) {
		global $settings_user;

		$settings_user['general']['hide_disabled']['default'] = 'on';

		expect(read_user_setting('hide_disabled', false, false, $user))->toBe('');
	})->with(['zero' => [0], 'null' => [null], 'an absent request variable' => ['']]);

	it('updates only the read key when a forced read refreshes the settings cache', function () {
		global $config;

		$_SESSION[SESS_USER_ID] = PLUGIN_API_USER_DENIED;
		$_SESSION[OPTIONS_USER] = ['hide_disabled' => 'on', 'default_view_mode' => '2'];

		// The cache this process writes: the session on the web, $config on the CLI.
		$cache = CACTI_WEB ? OPTIONS_USER : 'config_user_options_array';

		if (!CACTI_WEB) {
			$config[$cache] = $_SESSION[OPTIONS_USER];
		}

		read_user_setting('hide_disabled', false, true);

		$after = CACTI_WEB ? $_SESSION[$cache] : $config[$cache];

		expect($after)->toHaveKey('default_view_mode')
			->and($after['default_view_mode'])->toBe('2')
			->and($after)->toHaveKey('hide_disabled');
	});

	it('treats every sql_save() result except false as a save', function () {
		expect(cacti_sql_save_ok(42))->toBeTrue()
			->and(cacti_sql_save_ok(0))->toBeTrue()
			->and(cacti_sql_save_ok('17'))->toBeTrue()
			->and(cacti_sql_save_ok('poller_item_key'))->toBeTrue()
			->and(cacti_sql_save_ok(''))->toBeTrue()
			->and(cacti_sql_save_ok(false))->toBeFalse();
	});

	it('asks the main database connection for an answer and keeps it', function () {
		global $database_sessions;

		$connection = new class extends FakeMySQLPDO {
			/** @var list<string> */
			public array $asked = [];

			public function query(string $statement, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
				$this->asked[] = $statement;

				return parent::query($statement, $fetchMode, ...$fetchModeArgs);
			}
		};
		$database_sessions[$this->db_key] = $connection;

		expect(cacti_db_reconnect(false))->toBeTrue()
			->and($connection->asked)->toBe(['SELECT 1'])
			->and($database_sessions[$this->db_key])->toBe($connection);
	});

	it('renders an escaped status pill', function () {
		$pill = cacti_status_pill('<script>alert(1)</script>', 'down', 'bad "quote"');

		expect($pill)->toContain('deviceDown')
			->and($pill)->not->toContain('<script>')
			->and($pill)->toContain('&lt;script&gt;')
			->and(cacti_status_pill('x', 'bogus'))->toContain('deviceUnknown');
	});

	it('provides shared PluginTestStubs', function () {
		require_once dirname(__DIR__) . '/Helpers/PluginTestStubs.php';

		Cacti\Tests\Helpers\PluginTestStubs::reset();
		Cacti\Tests\Helpers\PluginTestStubs::willReturn('db_fetch_cell', 42);

		expect(Cacti\Tests\Helpers\PluginTestStubs::record('db_fetch_cell', 'SELECT 1'))->toBe(42)
			->and(Cacti\Tests\Helpers\PluginTestStubs::callsTo('db_fetch_cell'))->toHaveCount(1);
	});
});
