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
 * The 1.3.0 upgrade turns on Link Accounts Created Before Identity Linking for
 * the OpenID Connect providers that already exist, so their never-linked
 * accounts are not locked out. It runs against an in-memory database.
 */

namespace Upgrade130OidcLinkLegacyTest;

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';
require_once CACTI_PATH_BASE . '/install/functions.php';
require_once CACTI_PATH_BASE . '/install/upgrades/1_3_0.php';

/**
 * Returns the connection key the database helpers look up by default.
 *
 * @return string The key.
 */
function upgrade_oidc_connection_key() : string {
	global $database_default, $database_hostname, $database_port;

	return "$database_hostname:$database_port:$database_default";
}

/**
 * Reads every provider's parameters after the upgrade.
 *
 * @param \PDO $conn The in-memory database.
 *
 * @return array<int, array> The decoded parameters by provider id.
 */
function upgrade_oidc_parameters(\PDO $conn) : array {
	return array_map(static fn ($json) => json_decode($json, true), $conn->query('SELECT id, parameters FROM login_providers ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR));
}

beforeEach(function () {
	$this->conn = new \FakeMySQLPDO();
	$this->conn->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$this->conn->exec('CREATE TABLE login_providers (id INTEGER PRIMARY KEY, name TEXT, type INTEGER, parameters TEXT)');
	$this->conn->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT)');
	$this->conn->exec("INSERT INTO user_auth VALUES (3, 'admin'), (12, 'alice')");

	// cacti_log() writes the upgrade's SECURITY line to this file. The options
	// go straight into read_config_option()'s per-process cache.
	$this->log             = tempnam(sys_get_temp_dir(), 'cacti-oidc-upgrade-log');
	$this->previous        = $GLOBALS['database_sessions'] ?? null;
	$this->previousOptions = $GLOBALS['config'][OPTIONS_CLI] ?? null;

	$GLOBALS['config'][OPTIONS_CLI] = ['log_destination' => 1, 'log_verbosity' => 2, 'path_cactilog' => $this->log] + ($this->previousOptions ?? []);

	$GLOBALS['database_sessions'][upgrade_oidc_connection_key()] = $this->conn;
});

afterEach(function () {
	if ($this->previous === null) {
		unset($GLOBALS['database_sessions']);
	} else {
		$GLOBALS['database_sessions'] = $this->previous;
	}

	if ($this->previousOptions === null) {
		unset($GLOBALS['config'][OPTIONS_CLI]);
	} else {
		$GLOBALS['config'][OPTIONS_CLI] = $this->previousOptions;
	}

	if (is_file($this->log)) {
		unlink($this->log);
	}
});

test('existing OpenID Connect providers get a 90-day legacy linking window for current accounts, logged once', function () {
	$this->conn->exec("INSERT INTO login_providers (id, name, type, parameters) VALUES
		(1, 'Corporate', 4, '{\"client_id\":\"a\"}'),
		(2, 'Saved', 4, '{\"client_id\":\"b\",\"link_legacy\":\"\"}'),
		(3, 'Directory', 1, '{\"server\":\"ldap\"}'),
		(4, 'Broken', 4, 'not json'),
		(5, 'Windowless', 4, '{\"link_legacy\":\"on\"}'),
		(6, 'Running', 4, '{\"link_legacy\":\"on\",\"link_legacy_since\":100,\"link_legacy_max_user\":2}')");

	$before = time();

	ob_start();
	upgrade_oidc_link_legacy_1_3_0();
	upgrade_oidc_link_legacy_1_3_0();
	ob_end_clean();

	$parameters = upgrade_oidc_parameters($this->conn);

	foreach ([1, 4, 5] as $id) {
		expect($parameters[$id]['link_legacy'])->toBe('on')
			->and($parameters[$id]['link_legacy_since'])->toBeGreaterThanOrEqual($before)
			->and($parameters[$id]['link_legacy_max_user'])->toBe(12);
	}

	expect($parameters[1]['client_id'])->toBe('a')
		->and($parameters[2])->toBe(['client_id' => 'b', 'link_legacy' => ''])
		->and($parameters[3])->toBe(['server' => 'ldap'])
		->and($parameters[6])->toBe(['link_legacy' => 'on', 'link_legacy_since' => 100, 'link_legacy_max_user' => 2]);

	$until = date('Y-m-d', $parameters[1]['link_legacy_since'] + 90 * 86400);
	$log   = (string) file_get_contents($this->log);

	expect(substr_count($log, 'SECURITY: Upgrade turned on'))->toBe(3)
		->and($log)->toContain("SECURITY: Upgrade turned on 'Link Accounts Created Before Identity Linking' for Login Provider 'Corporate' (id 1) until $until, for accounts up to id 12")
		->and($log)->toContain("Login Provider 'Broken' (id 4)");
});

test('an upgrade from a release without login providers changes nothing', function () {
	$this->conn->exec('DROP TABLE login_providers');

	ob_start();
	upgrade_oidc_link_legacy_1_3_0();
	ob_end_clean();

	expect((string) file_get_contents($this->log))->not->toContain('SECURITY')
		->and($this->conn->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'login_providers'")->fetchColumn())->toBe(0);
});
