<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * cacti.sql defines the collector TLS file columns dbsslkey, dbsslcert, dbsslca
 * and dbsslcapath as NULL by default, so a collector saved without TLS settings
 * has NULL there.  poller_connect_to_remote() runs in a child process against
 * stubs; the db_connect_real() stub has the real signature and records the
 * arguments it receives.
 */

/** Connect to collector 2 described by $row and return the db_connect_real() arguments, or the error. */
function _connect_args(array $row) : array {
	$stub = <<<'PHP'
<?php
define('POLLER_ID', 1);

$GLOBALS['row'] = json_decode($argv[2], true);

function cacti_sizeof($array) {
	return (is_array($array) || $array instanceof Countable) ? count($array) : 0;
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = 0) {
}

function raise_message($message) {
}

function db_fetch_row_prepared($sql, $params = [], $log = true, $db_conn = false) {
	return $GLOBALS['row'];
}

function db_connect_real(string $device, string $user, string $pass, string $db_name, string $db_type = 'mysql', int $port = 3306, int $retries = 20,
	bool $db_ssl = false, string $db_ssl_key = '', string $db_ssl_cert = '', string $db_ssl_ca = '', string $db_ssl_capath = '',
	bool $db_ssl_verify_server_cert = true, bool $persist = false) : mixed {
	print json_encode(func_get_args());

	return new stdClass();
}

require $argv[1];

try {
	poller_connect_to_remote(2);
} catch (Throwable $e) {
	print json_encode(['error' => get_class($e)]);
}
PHP;

	$script = tempnam(sys_get_temp_dir(), 'cacti_rc_');
	file_put_contents($script, $stub);

	$row = array_merge([
		'id' => '2', 'name' => 'collector', 'dbhost' => '192.0.2.10', 'dbuser' => 'cactiuser', 'dbpass' => 'secret',
		'dbdefault' => 'cacti', 'dbport' => '3306', 'dbretries' => '2', 'dbssl' => '', 'dbsslkey' => null,
		'dbsslcert' => null, 'dbsslca' => null, 'dbsslcapath' => null, 'dbsslverifyservercert' => 'on',
	], $row);

	$output = [];
	$status = 0;
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg(dirname(__DIR__, 4) . '/lib/poller.php') . ' ' . escapeshellarg(json_encode($row)) . ' 2>&1', $output, $status);

	unlink($script);

	expect($status)->toBe(0, implode("\n", $output));

	return json_decode(implode("\n", $output), true) ?? ['output' => implode("\n", $output)];
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('row');
});

test('a collector without TLS settings connects although its TLS columns are NULL', function () {
	expect(array_slice(_connect_args([]), 7))->toBe([false, '', '', '', '', true]);
});

test('a collector with TLS settings passes them through', function () {
	$args = _connect_args(['dbssl' => 'on', 'dbsslkey' => '/k.pem', 'dbsslcert' => '/c.pem', 'dbsslca' => '/ca.pem', 'dbsslcapath' => '/ca', 'dbsslverifyservercert' => '']);

	expect(array_slice($args, 0, 7))->toBe(['192.0.2.10', 'cactiuser', 'secret', 'cacti', 'mysql', 3306, 2])
		->and(array_slice($args, 7))->toBe([true, '/k.pem', '/c.pem', '/ca.pem', '/ca', false]);
});

test('a NULL certificate check keeps verification on', function () {
	expect(_connect_args(['dbssl' => 'on', 'dbsslverifyservercert' => null])[12] ?? null)->toBeTrue();
});

afterEach(function () : void {
	$this->restoreGlobals();
});
