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
 * Exercises the unchanged Sign-in Throttling helpers of lib/auth.php, the
 * poller maintenance call that purges their counts and the 1.3.0 upgrade
 * step that creates their table, with the Cacti runtime
 * replaced by fakes, and prints what they returned and logged.
 */

use Cacti\RateLimiter\InMemoryStorage;
use Cacti\RateLimiter\WindowState;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 2);

require $root . '/include/global_constants.php';
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/RateLimiter/Autoload.php';

$settings = [];
$log      = [];

function read_config_option($name) {
	return $GLOBALS['settings'][$name] ?? '';
}
function cacti_log($message, $output = false, $environ = '', $level = 0) {
	$GLOBALS['log'][] = $environ . ' ' . $message;
}
function get_client_addr() {
	return $GLOBALS['client'] ?? '198.51.100.4';
}
function db_fetch_cell_prepared($sql, $params = [], $col = '', $log = true) {
	return $GLOBALS['ids'][$params[0] ?? ''] ?? false;
}
function get_auth_realms($login = false) {
	return [0 => ['name' => 'Local'], 1001 => ['name' => 'Directory']];
}
function cacti_secret_key() {
	return str_repeat('k', 32);
}

foreach (['auth_log_failure', 'auth_log_value', 'auth_throttle_address', 'auth_throttle_account_key', 'auth_username_well_formed', 'auth_throttle_identity', 'auth_throttle_storage', 'auth_throttle_limiters', 'auth_throttle_unavailable', 'auth_throttle_attempt', 'auth_throttle_clear', 'auth_login_realm', 'auth_throttle_resolved_limiter', 'auth_throttle_resolved_charge', 'auth_throttle_resolved_clear', 'auth_throttle_purge'] as $function) {
	cacti_fixture_source_function($root . '/lib/auth.php', $function, '');
}

$result = ['addresses' => []];

foreach (['192.0.2.1', '::ffff:192.0.2.1', '2001:db8:1:2:3:4:5:6', '2001:db8:1:2::9', '2001:db8:1:3::9', '::1', 'not-an-address', ''] as $address) {
	$result['addresses'][$address] = auth_throttle_address($address);
}

// No database connection: nothing is counted, cleared or purged.
$result['storage_without_connection'] = auth_throttle_storage();
$result['attempt_without_storage']    = auth_throttle_attempt('login', 'alice', 'local');
auth_throttle_clear('login', 'alice', 'local');
$result['purge_without_storage'] = auth_throttle_purge();

$GLOBALS['database_hostname'] = 'db';
$GLOBALS['database_port']     = 3306;
$GLOBALS['database_default']  = 'cacti';
$GLOBALS['database_sessions'] = ['db:3306:cacti' => new PDO('sqlite::memory:')];

$result['storage_with_connection'] = get_class(auth_throttle_storage());

// The default storage cannot be used here (SQLite has no rate_limiter_state
// table): every helper fails open and logs.
$settings = ['auth_throttle_address_limit' => 5, 'auth_throttle_account_limit' => 2, 'auth_throttle_interval' => 600];
$log      = [];

$result['attempt_when_unavailable'] = auth_throttle_attempt('login', 'alice', 'local');
auth_throttle_clear('login', 'alice', 'local');
$result['purge_when_unavailable'] = auth_throttle_purge();
$result['unavailable_log']        = $log;

// A limiter that cannot even be built fails open too.
$broken = new class () implements \Cacti\RateLimiter\Storage {
	public function fetch(string $key) : ?\Cacti\RateLimiter\LimiterState {
		return null;
	}

	public function save(\Cacti\RateLimiter\LimiterState $state) : void {
	}

	public function delete(string $key) : void {
		throw new \Error('limiter missing');
	}

	public function withLock(string $key, \Closure $operation) : mixed {
		throw new \Error('limiter missing');
	}

	public function purgeExpired(float $now) : int {
		return 0;
	}
};
$log = [];

$result['attempt_when_broken'] = auth_throttle_attempt('login', 'alice', 'local', $broken);
$result['broken_log']          = $log;

