<?php
declare(strict_types = 1);
// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Tests\MailerRuntime {
	// Curl constants cannot be removed from a running PHP process.
	function defined(string $constant): bool {
		return $constant !== 'CURLOPT_XOAUTH2_BEARER' && \defined($constant);
	}
}

namespace {
	use Cacti\Tests\MailerRuntime\Capabilities;
	use GuzzleHttp\Client;
	use GuzzleHttp\Handler\MockHandler;
	use GuzzleHttp\HandlerStack;
	use GuzzleHttp\Psr7\Response;
	use League\OAuth2\Client\Provider\GenericProvider;

	if (PHP_SAPI !== 'cli') {
		exit(1);
	}

	// Composer's PHP 8.4 polyfill checks libcurl while loading on PHP 8.3.
	// Keep curl_init unavailable until the missing-extension assertion below.
	if (($argv[1] ?? '') === 'capabilities') {
		function curl_version(): array {
			return $GLOBALS['capabilities'] ?? ['version_number' => 0];
		}
	}

	$tests = dirname(__DIR__, 2);
	require_once $tests . '/Helpers/RequestCoverage.php';
	require_once $tests . '/bootstrap-unit.php';
	require_once $tests . '/Helpers/FakeMySQLPDO.php';

	$database_sessions["$database_hostname:$database_port:$database_default"] = $db = new FakeMySQLPDO();
	$db->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$mail_methods        = ['PHP Mail', 'Sendmail', 'SMTP', 'OAuth2'];
	$config[OPTIONS_CLI] = [
		'log_verbosity'          => POLLER_VERBOSITY_NONE,
		'settings_how'           => '2',
		'settings_from_email'    => 'sender@example.org',
		'settings_from_name'     => 'Ops',
		'settings_smtp_secure'   => 'tls',
		'settings_smtp_host'     => '::1',
		'settings_smtp_port'     => '2525',
		'settings_smtp_timeout'  => '2',
		'settings_smtp_username' => '',
	];
	$config['smtp_transport'] = 'curl';

	function check_mail_error(string $expected): void {
		$error = send_mail('test@example.org', subject: 'Test', body: 'Delivery');

		if (!str_contains($error, $expected)) {
			throw new RuntimeException('Expected SMTP diagnostic containing ' . $expected);
		}
	}

	// Replace only the selected PHP extension operations in an isolated CLI process.
	if (($argv[1] ?? '') === 'capabilities') {
		check_mail_error('unavailable in cli');

		function curl_init(?string $url = null): false {
			if ($url !== 'smtp://[::1]:2525') {
				throw new RuntimeException('Unexpected IPv6 endpoint.');
			}

			return false;
		}

		$capabilities = ['features' => 0, 'protocols' => []];
		check_mail_error('does not support smtp');
		$config[OPTIONS_CLI]['settings_smtp_secure'] = 'ssl';
		check_mail_error('does not support smtps');

		$capabilities['protocols'] = ['smtp', 'smtps'];
		check_mail_error('does not support TLS');
		$capabilities['features']                    = CURL_VERSION_SSL;
		$config[OPTIONS_CLI]['settings_smtp_secure'] = 'tls';
		check_mail_error('Unable to initialize SMTP with cURL');

		// Run the same check with an older cURL build's constant table.
		require_once $tests . '/Helpers/SourceSlice.php';
		cacti_fixture_source_method(CACTI_PATH_LIBRARY . '/CactiCurlSmtpTransport.php', 'check', 'Cacti\Tests\MailerRuntime', 'Capabilities');

		if (Capabilities::check('tls', false) !== '' || !str_contains(Capabilities::check('tls', true), 'does not support SMTP OAuth2')) {
			throw new RuntimeException('An unavailable OAuth2 option must block OAuth2 alone.');
		}

		return;
	}

	if (($argv[1] ?? '') === 'options') {
		function curl_setopt_array(CurlHandle $handle, array $options): false {
			return false;
		}

		check_mail_error('Unable to configure SMTP with cURL');

		return;
	}

