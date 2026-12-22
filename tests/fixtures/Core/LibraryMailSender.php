<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// CactiMailer calls these functions in the global namespace. Only load
// the mailer slice here, keeping the other fixture doubles isolated.
use function Cacti\Test\LibraryUpdates\check;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

foreach (['Mailer' => \Symfony\Component\Mailer\Mailer::class, 'Email' => \Symfony\Component\Mime\Email::class,
	'Address'         => \Symfony\Component\Mime\Address::class, 'Transport' => \Symfony\Component\Mailer\Transport::class] as $short => $class) {
	class_alias($class, $short);
}

foreach (['mailer', 'mailer_normalize_secure_mode'] as $function) {
	cacti_fixture_source_function(CACTI_PATH_LIBRARY . '/functions.php', $function, '');
}

function read_config_option(string $name) : mixed {
	return ($GLOBALS['options'] ?? ['settings_how' => 0, 'settings_smtp_timeout' => 5])[$name] ?? null;
}

function __(string $format, mixed ...$args) : string {
	return sprintf($format, ...$args);
}

function parse_email_details(mixed $addresses, int $one = 0) : array {
	return ['name' => '', 'email' => 'monitor@example.test'];
}

class SenderChecked extends \RuntimeException {
}

function add_email_details(array $from, bool &$result, callable $add) : string {
	check($from === [['name' => '', 'email' => 'monitor@example.test']], 'Missing sender name did not become an empty string');
	check($add($from[0]['email'], $from[0]['name']), 'Symfony rejected a sender without a display name');

	throw new SenderChecked();
}

try {
	mailer('monitor@example.test', []);

	throw new \RuntimeException('Sender was not checked');
} catch (SenderChecked) {
}

// An Entra ID mail transport builds its provider with the tenant as a string.
// The refresh request is sent to a closed local proxy, so the test stays offline
// and ends in the refresh-failure message.
$GLOBALS['options'] = ['settings_how' => 3, 'settings_smtp_timeout' => 5, 'settings_oauth2_refresh_token' => 'refresh',
	'settings_oauth2_provider'           => 'azure', 'settings_oauth2_client_id' => 'id', 'settings_oauth2_client_secret' => 'secret', 'settings_oauth2_tenant_id' => 'tenant'];
require_once CACTI_PATH_LIBRARY . '/CactiOAuth.php';
putenv('HTTPS_PROXY=http://127.0.0.1:9');
check(str_starts_with((string) mailer('monitor@example.test', []), 'OAuth2 token refresh failed'), 'Entra ID refresh failure was not reported');
unset($GLOBALS['options']);
