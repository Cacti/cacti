<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/**
 * A rejected LDAP search account, or an unreachable or misconfigured LDAP
 * directory, is a configuration error: it is logged as critical and the
 * primary administrator is emailed at most once an hour.
 */

function ldap_search_account_alert_prelude() : string {
	return <<<'PHP'
<?php
$calls = json_decode($argv[1], true);

$GLOBALS['settings'] = ['ldap_search_account_alert' => $calls['last_alert']];
$GLOBALS['emails']   = [];
$GLOBALS['logs']     = [];
$GLOBALS['notification_enabled'] = $calls['enabled'] ?? true;
$GLOBALS['debounce_calls'] = [];
$GLOBALS['debounce_last'] = [
	'ldap_search_account'  => (int) $calls['last_alert'],
	'ldap_directory_error' => (int) $calls['last_alert'],
];

function __(...$args) {
	return vsprintf((string) $args[0], array_slice($args, 1));
}

function html_escape($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function cacti_log($message, ...$args) {
	$GLOBALS['logs'][] = $message;
}

function read_config_option($name, $force = false) {
	return $GLOBALS['settings'][$name] ?? '';
}

function set_config_option($name, $value, ...$args) {
	$GLOBALS['settings'][$name] = $value;
}

function admin_email($subject, $message) {
	$GLOBALS['emails'][] = [$subject, $message];

	return true;
}

// Admin Notifications: one send per interval for each id, unless disabled
function debounce_run_notification($id, $frequency = 7200) {
	$GLOBALS['debounce_calls'][] = [$id, $frequency];

	if (!($GLOBALS['notification_enabled'] ?? true)) {
		return false;
	}

	$last = (int) ($GLOBALS['debounce_last'][$id] ?? 0);

	if ($last > 0 && time() - $last <= $frequency) {
		return false;
	}

	$GLOBALS['debounce_last'][$id] = time();

	return true;
}

PHP;
}

function ldap_search_account_alert_exec(string $harness, array $calls) : array {
	$file = tempnam(sys_get_temp_dir(), 'cacti_ldap_alert_');
	file_put_contents($file, $harness);
	$output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg(json_encode($calls)) . ' 2>&1');
	unlink($file);

	$result = json_decode((string) $output, true);

	if (!is_array($result)) {
		throw new RuntimeException('harness failed: ' . $output);
	}

	return $result;
}

function ldap_search_account_alert_run(array $calls) : array {
	$src   = file_get_contents(dirname(__DIR__, 4) . '/lib/auth.php');
	$start = strpos($src, 'function auth_ldap_search_account_failed(');
	$end   = strpos($src, 'function ldap_login_process(');

	if ($start === false || $end === false) {
		throw new RuntimeException('LDAP search account helpers not found');
	}

	$harness  = ldap_search_account_alert_prelude();
	$harness .= substr($src, $start, $end - $start) . "\n";
	$harness .= <<<'PHP'
$messages = [];

for ($i = 0; $i < $calls['attempts']; $i++) {
	if (($calls['kind'] ?? 'account') == 'directory') {
		$messages[] = auth_ldap_directory_error('Domain 1', 'Unable to Connect to Server (<ldap>)');
	} else {
		$messages[] = auth_ldap_search_account_rejected('Domain 1', 'Invalid <credentials>');
	}
}

$directory = [];

foreach (array_merge(range(0, 18), [99]) as $code) {
	$directory[$code] = auth_ldap_directory_failed(['error_num' => (string) $code]);
}

print json_encode([
	'messages' => $messages,
	'emails'   => $GLOBALS['emails'],
	'logs'     => $GLOBALS['logs'],
	'debounce' => $GLOBALS['debounce_calls'],
	'failed'   => [
		auth_ldap_search_account_failed(['error_num' => '1']),
		auth_ldap_search_account_failed(['error_num' => 16]),
		auth_ldap_search_account_failed(['error_num' => '14']),
		auth_ldap_search_account_failed(['error_num' => '9']),
		auth_ldap_search_account_failed(false),
	],
	'directory'       => $directory,
	'directory_false' => auth_ldap_directory_failed(false),
	'directory_other' => [auth_ldap_directory_failed(null), auth_ldap_directory_failed([])],
]);
PHP;

	return ldap_search_account_alert_exec($harness, $calls);
}

