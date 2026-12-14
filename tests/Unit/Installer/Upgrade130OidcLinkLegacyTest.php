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
	$this->conn->exec('CREATE TABLE login_providers (id INTEGER PRIMARY KEY, type INTEGER, parameters TEXT)');

	$this->previous = $GLOBALS['database_sessions'] ?? null;

	$GLOBALS['database_sessions'][upgrade_oidc_connection_key()] = $this->conn;
});

afterEach(function () {
	if ($this->previous === null) {
		unset($GLOBALS['database_sessions']);
	} else {
		$GLOBALS['database_sessions'] = $this->previous;
	}
});

test('existing OpenID Connect providers get legacy linking on, and a saved choice or another type is left alone', function () {
	$this->conn->exec("INSERT INTO login_providers (id, type, parameters) VALUES
		(1, 4, '{\"client_id\":\"a\"}'),
		(2, 4, '{\"client_id\":\"b\",\"link_legacy\":\"\"}'),
		(3, 1, '{\"server\":\"ldap\"}'),
		(4, 4, 'not json')");

	ob_start();
	upgrade_oidc_link_legacy_1_3_0();
	upgrade_oidc_link_legacy_1_3_0();
	ob_end_clean();

	expect(upgrade_oidc_parameters($this->conn))->toBe([
		1 => ['client_id' => 'a', 'link_legacy' => 'on'],
		2 => ['client_id' => 'b', 'link_legacy' => ''],
		3 => ['server' => 'ldap'],
		4 => ['link_legacy' => 'on'],
	]);
});