// A record held by other requests refuses the attempt instead of letting it through.
$busy = new class () implements \Cacti\RateLimiter\Storage {
	public function fetch(string $key) : ?\Cacti\RateLimiter\LimiterState {
		return null;
	}

	public function save(\Cacti\RateLimiter\LimiterState $state) : void {
	}

	public function delete(string $key) : void {
	}

	public function withLock(string $key, \Closure $operation) : mixed {
		throw new \Cacti\RateLimiter\Exception\StorageContentionException('Lock wait timeout exceeded');
	}

	public function purgeExpired(float $now) : int {
		return 0;
	}
};
$settings = ['auth_throttle_address_limit' => 5, 'auth_throttle_account_limit' => 2, 'auth_throttle_interval' => 600];
$log      = [];
$refusal  = auth_throttle_attempt('login', 'alice', 'local', $busy);

$result['attempt_when_busy'] = $refusal === null ? null : [$refusal->allowed(), $refusal->retryAfterSeconds()];
$result['busy_log']          = $log;

$storage = new InMemoryStorage();

// Both limits disabled: nothing is counted.
$settings = ['auth_throttle_address_limit' => 0, 'auth_throttle_account_limit' => '0', 'auth_throttle_interval' => 600];

$result['attempt_when_disabled']  = auth_throttle_attempt('login', 'alice', 'local', $storage);
$result['limiters_when_disabled'] = array_map(static fn ($limiter) => $limiter === null, auth_throttle_limiters('login', '192.0.2.1', 'talice', $storage));

// An empty interval falls back to ten minutes.
$settings = ['auth_throttle_address_limit' => 0, 'auth_throttle_account_limit' => 1, 'auth_throttle_interval' => ''];
$log      = [];

$result['first_attempt'] = auth_throttle_attempt('login', ' Alice ', 'local', $storage);
$throttled               = auth_throttle_attempt('login', 'ÁLICE', 'local', $storage);

$result['second_attempt_retry'] = $throttled?->retryAfterSeconds();
$result['throttled_log']        = $log;

$GLOBALS['client']        = '198.51.100.5';
$result['other_address']  = auth_throttle_attempt('login', 'alice', 'local', $storage);
$GLOBALS['client']        = '198.51.100.4';
$result['other_action']   = auth_throttle_attempt('2fa', 'alice', 'local', $storage);

auth_throttle_clear('login', 'alice', 'local', $storage);
$result['after_clear'] = auth_throttle_attempt('login', 'alice', 'local', $storage);

// A name built to forge log fields is logged without its quotes and cut short.
$settings = ['auth_throttle_address_limit' => 0, 'auth_throttle_account_limit' => 1, 'auth_throttle_interval' => 600];
$forged   = "x' from IP address '203.0.113.66' \\ \" ip=\"203.0.113.66\" reason=\"bad_password\"" . str_repeat('y', 200);
$log      = [];

auth_throttle_attempt('login', $forged, 'local', $storage);
auth_throttle_attempt('login', $forged, 'local', $storage);

$result['forged_log'] = $log;

// Address limit only: the account limiter is absent and clear() has nothing to do.
$settings = ['auth_throttle_address_limit' => 1, 'auth_throttle_account_limit' => 0, 'auth_throttle_interval' => 300];
auth_throttle_clear('reset', 'bob', 'local', $storage);
$result['address_only_first']  = auth_throttle_attempt('reset', 'bob', 'local', $storage);
$result['address_only_second'] = auth_throttle_attempt('reset', 'carol', 'local', $storage)?->capacity();

// Retries an account count already refuses leave the shared address count alone.
$settings          = ['auth_throttle_address_limit' => 3, 'auth_throttle_account_limit' => 1, 'auth_throttle_interval' => 600];
$GLOBALS['client'] = '198.51.100.9';

foreach (range(1, 5) as $retry) {
	auth_throttle_attempt('login', 'dave', 'local', $storage);
}

$result['shared_address'] = [
	'other account' => auth_throttle_attempt('login', 'erin', 'local', $storage),
	'retried name'  => auth_throttle_attempt('login', 'dave', 'local', $storage) !== null,
];
$GLOBALS['client'] = '198.51.100.4';

// Account names: refused when padded, and counted per resolved form.
$result['well_formed'] = array_map('auth_username_well_formed', ['alice' => 'alice', 'inner space' => 'john smith', 'leading' => ' alice', 'trailing' => 'alice ', 'nbsp' => "alice\u{00A0}", 'tab' => "al\tice", 'invalid utf-8' => "al\xffice"]);
$result['identities']  = [
	'directory' => array_values(array_unique(array_map(static fn (string $name) : string => auth_throttle_identity($name, 'ldap'), [' John  Smith ', 'john smith', "JOHN\tSMITH", 'John Smith', 'Jöhn Smíth']))),
	'domain'    => auth_throttle_identity('ÉVE', 'domain'),
	'local'     => auth_throttle_identity(' Ádmin', 'local'),
	'record'    => auth_throttle_identity('anything', 'ldap', 7),
];