	foreach (['capabilities' => 'curl_init,curl_version', 'options' => 'curl_setopt_array'] as $scenario => $functions) {
		$command = [PHP_BINARY, '-d', 'disable_functions=' . $functions];

		if (getenv('CACTI_PR_XDEBUG_EXTENSION')) {
			$command[] = '-d';
			$command[] = 'zend_extension=' . getenv('CACTI_PR_XDEBUG_EXTENSION');
		}

		$process = proc_open([...$command, __FILE__, $scenario], [], $pipes);

		if (!is_resource($process) || proc_close($process) !== 0) {
			throw new RuntimeException('SMTP runtime probe failed for ' . $scenario);
		}
	}

	if (!mailer_build_esmtp_transport('127.0.0.1', 465, 'ssl')->getStream()->isTLS()) {
		throw new RuntimeException('Implicit TLS must be active on connection.');
	}

	// Keep the League refresh grant and replace its HTTP client with local responses.
	final class MailerAzureProvider extends GenericProvider {
		public static bool $refuse = true;

		public function __construct(array $options) {
			if (($options['tenantId'] ?? '') !== 'example' || ($options['clientId'] ?? '') !== 'client') {
				throw new RuntimeException('Missing Azure provider configuration.');
			}

			$payload  = self::$refuse ? ['error' => 'test refused'] : ['access_token' => bin2hex(random_bytes(16)), 'expires_in' => 300];
			$response = new Response(self::$refuse ? 400 : 200, ['Content-Type' => 'application/json'], json_encode($payload, JSON_THROW_ON_ERROR));
			$client   = new Client(['handler' => HandlerStack::create(new MockHandler([$response]))]);
			parent::__construct($options + [
				'urlAuthorize'            => 'https://example.invalid',
				'urlAccessToken'          => 'https://example.invalid/token',
				'urlResourceOwnerDetails' => 'https://example.invalid/account',
			], ['httpClient' => $client]);
		}
	}

	if (!class_alias(MailerAzureProvider::class, IpwSystems\OAuth2\Client\Provider\EntraID::class)) {
		throw new RuntimeException('The local OAuth provider was not installed.');
	}

	$config[OPTIONS_CLI]['settings_how'] = '3';
	$config[OPTIONS_CLI] += [
		'settings_oauth2_provider'      => 'azure',
		'settings_oauth2_client_id'     => 'client',
		'settings_oauth2_client_secret' => bin2hex(random_bytes(16)),
		'settings_oauth2_tenant_id'     => 'example',
		'settings_oauth2_from_email'    => 'sender@example.org',
		'settings_oauth2_refresh_token' => bin2hex(random_bytes(16)),
		'settings_oauth2_secure'        => 'none',
		'settings_oauth2_host'          => '127.0.0.1',
	];

	foreach (['symfony', 'curl'] as $backend) {
		$config['smtp_transport']    = $backend;
		MailerAzureProvider::$refuse = true;
		check_mail_error('OAuth2 token refresh failed');

		MailerAzureProvider::$refuse = false;
		$sink                        = proc_open([PHP_BINARY, __DIR__ . '/MailerSmtpSink.php', 'accept'], [1 => ['pipe', 'w']], $pipes);

		if (!is_resource($sink)) {
			throw new RuntimeException('Unable to start the loopback relay.');
		}

		try {
			stream_set_timeout($pipes[1], 8);
			$port = (int) fgets($pipes[1]);

			if ($port < 1) {
				throw new RuntimeException('Unable to open the loopback relay.');
			}

			$config[OPTIONS_CLI]['settings_oauth2_port'] = (string) $port;

			if (send_mail('test@example.org', subject: 'Test', body: 'Delivery') !== '') {
				throw new RuntimeException('Local submission failed after token refresh.');
			}

			$capture = json_decode(stream_get_contents($pipes[1]), true, flags: JSON_THROW_ON_ERROR);
		} finally {
			fclose($pipes[1]);
			$status = proc_close($sink);
		}

		if ($status !== 0 || $capture['auth'] !== 'XOAUTH2' || $capture['recipients'] !== ['test@example.org'] || count($capture['messages']) !== 1) {
			throw new RuntimeException('Expected exactly one XOAUTH2 submission.');
		}
	}

	print "SMTP capability, option, implicit TLS and local OAuth2 delivery checks passed.\n";
}
