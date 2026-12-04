<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// Use a disposable MariaDB server whose test account can create databases and users.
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
	// The restricted connection deliberately cannot read one table.
}

function item_ids($db) {
	return array_map('intval', $db->query('SELECT item_id FROM user_auth_perms ORDER BY item_id')->fetchAll(PDO::FETCH_COLUMN));
}

$database_hostname = getenv('PROCESS_DB_HOST') ?: '127.0.0.1';
$database_port     = getenv('PROCESS_DB_PORT') ?: '3306';
$user              = getenv('PROCESS_DB_USER') ?: 'root';
$password          = getenv('PROCESS_DB_PASSWORD') ?: '';
$dsn               = "mysql:host=$database_hostname;port=$database_port;charset=utf8mb4";
$admin             = new PDO($dsn, $user, $password);
$suffix            = bin2hex(random_bytes(8));
$database_default  = 'perms_source_' . $suffix;
$collector         = 'perms_remote_' . $suffix;
$reader            = 'perms_' . $suffix;
$reader_password   = bin2hex(random_bytes(16));
$key               = "$database_hostname:$database_port:$database_default";

try {
	$admin->exec("CREATE DATABASE `$database_default`");
	$admin->exec("CREATE DATABASE `$collector`");
	$admin->exec("CREATE USER '$reader'@'%' IDENTIFIED BY " . $admin->quote($reader_password));
	$source          = new PDO("$dsn;dbname=$database_default", $user, $password);
	// A collector syncing its own ID uses its local connection for the destination.
	$local_db_cnn_id = new PDO("$dsn;dbname=$collector", $user, $password);
	$config          = ['poller_id' => 2, 'is_web' => false];
	$tables          = ['user_auth', 'user_auth_group', 'user_auth_group_members', 'user_auth_group_perms',
		'user_auth_group_realm', 'user_auth_perms', 'user_auth_realm', 'user_auth_row_cache',
		'user_domains', 'user_domains_ldap'];

	foreach ($tables as $table) {
		if ($table === 'user_auth_perms') {
			$source->exec("CREATE TABLE $table (user_id INT, item_id INT, type INT, PRIMARY KEY (user_id, item_id, type))");
		} elseif ($table === 'user_auth_realm') {
			$source->exec("CREATE TABLE $table (realm_id INT, user_id INT, PRIMARY KEY (realm_id, user_id))");
		} else {
			$source->exec("CREATE TABLE $table (id INT PRIMARY KEY)");
		}
		$local_db_cnn_id->exec("CREATE TABLE $table LIKE `$database_default`.$table");
		// INSERT permits SHOW CREATE TABLE independently of the SELECT privilege.
		$privilege = $table === 'user_auth_perms' ? 'INSERT' : 'SELECT';
		$admin->exec("GRANT $privilege ON `$database_default`.$table TO '$reader'@'%'");
	}
	$source->exec('CREATE TABLE poller_item (poller_id INT, action INT)');
	$source->exec('CREATE TABLE poller (id INT, snmp INT, script INT, server INT)');
	$admin->exec("GRANT SELECT ON `$database_default`.poller_item TO '$reader'@'%'");
	$admin->exec("GRANT UPDATE, SELECT ON `$database_default`.poller TO '$reader'@'%'");
	$restricted = new PDO("$dsn;dbname=$database_default", $reader, $reader_password,
		[PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);

	foreach (['failed', 'empty', 'populated'] as $case) {
		$source->exec('DELETE FROM user_auth_perms');
		$source->exec('REPLACE INTO user_auth_realm VALUES (8, 3)');
		$local_db_cnn_id->exec('DELETE FROM user_auth_realm');
		$local_db_cnn_id->exec('DELETE FROM user_auth_perms');
		$local_db_cnn_id->exec('INSERT INTO user_auth_perms VALUES (3, 7, 1)');
		if ($case === 'populated') {
			$source->exec('INSERT INTO user_auth_perms VALUES (3, 9, 1)');
		}

		$database_sessions[$key] = $case === 'failed' ? $restricted : $source;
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
	$admin->exec("DROP USER IF EXISTS '$reader'@'%'");
	$admin->exec("DROP DATABASE IF EXISTS `$collector`");
	$admin->exec("DROP DATABASE IF EXISTS `$database_default`");
}

print "Passed failed, empty and populated permission replication\n";