/**
 * Runs the shipped ldap_login_process() several times against a DN search
 * that always returns one error_num, with the real alert helpers and a
 * lockout that counts failed attempts on a fake account.
 */
function ldap_search_account_login_run(array $calls) : array {
	$src   = file_get_contents(dirname(__DIR__, 4) . '/lib/auth.php');
	$start = strpos($src, 'function auth_ldap_search_account_failed(');
	$end   = strpos($src, "\nfunction ", strpos($src, 'function ldap_login_process('));

	if ($start === false || $end === false) {
		throw new RuntimeException('ldap_login_process() not found');
	}

	$harness  = ldap_search_account_alert_prelude();
	$harness .= <<<'PHP'
$GLOBALS['account'] = ['failed_attempts' => 0, 'locked' => ''];
$error     = false;
$error_msg = '';

function get_nfilter_request_var($name, $default = '') {
	return $name == 'login_password' ? 'secret' : $default;
}

function auth_checkclear_lockout($username, $realm) {
}

function auth_process_lockout_check($username, $realm) {
	return $GLOBALS['account']['locked'] == 'on';
}

function auth_process_lockout($username, $realm) {
	$GLOBALS['account']['failed_attempts']++;

	if ($GLOBALS['account']['failed_attempts'] >= 3) {
		$GLOBALS['account']['locked'] = 'on';
	}
}

function cacti_ldap_search_dn($username) {
	return ['error_num' => $GLOBALS['calls']['error_num'], 'error_text' => 'Directory said no', 'dn' => ''];
}

function cacti_ldap_auth(...$args) {
	throw new RuntimeException('the user was authenticated after a failed DN search');
}

function db_fetch_row_prepared(...$args) {
	return [];
}

PHP;
	$harness .= substr($src, $start, $end - $start) . "\n";
	$harness .= <<<'PHP'
$messages = [];

for ($i = 0; $i < $calls['attempts']; $i++) {
	$error     = false;
	$error_msg = '';

	ldap_login_process('alice');

	$messages[] = [$error, $error_msg];
}

print json_encode([
	'messages' => $messages,
	'emails'   => $GLOBALS['emails'],
	'logs'     => $GLOBALS['logs'],
	'debounce' => $GLOBALS['debounce_calls'],
	'account'  => $GLOBALS['account'],
]);
PHP;

	return ldap_search_account_alert_exec($harness, $calls);
}

test('only a rejected or missing search account is treated as a configuration error', function () {
	$result = ldap_search_account_alert_run(['attempts' => 0, 'last_alert' => '']);

	expect($result['failed'])->toBe([true, true, false, false, false]);
});

test('repeated search account failures log each attempt but email the administrator once an hour', function () {
	$result = ldap_search_account_alert_run(['attempts' => 3, 'last_alert' => '']);

	expect($result['logs'])->toHaveCount(3)
		->and($result['logs'][0])->toStartWith('CRITICAL: The LDAP search account for Domain 1')
		->and($result['emails'])->toHaveCount(1)
		->and($result['emails'][0][1])->toContain('Invalid &lt;credentials&gt;')
		->and($result['debounce'][0])->toBe(['ldap_search_account', 3600])
		->and($result['messages'][0])->toContain('Please contact support.');
});

