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

/*
 * The 1.3.0 upgrade adopts the Credentials plugin's tables.  Against a real
 * MariaDB server: a plugin 1.0 table (before provider_id) and an empty
 * database both end with the schema cacti.sql creates, stored ids, ciphertext
 * and provider references are kept byte for byte, and running the upgrade
 * again changes nothing.
 *
 * CACTI_TEST_DB_HOST, _PORT, _USER and _PASS (or the CACTI_DQ_DB_* settings of
 * the changed-PHP workflow) select a disposable server.  The account needs
 * CREATE DATABASE; each test creates and drops its own database.  Without
 * either host the tests are skipped.
 */

require_once dirname(__DIR__) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 2) . '/install/functions.php';
require_once dirname(__DIR__, 2) . '/install/upgrades/1_3_0.php';

function credentials_adoption_server() : array {
	$dq = !getenv('CACTI_TEST_DB_HOST');

	return [
		'host' => (string) getenv($dq ? 'CACTI_DQ_DB_HOST' : 'CACTI_TEST_DB_HOST'),
		'port' => (int) (getenv($dq ? 'CACTI_DQ_DB_PORT' : 'CACTI_TEST_DB_PORT') ?: 3306),
		'user' => getenv($dq ? 'CACTI_DQ_DB_USER' : 'CACTI_TEST_DB_USER') ?: 'root',
		'pass' => getenv($dq ? 'CACTI_DQ_DB_PASSWORD' : 'CACTI_TEST_DB_PASS') ?: '',
	];
}

