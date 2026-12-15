<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/**
 * A rejected LDAP search account is a configuration error: it is logged as
 * critical and the primary administrator is emailed at most once an hour.
 */

function ldap_search_account_alert_run(array $calls) : array {
	$src   = file_get_contents(dirname(__DIR__, 4) . '/lib/auth.php');
	$start = strpos($src, 'function auth_ldap_search_account_failed(');
	$end   = strpos($src, 'function login_providers_login_process(');

	if ($start === false || $end === false) {
		throw new RuntimeException('LDAP search account helpers not found');
	}

	$harness = <<<'PHP'
<?php
$calls = json_decode($argv[1], true);

$GLOBALS['settings'] = ['ldap_search_account_alert' => $calls['last_alert']];
$GLOBALS['emails']   = [];
$GLOBALS['logs']     = [];
$GLOBALS['notification_enabled'] = $calls['enabled'] ?? true;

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

function debounce_run_notification($id, $frequency = 7200) {
	return $GLOBALS['notification_enabled'] ?? true;
}

PHP;

	$harness .= substr($src, $start, $end - $start) . "\n";
	$harness .= <<<'PHP'
$messages = [];

for ($i = 0; $i < $calls['attempts']; $i++) {
	$messages[] = auth_ldap_search_account_rejected('Domain 1', 'Invalid <credentials>');
}

print json_encode([
	'messages' => $messages,
	'emails'   => $GLOBALS['emails'],
	'logs'     => $GLOBALS['logs'],
	'failed'   => [
		auth_ldap_search_account_failed(['error_num' => '1']),
		auth_ldap_search_account_failed(['error_num' => 16]),
		auth_ldap_search_account_failed(['error_num' => '14']),
		auth_ldap_search_account_failed(['error_num' => '9']),
		auth_ldap_search_account_failed(false),
	],
]);
PHP;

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