test('an alert older than an hour is sent again, a recent one is not', function () {
	$stale  = ldap_search_account_alert_run(['attempts' => 1, 'last_alert' => (string) (time() - 3700)]);
	$recent = ldap_search_account_alert_run(['attempts' => 1, 'last_alert' => (string) (time() - 60)]);

	expect($stale['emails'])->toHaveCount(1)
		->and($recent['emails'])->toHaveCount(0)
		->and($recent['logs'])->toHaveCount(1);
});

test('a disabled Admin Notification is logged but not emailed', function () {
	$result = ldap_search_account_alert_run(['attempts' => 1, 'last_alert' => '', 'enabled' => false]);

	expect($result['emails'])->toHaveCount(0)
		->and($result['logs'])->toHaveCount(1);
});
test('the directory classifier matches every configuration or server error and no per-username outcome', function () {
	$result = ldap_search_account_alert_run(['attempts' => 0, 'last_alert' => '']);

	$expected = [];

	foreach (array_merge(range(0, 18), [99]) as $code) {
		$expected[$code] = in_array($code, [3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 18, 99], true);
	}

	expect($result['directory'])->toBe($expected)
		->and($result['directory_false'])->toBeTrue()
		->and($result['directory_other'])->toBe([false, false]);
});

test('repeated directory errors log each attempt but email the administrator once an hour', function () {
	$result = ldap_search_account_alert_run(['attempts' => 3, 'last_alert' => '', 'kind' => 'directory']);

	expect($result['logs'])->toHaveCount(3)
		->and($result['logs'][0])->toStartWith('CRITICAL: The LDAP directory for Domain 1 is unreachable or misconfigured')
		->and($result['emails'])->toHaveCount(1)
		->and($result['emails'][0][0])->toBe('Cacti LDAP Directory Error')
		->and($result['emails'][0][1])->toContain('Unable to Connect to Server (&lt;ldap&gt;)')
		->and($result['debounce'][0])->toBe(['ldap_directory_error', 3600])
		->and($result['messages'][0])->toBe('Access Denied!  Login is unavailable because of a directory configuration error.  Please contact support.');
});

test('each directory error notifies at most once an hour and never counts toward lockout', function () {
	foreach ([3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 18, 99] as $code) {
		$result = ldap_search_account_login_run(['attempts' => 4, 'last_alert' => '', 'error_num' => (string) $code]);

		expect($result['emails'])->toHaveCount(1)
			->and($result['emails'][0][0])->toBe('Cacti LDAP Directory Error')
			->and(array_unique(array_column($result['debounce'], 0)))->toBe(['ldap_directory_error'])
			->and($result['account'])->toBe(['failed_attempts' => 0, 'locked' => ''])
			->and($result['messages'][3])->toBe([true, 'Access Denied!  Login is unavailable because of a directory configuration error.  Please contact support.'])
			->and(implode("\n", $result['logs']))->toContain('CRITICAL: The LDAP directory for LDAP Authentication');
	}
});

test('a per-username DN search outcome is an ordinary failed login without a notification', function () {
	foreach ([2, 13, 14, 15] as $code) {
		$result = ldap_search_account_login_run(['attempts' => 4, 'last_alert' => '', 'error_num' => (string) $code]);

		expect($result['emails'])->toBe([])
			->and($result['debounce'])->toBe([])
			->and($result['account'])->toBe(['failed_attempts' => 0, 'locked' => ''])
			->and($result['messages'][3])->toBe([true, 'Access Denied!  Login Failed.']);
	}
});

test('a rejected or missing search account still uses its own notification at login', function () {
	foreach ([1, 16] as $code) {
		$result = ldap_search_account_login_run(['attempts' => 4, 'last_alert' => '', 'error_num' => (string) $code]);

		expect($result['emails'])->toHaveCount(1)
			->and($result['emails'][0][0])->toBe('Cacti LDAP Search Account Error')
			->and(array_unique(array_column($result['debounce'], 0)))->toBe(['ldap_search_account'])
			->and($result['account'])->toBe(['failed_attempts' => 0, 'locked' => '']);
	}
});