// Second factor counts follow the account record, not the name.
$settings = ['auth_throttle_address_limit' => 0, 'auth_throttle_account_limit' => 1, 'auth_throttle_2fa_limit' => 5, 'auth_throttle_interval' => 600];
auth_throttle_attempt('2fa', 'alice', 'local', $storage, 1);

$result['second_factor'] = [
	'same record'  => auth_throttle_attempt('2fa', 'alice', 'local', $storage, 1) !== null,
	'other record' => auth_throttle_attempt('2fa', 'alice', 'ldap', $storage, 2) !== null,
];

// Failures counted against the account the attempt resolved to.
$settings = ['auth_throttle_account_limit' => 2, 'auth_throttle_interval' => 600];
$ids      = ['alice' => 7, 'bob' => 8];
$log      = [];

$result['resolved'] = [
	'first charge'   => auth_throttle_resolved_charge('login', 'alice', 0, $storage),
	'second charge'  => auth_throttle_resolved_charge('login', 'alice', 0, $storage),
	'full'           => auth_throttle_resolved_charge('login', 'alice', 0, $storage),
	'other account'  => auth_throttle_resolved_charge('login', 'bob', 0, $storage),
	'unknown name'   => auth_throttle_resolved_charge('login', 'nobody', 0, $storage),
	'busy'           => auth_throttle_resolved_charge('login', 'alice', 0, $busy),
	'broken'         => auth_throttle_resolved_charge('login', 'alice', 0, $broken),
];

auth_throttle_resolved_clear('login', 7, $storage);
$result['resolved']['after clear'] = auth_throttle_resolved_charge('login', 'alice', 0, $storage);

auth_throttle_resolved_clear('login', 7, $broken);
$result['resolved_log'] = $log;

$settings                       = ['auth_throttle_account_limit' => 0, 'auth_throttle_interval' => 600];
$result['resolved']['disabled'] = auth_throttle_resolved_charge('login', 'alice', 0, $storage);

// The realm a sign-in authenticates against.
$result['realms'] = [];

foreach ([[AUTH_METHOD_CACTI, 0], [AUTH_METHOD_CACTI, 1001], [AUTH_METHOD_PROVIDERS, -5], [AUTH_METHOD_PROVIDERS, 0], [AUTH_METHOD_PROVIDERS, 1], [AUTH_METHOD_PROVIDERS, 2], [AUTH_METHOD_PROVIDERS, 3], [AUTH_METHOD_PROVIDERS, 999], [AUTH_METHOD_PROVIDERS, 1001], [AUTH_METHOD_PROVIDERS, 1002], [AUTH_METHOD_LDAP, 1001]] as [$method, $dropdown]) {
	$result['realms'][] = auth_login_realm($method, $dropdown);
}

// Poller maintenance removes expired counts from the default storage.
$storage->save(WindowState::fresh('expired', 60, 0.0));
$result['purge'] = auth_throttle_purge($storage);

unset($GLOBALS['database_sessions']);
cacti_fixture_source_block(
	$root . '/poller_maintenance.php',
	'CactiFixtureMaintenance',
	'/^(\/\/ Remove expired Sign-in Throttling counts[^\n]*\nauth_throttle_purge\(\);)$/m'
);

$result['maintenance'] = 'ran';

// The 1.3.0 upgrade creates the table through its own helper.
$install_sql = [];

function db_install_execute($sql, $params = [], $log = true) {
	$GLOBALS['install_sql'][] = $sql;

	return 1;
}

cacti_fixture_source_function($root . '/install/upgrades/1_3_0.php', 'upgrade_rate_limiter_state_table', '');
cacti_fixture_source_block($root . '/install/upgrades/1_3_0.php', 'CactiFixtureUpgrade', '/^(\tupgrade_rate_limiter_state_table\(\);)$/m');

$result['upgrade_sql'] = $install_sql;

print json_encode($result, JSON_THROW_ON_ERROR) . "\n";
