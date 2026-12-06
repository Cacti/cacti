<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// Use a disposable MariaDB server whose test account can create databases.
if (PHP_SAPI !== 'cli') {
	exit;
}

$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/RequestCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';
require $root . '/lib/database.php';
require $root . '/lib/poller.php';

foreach (['cacti_sizeof', 'cacti_count', 'cacti_object_hash', 'clean_up_lines', 'array_rekey', 'cacti_has_control_chars'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}

function cacti_log($message, $output = false, $facility = 'SYSTEM', $level = 2) {
	if ($facility === 'REPLICATE') {
		$GLOBALS['replication_messages'][] = $message;
	}
}

function cacti_debug_backtrace($message, $output = false, $log = true, $level = 0, $skip = 0) {
	// The final case generates an expected database read error.
}

function item_ids($db) {
	return array_map('intval', $db->query('SELECT item_id FROM user_auth_perms ORDER BY item_id')->fetchAll(PDO::FETCH_COLUMN));
}

$database_hostname = getenv('PROCESS_DB_HOST') ?: '127.0.0.1';
$database_port     = getenv('PROCESS_DB_PORT') ?: '3306';
$user              = getenv('PROCESS_DB_USER') ?: 'root';
$password          = getenv('PROCESS_DB_PASSWORD') ?: '';
$dsn               = "mysql:host=$database_hostname;port=$database_port;charset=utf8mb4";
$admin             = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$database_default  = 'cacti_test_perm_source';
$owns_source       = false;
$owns_collector    = false;

if ((int) $admin->query("SELECT GET_LOCK('cacti_test_permission_replication', 30)")->fetchColumn() !== 1) {
	throw new RuntimeException('Could not acquire the permission replication fixture lock');
}

try {
	$admin->exec('CREATE DATABASE cacti_test_perm_source');
	$owns_source = true;
	$admin->exec('CREATE DATABASE cacti_test_perm_collector');
	$owns_collector = true;

	$source          = new PDO("$dsn;dbname=cacti_test_perm_source", $user, $password);
	$local_db_cnn_id = new PDO("$dsn;dbname=cacti_test_perm_collector", $user, $password);
	$schema = [
		'CREATE TABLE user_auth (id INT PRIMARY KEY)',
		'CREATE TABLE user_auth_group LIKE user_auth',
		'CREATE TABLE user_auth_group_members LIKE user_auth',
		'CREATE TABLE user_auth_group_perms LIKE user_auth',
		'CREATE TABLE user_auth_group_realm LIKE user_auth',
		'CREATE TABLE user_auth_perms (user_id INT, item_id INT, type INT, PRIMARY KEY (user_id, item_id, type)) ENGINE=InnoDB',
		'CREATE TABLE user_auth_realm (realm_id INT, user_id INT, PRIMARY KEY (realm_id, user_id))',
		'CREATE TABLE user_auth_row_cache LIKE user_auth',
		'CREATE TABLE user_domains LIKE user_auth',
		'CREATE TABLE user_domains_ldap LIKE user_auth',
		'CREATE TABLE poller_item (poller_id INT, action INT)',
		'CREATE TABLE poller (id INT, snmp INT, script INT, server INT)',
	];
	foreach ($schema as $statement) {
		$source->exec($statement);
		$local_db_cnn_id->exec($statement);
	}

	// A collector syncing its own ID uses its local connection for the destination.
	$config = ['poller_id' => 2, 'is_web' => false];
	$database_sessions["$database_hostname:$database_port:$database_default"] = $source;

	$source->exec('DELETE FROM user_auth_realm');
	$source->exec('INSERT INTO user_auth_realm (realm_id, user_id) VALUES (8, 3)');
	foreach (['empty', 'populated', 'failed'] as $case) {
		$source->exec('DELETE FROM user_auth_perms');
		$local_db_cnn_id->exec('DELETE FROM user_auth_realm');
		$local_db_cnn_id->exec('DELETE FROM user_auth_perms');
		$local_db_cnn_id->exec('INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (3, 7, 1)');
		if ($case === 'populated') {
			$source->exec('INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (3, 9, 1)');
		} elseif ($case === 'failed') {
			// SHOW CREATE TABLE still succeeds, but InnoDB can no longer read this table.
			$source->exec('ALTER TABLE user_auth_perms DISCARD TABLESPACE');
			$source->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
		}

		$replication_messages    = [];
		$result                  = db_fetch_assoc('SELECT * FROM user_auth_perms', false);
		$source_items            = is_array($result) ? array_map('intval', array_column($result, 'item_id')) : $result;
		$expected_source         = $case === 'failed' ? false : ($case === 'empty' ? [] : [9]);

		if ($source_items !== $expected_source) {
			throw new RuntimeException("Unexpected source query result: $case");
		}

		if (!replicate_out(2, 'auth')) {
			throw new RuntimeException("Replication did not finish: $case");
		}
		$expected = $case === 'failed' ? [7] : ($case === 'empty' ? [] : [9]);
		if (item_ids($local_db_cnn_id) !== $expected) {
			throw new RuntimeException("Unexpected collector direct permissions: $case");
		}
		if ((int) $local_db_cnn_id->query('SELECT realm_id FROM user_auth_realm WHERE user_id = 3')->fetchColumn() !== 8) {
			throw new RuntimeException("The next auth table was not synchronized: $case");
		}
		$warnings = preg_grep('/user_auth_perms.*2/', $replication_messages);
		if (count($warnings) !== ($case === 'failed' ? 1 : 0)) {
			throw new RuntimeException("Unexpected replication warning: $case");
		}
	}
} finally {
	if ($owns_collector) {
		$admin->exec('DROP DATABASE cacti_test_perm_collector');
	}
	if ($owns_source) {
		$admin->exec('DROP DATABASE cacti_test_perm_source');
	}
	$admin->query("SELECT RELEASE_LOCK('cacti_test_permission_replication')");
}

print "Passed empty, populated and failed permission replication\n";
