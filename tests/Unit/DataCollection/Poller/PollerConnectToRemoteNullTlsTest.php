<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* cacti.sql defines the collector TLS columns dbsslkey, dbsslcert, dbsslca and dbsslcapath
 * as NULL by default, so a collector saved without TLS settings has NULL there. */

namespace Cacti\Test\PollerConnectToRemoteNullTls;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

const POLLER_ID = 1;

\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/poller.php', 'poller_connect_to_remote', __NAMESPACE__);

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return $GLOBALS['collector_row'];
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function cacti_log(string $message) : void {
}

function raise_message(string $message) : void {
}

/* The signature of lib/database.php's db_connect_real(); records the arguments instead of connecting. */
function db_connect_real(string $device, string $user, string $pass, string $db_name, string $db_type = 'mysql', int $port = 3306, int $retries = 20,
	bool $db_ssl = false, string $db_ssl_key = '', string $db_ssl_cert = '', string $db_ssl_ca = '', string $db_ssl_capath = '',
	bool $db_ssl_verify_server_cert = true, bool $persist = false) : mixed {
	$GLOBALS['connect_args'] = func_get_args();

	return new \stdClass();
}

function collector_row(array $changes) : array {
	return array_merge([
		'id' => '2', 'name' => 'collector', 'dbhost' => '192.0.2.10', 'dbuser' => 'cactiuser', 'dbpass' => 'secret',
		'dbdefault' => 'cacti', 'dbport' => '3306', 'dbretries' => '2', 'dbssl' => '', 'dbsslkey' => null,
		'dbsslcert' => null, 'dbsslca' => null, 'dbsslcapath' => null, 'dbsslverifyservercert' => 'on',
	], $changes);
}

test('a collector without TLS settings connects although its TLS columns are NULL', function () {
	$GLOBALS['collector_row'] = collector_row([]);

	expect(poller_connect_to_remote(2))->toBeInstanceOf(\stdClass::class)
		->and(array_slice($GLOBALS['connect_args'], 7))->toBe([false, '', '', '', '', true]);
});

test('a collector with TLS settings passes them through', function () {
	$GLOBALS['collector_row'] = collector_row(['dbssl' => 'on', 'dbsslkey' => '/k.pem', 'dbsslcert' => '/c.pem', 'dbsslca' => '/ca.pem', 'dbsslcapath' => '/ca', 'dbsslverifyservercert' => '']);

	expect(poller_connect_to_remote(2))->toBeInstanceOf(\stdClass::class)
		->and(array_slice($GLOBALS['connect_args'], 0, 7))->toBe(['192.0.2.10', 'cactiuser', 'secret', 'cacti', 'mysql', 3306, 2])
		->and(array_slice($GLOBALS['connect_args'], 7))->toBe([true, '/k.pem', '/c.pem', '/ca.pem', '/ca', false]);
});

test('a NULL certificate check keeps verification on', function () {
	$GLOBALS['collector_row'] = collector_row(['dbssl' => 'on', 'dbsslverifyservercert' => null]);

	expect(poller_connect_to_remote(2))->toBeInstanceOf(\stdClass::class)
		->and($GLOBALS['connect_args'][12])->toBeTrue();
});
