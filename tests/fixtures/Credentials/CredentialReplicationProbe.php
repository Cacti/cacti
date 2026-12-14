<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\CredentialReplication;

/*
 * Request coverage probe for the credential replication to remote data
 * collectors.  replicate_out_full_tables() and credentials_replicate_config()
 * are loaded unchanged; the database and the copy to a collector are
 * recorders.  The credentials class copies exactly the two credential tables,
 * a full synchronization includes them, and a change is pushed to every
 * collector that is online and to no other.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$work = sys_get_temp_dir() . '/cacti_crp_' . getmypid() . '_' . uniqid();
mkdir($work);
file_put_contents($work . '/poller.php', '<?php');
define('CACTI_PATH_LIBRARY', $work);

$GLOBALS['crp_calls'] = [];

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = 0) {
}

function cacti_sizeof($value) {
	return is_countable($value) ? count($value) : 0;
}

function read_config_option($name, $force = false) {
	return $name === 'poller_interval' ? 300 : '';
}

function db_fetch_assoc($sql, $log = true, $db_conn = false) {
	if (str_contains($sql, 'FROM poller')) {
		$GLOBALS['crp_calls'][] = 'read pollers';

		return [['id' => 2, 'last_polled' => 30], ['id' => 3, 'last_polled' => 900], ['id' => 4, 'last_polled' => 599]];
	}

	$GLOBALS['crp_calls'][] = 'read ' . substr($sql, strlen('SELECT * FROM '));

	return [];
}

function array_rekey($array, $key, $value) {
	return array_column($array, $value, $key);
}

function replicate_out_table($db_conn, &$data, $table, $remote_poller_id, $truncate = true, $exclude = false) {
	$GLOBALS['crp_calls'][] = "copy $table to $remote_poller_id";
}

function replicate_out($remote_poller_id = 1, $class = 'all') {
	$GLOBALS['crp_calls'][] = "replicate $class to $remote_poller_id";

	return true;
}

$root = dirname(__DIR__, 3);

\cacti_fixture_source_function($root . '/lib/poller.php', 'replicate_out_full_tables', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/credentials.php', 'credentials_replicate_config', __NAMESPACE__);

function crp_assert(bool $ok, string $message) : void {
	if (!$ok) {
		throw new \RuntimeException('Assertion failed: ' . $message . ' ' . json_encode($GLOBALS['crp_calls']));
	}
}

replicate_out_full_tables(null, 'credentials', 2);
crp_assert($GLOBALS['crp_calls'] === ['read credential_providers', 'copy credential_providers to 2', 'read credentials', 'copy credentials to 2'], 'the credentials class copies exactly the credential tables');

$GLOBALS['crp_calls'] = [];
replicate_out_full_tables(null, 'all', 2);
crp_assert(in_array('copy credential_providers to 2', $GLOBALS['crp_calls'], true) && in_array('copy credentials to 2', $GLOBALS['crp_calls'], true), 'a full synchronization includes the credential tables');

$GLOBALS['crp_calls'] = [];
credentials_replicate_config();
crp_assert($GLOBALS['crp_calls'] === ['read pollers', 'replicate credentials to 2', 'replicate credentials to 4'], 'a change reaches every online collector and no other');

unlink($work . '/poller.php');
rmdir($work);

print json_encode(['passed' => 3], JSON_THROW_ON_ERROR) . "\n";
