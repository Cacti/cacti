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
 * the OpenID Connect providers that already exist, and records the accounts it
 * covers, so their never-linked accounts are not locked out. It runs against
 * an in-memory database.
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

/**
 * Reads the accounts recorded for automatic linking.
 *
 * @param \PDO $conn The in-memory database.
 *
 * @return array<int, array<int, int>> The recorded account ids by provider id.
 */
function upgrade_oidc_recorded(\PDO $conn) : array {
	$recorded = [];

	foreach ($conn->query('SELECT provider_id, user_id FROM user_auth_identity_legacy ORDER BY provider_id, user_id')->fetchAll(\PDO::FETCH_NUM) as [$provider, $user]) {
		$recorded[(int) $provider][] = (int) $user;
	}

	return $recorded;
}

/**
 * A statement that fails on execute() when its SQL contains a marker, as a
 * statement stopped by a timeout would.
 */
final class FailingStatement extends \PDOStatement {
	/**
	 * Remember the marker.
	 *
	 * @param string $marker Text of the SQL that fails.
	 */
	protected function __construct(private string $marker) {
	}

	/**
	 * Fail when the SQL contains the marker, otherwise execute normally.
	 *
	 * @param array|null $params The bound values.
	 *
	 * @return bool The result.
	 */
	public function execute(?array $params = null) : bool {
		if (str_contains($this->queryString, $this->marker)) {
			// MySQL error 3024, which the database helper does not retry.
			$failure            = new class('Query execution was interrupted, maximum statement execution time exceeded') extends \PDOException {
				protected $code = 'HY000';
			};
			$failure->errorInfo = ['HY000', 3024, 'Query execution was interrupted, maximum statement execution time exceeded'];

			throw $failure;
		}

		return parent::execute($params);
	}
}

beforeEach(function () {
	$this->conn = new \FakeMySQLPDO();
	$this->conn->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$this->conn->exec('CREATE TABLE login_providers (id INTEGER PRIMARY KEY, name TEXT, type INTEGER, parameters TEXT)');
	$this->conn->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, realm INTEGER)');
	$this->conn->exec('CREATE TABLE user_auth_identity_legacy (provider_id INTEGER, user_id INTEGER, PRIMARY KEY (provider_id, user_id))');
	$this->conn->exec("INSERT INTO user_auth VALUES (3, 'admin', 0), (12, 'alice', 1001), (13, 'bob', 1001), (20, 'carol', 1005), (21, 'dan', 1006), (25, 'erin', 1006), (30, 'fay', 1007)");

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

test('existing OpenID Connect providers get a 90-day legacy linking window for their current accounts, recorded and logged once', function () {
	$this->conn->exec("INSERT INTO login_providers (id, name, type, parameters) VALUES
		(1, 'Corporate', 4, '{\"client_id\":\"a\"}'),
		(2, 'Saved', 4, '{\"client_id\":\"b\",\"link_legacy\":\"\"}'),
		(3, 'Directory', 1, '{\"server\":\"ldap\"}'),
		(4, 'Broken', 4, 'not json'),
		(5, 'Windowless', 4, '{\"link_legacy\":\"on\"}'),
		(6, 'Cutoff', 4, '{\"link_legacy\":\"on\",\"link_legacy_since\":100,\"link_legacy_max_user\":21}'),
		(7, 'Recorded', 4, '{\"link_legacy\":\"on\",\"link_legacy_since\":200}')");
	// Provider 7's window is already recorded; provider 2's stale row stays unread.
	$this->conn->exec('INSERT INTO user_auth_identity_legacy VALUES (7, 99), (2, 98)');

	$before = time();

	ob_start();
	upgrade_oidc_link_legacy_1_3_0();
	$first   = upgrade_oidc_parameters($this->conn);
	$records = upgrade_oidc_recorded($this->conn);
	// A new account after the upgrade is not recorded by running it again.
	$this->conn->exec("INSERT INTO user_auth VALUES (14, 'mallory', 1001)");
	upgrade_oidc_link_legacy_1_3_0();
	ob_end_clean();

	$parameters = upgrade_oidc_parameters($this->conn);

	foreach ([1, 4, 5] as $id) {
		expect($parameters[$id]['link_legacy'])->toBe('on')
			->and($parameters[$id]['link_legacy_since'])->toBeGreaterThanOrEqual($before)
			->and($parameters[$id])->not->toHaveKey('link_legacy_max_user');
	}

	// The second run changes nothing; the earlier develop build's cutoff becomes
	// the accounts up to it, in its own window.
	expect($parameters)->toBe($first)
		->and(upgrade_oidc_recorded($this->conn))->toBe($records)
		->and($records)->toBe([1 => [12, 13], 2 => [98], 5 => [20], 6 => [21], 7 => [99]])
		->and($parameters[1]['client_id'])->toBe('a')
		->and($parameters[2])->toBe(['client_id' => 'b', 'link_legacy' => ''])
		->and($parameters[3])->toBe(['server' => 'ldap'])
		->and($parameters[6])->toBe(['link_legacy' => 'on', 'link_legacy_since' => 100])
		->and($parameters[7])->toBe(['link_legacy' => 'on', 'link_legacy_since' => 200]);

	$until = date('Y-m-d', $parameters[1]['link_legacy_since'] + 90 * 86400);
	$log   = (string) file_get_contents($this->log);

	expect(substr_count($log, 'SECURITY: Upgrade '))->toBe(4)
		->and($log)->toContain("SECURITY: Upgrade turned on 'Link Accounts Created Before Identity Linking' for Login Provider 'Corporate' (id 1) until $until, for its 2 existing accounts")
		->and($log)->toContain("Login Provider 'Broken' (id 4) until $until, for its 0 existing accounts")
		->and($log)->toContain("SECURITY: Upgrade recorded the accounts covered by 'Link Accounts Created Before Identity Linking' for Login Provider 'Cutoff' (id 6) until " . date('Y-m-d', 100 + 90 * 86400) . ', for its 1 existing accounts');
});

test('a provider whose accounts or window cannot be stored is left for the next run', function (string $marker) {
	$this->conn->exec("INSERT INTO login_providers (id, name, type, parameters) VALUES (1, 'Corporate', 4, '{\"client_id\":\"a\"}')");
	$this->conn->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [FailingStatement::class, [$marker]]);

	ob_start();
	upgrade_oidc_link_legacy_1_3_0();
	ob_end_clean();

	expect(upgrade_oidc_parameters($this->conn))->toBe([1 => ['client_id' => 'a']])
		->and((string) file_get_contents($this->log))->not->toContain('SECURITY: Upgrade turned on');

	// The next run, with the database working, completes the step.
	$this->conn->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);

	ob_start();
	upgrade_oidc_link_legacy_1_3_0();
	ob_end_clean();

	expect(upgrade_oidc_parameters($this->conn)[1]['link_legacy'])->toBe('on')
		->and(upgrade_oidc_recorded($this->conn))->toBe([1 => [12, 13]]);
})->with([
	'the accounts cannot be recorded' => ['INSERT INTO user_auth_identity_legacy'],
	'the window cannot be stored'     => ['UPDATE login_providers'],
]);

test('an upgrade from a release without login providers changes nothing', function () {
	$this->conn->exec('DROP TABLE login_providers');

	ob_start();
	upgrade_oidc_link_legacy_1_3_0();
	ob_end_clean();

	expect((string) file_get_contents($this->log))->not->toContain('SECURITY')
		->and($this->conn->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'login_providers'")->fetchColumn())->toBe(0);
});