function credentials_adoption_pdo(string $database = '') : PDO {
	$server = credentials_adoption_server();
	$dsn    = "mysql:host={$server['host']};port={$server['port']};charset=utf8mb4" . ($database != '' ? ";dbname=$database" : '');

	return new PDO($dsn, $server['user'], $server['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

/** The CREATE TABLE statement cacti.sql ships for one table. */
function credentials_adoption_shipped_ddl(string $table) : string {
	$sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');

	if (!preg_match('/CREATE TABLE `' . preg_quote($table, '/') . '` \(.*?\) ENGINE=[^;]*;/s', $sql, $match)) {
		throw new RuntimeException("cacti.sql has no CREATE TABLE for $table");
	}

	return $match[0];
}

/** Columns and indexes as MariaDB reports them, for comparing two schemas. */
function credentials_adoption_schema(PDO $pdo, string $table) : array {
	$columns = $pdo->query("SHOW FULL COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
	$indexes = $pdo->query("SHOW INDEX FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);

	$indexes = array_map(fn ($i) => [$i['Key_name'], $i['Seq_in_index'], $i['Column_name'], $i['Non_unique']], $indexes);

	// an index added by the upgrade is listed after the older ones
	sort($indexes);

	return [
		'columns' => array_map(fn ($c) => [$c['Field'], $c['Type'], $c['Null'], $c['Default'], $c['Extra']], $columns),
		'indexes' => $indexes,
	];
}

function credentials_adoption_rows(PDO $pdo, string $table) : array {
	return $pdo->query("SELECT * FROM `$table` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
}

function credentials_adoption_upgrade() : void {
	ob_start();
	upgrade_credentials_1_3_0();
	ob_end_clean();
}

beforeEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	if (credentials_adoption_server()['host'] === '' || !extension_loaded('pdo_mysql')) {
		test()->markTestSkipped('Set CACTI_TEST_DB_HOST (or CACTI_DQ_DB_HOST) to a disposable MariaDB server to run this test.');
	}

	$this->db_globals = [$database_sessions, $database_hostname, $database_port, $database_default];
	$this->cli_cache  = $config[OPTIONS_CLI] ?? null;

	$this->database = 'cacti_credentials_adopt_' . getmypid();
	$this->shipped  = $this->database . '_shipped';
	$this->admin    = credentials_adoption_pdo();

	foreach ([$this->database, $this->shipped] as $name) {
		$this->admin->exec("DROP DATABASE IF EXISTS `$name`");
		$this->admin->exec("CREATE DATABASE `$name` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
	}

	$server = credentials_adoption_server();
	$conn   = db_connect_real($server['host'], $server['user'], $server['pass'], $this->database, 'mysql', $server['port'], 1);

	expect($conn)->toBeInstanceOf(PDO::class);

	$database_hostname = $server['host'];
	$database_port     = $server['port'];
	$database_default  = $this->database;

	$this->other = credentials_adoption_pdo($this->database);

	$this->other->exec("CREATE TABLE settings (
		name VARCHAR(75) NOT NULL PRIMARY KEY,
		value VARCHAR(4096) NOT NULL DEFAULT ''
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	$this->other->exec('CREATE TABLE user_auth_realm (realm_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, PRIMARY KEY (realm_id, user_id)) ENGINE=InnoDB');
	$this->other->exec('CREATE TABLE user_auth_group_realm (group_id INT UNSIGNED NOT NULL, realm_id INT UNSIGNED NOT NULL, PRIMARY KEY (group_id, realm_id)) ENGINE=InnoDB');

	$shipped = credentials_adoption_pdo($this->shipped);
	$shipped->exec(credentials_adoption_shipped_ddl('credentials'));
	$shipped->exec(credentials_adoption_shipped_ddl('credential_providers'));

	$this->shipped_pdo = $shipped;
});

afterEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	if (!isset($this->db_globals)) {
		return;
	}

	foreach ([$this->database, $this->shipped] as $name) {
		$this->admin->exec("DROP DATABASE IF EXISTS `$name`");
	}

	[$database_sessions, $database_hostname, $database_port, $database_default] = $this->db_globals;

	if ($this->cli_cache === null) {
		unset($config[OPTIONS_CLI]);
	} else {
		$config[OPTIONS_CLI] = $this->cli_cache;
	}
});

test('a plugin 1.0 credentials table is adopted with its rows intact and the shipped schema', function () {
	// The Credentials plugin 1.0 table: no provider_id, and no providers table yet.
	$this->other->exec("CREATE TABLE credentials (
		id int(10) unsigned NOT NULL AUTO_INCREMENT,
		name varchar(128) NOT NULL DEFAULT '',
		description varchar(255) NOT NULL DEFAULT '',
		type varchar(64) NOT NULL DEFAULT '',
		user_id int(10) unsigned NOT NULL DEFAULT '0',
		enabled varchar(3) NOT NULL DEFAULT 'on',
		properties longtext NOT NULL,
		create_date timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
		last_updated timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
		PRIMARY KEY (id),
		KEY name (name),
		KEY type (type),
		KEY user_id (user_id)
	) ENGINE=InnoDB COMMENT='Stored credentials managed by the Credentials plugin'");

	$ciphertext = cacti_encrypt_secret_with_key('s3cret', str_repeat('k', 32));

	$insert = $this->other->prepare("INSERT INTO credentials (id, name, type, user_id, properties, create_date, last_updated)
		VALUES (?, ?, 'userpass', 1, ?, '2026-01-02 03:04:05', '2026-01-02 03:04:05')");
	$insert->execute([7, 'core-router', json_encode(['username' => 'netops', 'password' => $ciphertext])]);
	$insert->execute([42, 'vault-backed', json_encode(['username' => 'svc', 'password' => 'kv/app#pw'])]);

	$before = credentials_adoption_rows($this->other, 'credentials');

	credentials_adoption_upgrade();

	$after = credentials_adoption_rows($this->other, 'credentials');

	expect(array_map('intval', array_column($after, 'id')))->toBe([7, 42])
		->and(array_map('intval', array_column($after, 'provider_id')))->toBe([0, 0]);

	foreach ($before as $i => $row) {
		foreach ($row as $column => $value) {
			expect($after[$i][$column])->toBe($value, "credentials.$column of row {$row['id']} changed");
		}
	}

	expect(json_decode($after[0]['properties'], true)['password'])->toBe($ciphertext)
		->and(json_decode($after[1]['properties'], true)['password'])->toBe('kv/app#pw');

	foreach (['credentials', 'credential_providers'] as $table) {
		expect(credentials_adoption_schema($this->other, $table))->toBe(credentials_adoption_schema($this->shipped_pdo, $table), "$table differs from cacti.sql");
	}

	// Running the upgrade again is a no-op.
	$schema = credentials_adoption_schema($this->other, 'credentials');

	credentials_adoption_upgrade();

	expect(credentials_adoption_rows($this->other, 'credentials'))->toBe($after)
		->and(credentials_adoption_schema($this->other, 'credentials'))->toBe($schema);
});

test('a database without the plugin gets the shipped credentials tables', function () {
	credentials_adoption_upgrade();
	credentials_adoption_upgrade();

	foreach (['credentials', 'credential_providers'] as $table) {
		expect(credentials_adoption_schema($this->other, $table))->toBe(credentials_adoption_schema($this->shipped_pdo, $table), "$table differs from cacti.sql");
	}

	expect(credentials_adoption_rows($this->other, 'credentials'))->toBe([]);
});

test('provider rows and their encrypted configuration are kept', function () {
	$this->other->exec(credentials_adoption_shipped_ddl('credential_providers'));

	$config = json_encode(['address' => 'https://vault.example.com', 'token' => cacti_encrypt_secret_with_key('t0ken', str_repeat('k', 32))]);

	$this->other->prepare("INSERT INTO credential_providers (id, name, type, properties) VALUES (3, 'Prod Vault', 'vault', ?)")->execute([$config]);

	$before = credentials_adoption_rows($this->other, 'credential_providers');

	credentials_adoption_upgrade();

	expect(credentials_adoption_rows($this->other, 'credential_providers'))->toBe($before);
});
