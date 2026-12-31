<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 */

use Symfony\Component\Notifier\Exception\LogicException;
use Symfony\Component\Notifier\Exception\RuntimeException;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Notifier;
use Symfony\Component\Notifier\Recipient\NoRecipient;

require_once dirname(__DIR__, 3) . '/lib/api_notification.php';

/**
 * Sets the two webhook administrator settings for one test.
 */
function webhook_test_settings(bool $allowHttp = false, bool $privateNetwork = false) : void {
	$GLOBALS['config'][OPTIONS_CLI]['notification_webhook_allow_http']      = $allowHttp ? 'on' : '';
	$GLOBALS['config'][OPTIONS_CLI]['notification_webhook_private_network'] = $privateNetwork ? 'on' : '';
}

/**
 * A sender that records each request and answers with $status and $body.
 *
 * @param list<array{url: string, options: array<string, mixed>}> $requests
 */
function webhook_recording_sender(array &$requests, int $status = 202, string $body = '') : Closure {
	return function (string $url, array $options) use (&$requests, $status, $body) : array {
		$requests[] = ['url' => $url, 'options' => $options];

		return ['success' => $status >= 200 && $status < 300, 'status' => $status, 'body' => $body, 'error' => $status >= 300 ? 'HTTP ' . $status : ''];
	};
}

beforeEach(function () : void {
	webhook_test_settings();
});

afterEach(function () : void {
	unset($GLOBALS['config'][OPTIONS_CLI]['notification_webhook_allow_http'], $GLOBALS['config'][OPTIONS_CLI]['notification_webhook_private_network']);
});

test('api_notification_channels registers the built-in webhook channel', function () : void {
	$channels = api_notification_channels();

	expect($channels)->toHaveKey('webhook')
		->and($channels['webhook'])->toBeInstanceOf(CactiWebhookChannel::class)
		->and($channels['webhook']->supports(new Notification('Test'), new NoRecipient()))->toBeTrue();
});

test('each send posts once to the webhook while email reaches every recipient', function () : void {
	$posts    = [];
	$emails   = [];
	$notifier = new Notifier([
		'webhook' => new CactiWebhookChannel(webhook_recording_sender($posts)),
		'email'   => new CactiEmailChannel(function ($from, array $to) use (&$emails) : string {
			$emails[] = $to[0]['email'];

			return '';
		}),
	]);

	$recipients = [new CactiRecipient('one@example.org'), new CactiRecipient('two@example.org')];
	$url        = 'https://hooks.example.org/cacti';
	$options    = ['webhook' => ['url' => $url]];

	expect(api_notification_send('Alert', 'Body', $recipients, ['email', 'webhook'], $options, $notifier))->toBeTrue()
		->and(array_column($posts, 'url'))->toBe([$url])
		->and($emails)->toBe(['one@example.org', 'two@example.org'])
		->and(api_notification_send('Alert', 'Body', $recipients, ['webhook'], $options, $notifier))->toBeTrue()
		->and(array_column($posts, 'url'))->toBe([$url, $url])
		->and($emails)->toBe(['one@example.org', 'two@example.org']);
});

test('a failing webhook does not stop email delivery and the result reports the failure', function () : void {
	$posts    = [];
	$emails   = [];
	$notifier = new Notifier([
		'webhook' => new CactiWebhookChannel(webhook_recording_sender($posts, 503)),
		'email'   => new CactiEmailChannel(function ($from, array $to) use (&$emails) : string {
			$emails[] = $to[0]['email'];

			return '';
		}),
	]);

	$recipients = [new CactiRecipient('one@example.org'), new CactiRecipient('two@example.org')];
	$options    = ['webhook' => ['url' => 'https://hooks.example.org/cacti']];

	$result = api_notification_send('Alert', 'Body', $recipients, ['webhook', 'email'], $options, $notifier, $delivered);

	expect($result)->toBeFalse()
		->and($delivered)->toBe(['webhook' => ['delivered' => false], 'email' => ['delivered' => true]])
		->and($posts)->toHaveCount(1)
		->and($emails)->toBe(['one@example.org', 'two@example.org']);
});

test('an unknown channel fails on its own while the other channels deliver', function () : void {
	$emails   = [];
	$notifier = new Notifier([
		'email' => new CactiEmailChannel(function ($from, array $to) use (&$emails) : string {
			$emails[] = $to[0]['email'];

			return '';
		}),
	]);

	$result = api_notification_send('Alert', 'Body', new CactiRecipient('ops@example.org'), ['missing', 'email'], [], $notifier, $delivered);

	expect($result)->toBeFalse()
		->and($delivered)->toBe(['missing' => ['delivered' => false], 'email' => ['delivered' => true]])
		->and($emails)->toBe(['ops@example.org']);
});

test('the webhook channel formats generic JSON payloads and signs with HMAC-SHA256', function () : void {
	$requests = [];
	$channel  = new CactiWebhookChannel(webhook_recording_sender($requests));

	$notification = new CactiNotification('Device Down', 'Router core1 stopped responding', ['webhook'], [
		'importance' => Notification::IMPORTANCE_URGENT,
		'webhook'    => [
			'url'      => 'https://hooks.example.org/cacti',
			'event'    => 'device.down',
			'secret'   => 'top-secret',
			'timeout'  => 8,
			'metadata' => ['host_id' => 42],
		],
	]);

	$channel->notify($notification, new NoRecipient());

	$request = $requests[0];
	$decoded = json_decode($request['options']['body'], true, 512, JSON_THROW_ON_ERROR);
	$sig     = 'X-Cacti-Signature-256: sha256=' . hash_hmac('sha256', $request['options']['body'], 'top-secret');

	expect($request['url'])->toBe('https://hooks.example.org/cacti')
		->and($request['options']['timeout'])->toBe(8)
		->and($request['options'])->not->toHaveKey('private_network_origins')
		->and($request['options']['headers'])->toContain('Content-Type: application/json')
		->and($request['options']['headers'])->toContain($sig)
		->and($decoded['event'])->toBe('device.down')
		->and($decoded['subject'])->toBe('Device Down')
		->and($decoded['content'])->toBe('Router core1 stopped responding')
		->and($decoded['importance'])->toBe(Notification::IMPORTANCE_URGENT)
		->and($decoded['metadata'])->toBe(['host_id' => 42]);
});

test('the webhook channel formats slack and pagerduty payloads', function () : void {
	$requests = [];
	$channel  = new CactiWebhookChannel(webhook_recording_sender($requests, 200));

	$slack = new CactiNotification('Poller Overrun', 'Poller 1 exceeded 300s', ['webhook'], [
		'importance' => Notification::IMPORTANCE_HIGH,
		'webhook'    => [
			'url'    => 'https://hooks.example.org/slack',
			'format' => 'slack',
		],
	]);
	$channel->notify($slack, new NoRecipient());

	$pd = new CactiNotification('Threshold Breach', 'CPU > 95%', ['webhook'], [
		'importance' => Notification::IMPORTANCE_LOW,
		'webhook'    => [
			'url'         => 'https://events.example.org/v2/enqueue',
			'format'      => 'pagerduty',
			'routing_key' => 'pd-routing-key',
			'source'      => 'cacti-prod',
			'metadata'    => ['thold_id' => 7],
		],
	]);
	$channel->notify($pd, new NoRecipient());

	$deliveries = array_map(fn (array $r) : array => json_decode($r['options']['body'], true, 512, JSON_THROW_ON_ERROR), $requests);

	expect($deliveries[0]['text'])->toBe('[HIGH] Poller Overrun')
		->and($deliveries[0]['blocks'][0]['text']['text'])->toContain('*Poller Overrun*')
		->and($deliveries[1]['routing_key'])->toBe('pd-routing-key')
		->and($deliveries[1]['event_action'])->toBe('trigger')
		->and($deliveries[1]['payload']['severity'])->toBe('info')
		->and($deliveries[1]['payload']['source'])->toBe('cacti-prod')
		->and($deliveries[1]['payload']['custom_details'])->toBe(['content' => 'CPU > 95%', 'thold_id' => 7]);
});

test('text that is not valid UTF-8 is still delivered', function (array $options) : void {
	$requests = [];
	$channel  = new CactiWebhookChannel(webhook_recording_sender($requests));

	// A device can report its description in Latin-1.
	$channel->notify(
		new CactiNotification("Caf\xe9 switch", "sysDescr caf\xe9 <1>", ['webhook'], ['webhook' => ['url' => 'https://hooks.example/x', 'secret' => 'key'] + $options]),
		new NoRecipient()
	);

	expect($requests)->toHaveCount(1);

	$body = $requests[0]['options']['body'];

	expect(json_decode($body, true, 512, JSON_THROW_ON_ERROR))->toBeArray()
		->and($body)->toMatch('/Caf(\\\\ufffd|\?) switch/')
		->and($body)->toContain('sysDescr caf\ufffd')
		->and($requests[0]['options']['headers'])->toContain('X-Cacti-Signature-256: sha256=' . hash_hmac('sha256', $body, 'key'));
})->with([
	'generic'   => [[]],
	'slack'     => [['format' => 'slack']],
	'pagerduty' => [['format' => 'pagerduty', 'routing_key' => 'r']],
	'metadata'  => [['metadata' => ['location' => "Caf\xe9 switch"]]],
]);

test('slack payloads escape the characters slack treats as markup', function () : void {
	$requests = [];
	$channel  = new CactiWebhookChannel(webhook_recording_sender($requests, 200));

	$channel->notify(new CactiNotification('R&D <!channel>', 'see <https://evil.example|here> & > 5', ['webhook'], [
		'webhook' => ['url' => 'https://hooks.example.org/slack', 'format' => 'slack'],
	]), new NoRecipient());

	$payload = json_decode($requests[0]['options']['body'], true, 512, JSON_THROW_ON_ERROR);

	expect($payload['text'])->toBe('[HIGH] R&amp;D &lt;!channel&gt;')
		->and($payload['blocks'][0]['text']['text'])
		->toBe("*R&amp;D &lt;!channel&gt;*\nsee &lt;https://evil.example|here&gt; &amp; &gt; 5");
});

test('slack section text stays within the 3000 characters slack accepts', function () : void {
	$requests = [];
	$channel  = new CactiWebhookChannel(webhook_recording_sender($requests, 200));

	$channel->notify(new CactiNotification('Disk & CPU', str_repeat('a<b ', 2000), ['webhook'], [
		'webhook' => ['url' => 'https://hooks.example.org/slack', 'format' => 'slack'],
	]), new NoRecipient());

	$text = json_decode($requests[0]['options']['body'], true, 512, JSON_THROW_ON_ERROR)['blocks'][0]['text']['text'];

	expect(mb_strlen($text))->toBeLessThanOrEqual(3000)
		->and(mb_strlen($text))->toBeGreaterThan(2990)
		->and($text)->toStartWith("*Disk &amp; CPU*\na&lt;b ")
		->and($text)->toEndWith('…')
		->and($text)->not->toMatch('/&(?!amp;|lt;|gt;)/');
});

test('a slack subject that fills the section leaves no room for the content', function () : void {
	$requests = [];
	$channel  = new CactiWebhookChannel(webhook_recording_sender($requests, 200));

	// The asterisks and the newline take the other three characters.
	$channel->notify(new CactiNotification(str_repeat('s', 2997), 'Body', ['webhook'], [
		'webhook' => ['url' => 'https://hooks.example.org/slack', 'format' => 'slack'],
	]), new NoRecipient());

	$text = json_decode($requests[0]['options']['body'], true, 512, JSON_THROW_ON_ERROR)['blocks'][0]['text']['text'];

	expect($text)->toBe('*' . str_repeat('s', 2997) . "*\n");
});

test('pagerduty summaries are cut to the 1024 characters the Events API accepts', function () : void {
	$requests = [];
	$channel  = new CactiWebhookChannel(webhook_recording_sender($requests, 202));
	$subject  = str_repeat('é', 1100);

	$channel->notify(new CactiNotification($subject, 'Body', ['webhook'], [
		'webhook' => ['url' => 'https://events.example.org/v2/enqueue', 'format' => 'pagerduty', 'routing_key' => 'rk'],
	]), new NoRecipient());

	$payload = json_decode($requests[0]['options']['body'], true, 512, JSON_THROW_ON_ERROR);

	expect(mb_strlen($payload['payload']['summary']))->toBe(1024)
		->and($payload['payload']['summary'])->toBe(mb_substr($subject, 0, 1024));
});

test('the webhook channel maps urgent, high, and default severities for pagerduty', function () : void {
	$requests = [];
	$channel  = new CactiWebhookChannel(webhook_recording_sender($requests, 200));

	foreach ([Notification::IMPORTANCE_URGENT, Notification::IMPORTANCE_HIGH, Notification::IMPORTANCE_MEDIUM] as $level) {
		$n = new CactiNotification('Alert', 'Body', ['webhook'], [
			'importance' => $level,
			'webhook'    => ['url' => 'https://events.example.org/pd', 'format' => 'pagerduty', 'routing_key' => 'rk'],
		]);
		$channel->notify($n, new NoRecipient());
	}

	$severities = array_map(fn (array $r) : string => json_decode($r['options']['body'], true, 512, JSON_THROW_ON_ERROR)['payload']['severity'], $requests);

	expect($severities)->toBe(['critical', 'error', 'warning']);
});

test('plain http needs the administrator setting', function () : void {
	$requests = [];
	$channel  = new CactiWebhookChannel(webhook_recording_sender($requests));
	$n        = new CactiNotification('T', 'B', ['webhook'], ['webhook' => ['url' => 'http://hooks.example.org/x']]);

	expect(fn () => $channel->notify($n, new NoRecipient()))->toThrow(LogicException::class, 'must use https')
		->and($requests)->toBe([]);

	webhook_test_settings(allowHttp: true);
	$channel->notify($n, new NoRecipient());

	expect(array_column($requests, 'url'))->toBe(['http://hooks.example.org/x']);
});

test('private network access comes from the administrator setting, never from send options', function () : void {
	$requests = [];
	$channel  = new CactiWebhookChannel(webhook_recording_sender($requests));
	$n        = new CactiNotification('T', 'B', ['webhook'], [
		'webhook' => ['url' => 'https://10.0.0.5:8443/hook', 'allow_private' => true],
	]);

	$channel->notify($n, new NoRecipient());

	webhook_test_settings(privateNetwork: true);
	$channel->notify($n, new NoRecipient());

	expect($requests[0]['options'])->not->toHaveKey('private_network_origins')
		->and($requests[1]['options']['private_network_origins'])->toBe(['https://10.0.0.5:8443']);
});

test('the default sender is cacti_http, which refuses loopback and private targets', function () : void {
	webhook_test_settings(allowHttp: true);

	$channel = new CactiWebhookChannel();

	foreach (['https://127.0.0.1/hook', 'http://10.1.2.3:9000/hook', 'https://169.254.169.254/latest', 'https://[::ffff:127.0.0.1]/hook'] as $url) {
		$n = new CactiNotification('T', 'B', ['webhook'], ['webhook' => ['url' => $url, 'allow_private' => true]]);

		expect(fn () => $channel->notify($n, new NoRecipient()))
			->toThrow(RuntimeException::class, 'disallowed address');
	}
});

test('the private network setting still leaves link-local and reserved targets blocked', function () : void {
	webhook_test_settings(allowHttp: true, privateNetwork: true);

	$channel = new CactiWebhookChannel();

	foreach (['http://169.254.169.254/latest', 'https://[fe80::1]/hook', 'https://0.0.0.0/hook'] as $url) {
		$n = new CactiNotification('T', 'B', ['webhook'], ['webhook' => ['url' => $url]]);

		expect(fn () => $channel->notify($n, new NoRecipient()))
			->toThrow(RuntimeException::class, 'disallowed address');
	}
});

test('a send with no channels fails and is logged', function () : void {
	global $config;

	$logfile   = tempnam(sys_get_temp_dir(), 'webhook-log-');
	$saved     = $config[OPTIONS_CLI] ?? [];
	$delivered = ['stale' => true];

	$config[OPTIONS_CLI]['path_cactilog']          = $logfile;
	$config[OPTIONS_CLI]['log_destination']        = 1;
	$config[OPTIONS_CLI]['selective_debug']        = '';
	$config[OPTIONS_CLI]['selective_plugin_debug'] = '';
	$config[OPTIONS_CLI]['log_verbosity']          = POLLER_VERBOSITY_LOW;

	try {
		$result = api_notification_send('No Channel Alert', 'Body', new CactiRecipient('ops@example.org'), [], [], new Notifier([]), $delivered);
		$log    = (string) file_get_contents($logfile);
	} finally {
		$config[OPTIONS_CLI] = $saved;
		unlink($logfile);
	}

	expect($result)->toBeFalse()
		->and($delivered)->toBe([])
		->and($log)->toContain("Notification 'No Channel Alert' failed: At least one notification channel is required.");
});

test('pagerduty triggers send only a caller dedup_key and every event needs a non-empty source', function () : void {
	$requests = [];
	$channel  = new CactiWebhookChannel(webhook_recording_sender($requests, 202));
	$send     = function (array $webhook, string $subject = 'Device core1 down') use ($channel) : void {
		$channel->notify(new CactiNotification($subject, 'Body', ['webhook'], [
			'webhook' => $webhook + ['url' => 'https://events.example.org/v2/enqueue', 'format' => 'pagerduty', 'routing_key' => 'rk'],
		]), new NoRecipient());
	};

	$send([]);
	$send(['source' => '  ']);
	$send(['dedup_key' => 'thold-42']);
	$send(['dedup_key' => 'thold-42', 'event_action' => 'resolve']);
	$send(['dedup_key' => 'thold-42', 'event_action' => 'acknowledge']);

	$payloads = array_map(fn (array $r) : array => json_decode($r['options']['body'], true, 512, JSON_THROW_ON_ERROR), $requests);

	expect($payloads[0])->not->toHaveKey('dedup_key')
		->and($payloads[0]['payload']['source'])->toBe('cacti')
		->and($payloads[1]['payload']['source'])->toBe((string) gethostname())
		->and($payloads[2]['dedup_key'])->toBe('thold-42')
		->and($payloads[3]['event_action'])->toBe('resolve')
		->and($payloads[3]['dedup_key'])->toBe('thold-42')
		->and($payloads[4]['event_action'])->toBe('acknowledge');

	expect(fn () => $send(['event_action' => 'resolve']))->toThrow(LogicException::class, 'dedup_key')
		->and(fn () => $send(['event_action' => 'snooze', 'dedup_key' => 'x']))->toThrow(LogicException::class, 'event_action')
		->and(fn () => $send(['dedup_key' => str_repeat('k', 256)]))->toThrow(LogicException::class, 'dedup_key');
});

test('the dedup_key PagerDuty returns reaches the caller through $delivered', function () : void {
	$requests = [];
	$response = '{"status":"success","message":"Event processed","dedup_key":"pd-generated-1"}';
	$notifier = new Notifier(['webhook' => new CactiWebhookChannel(webhook_recording_sender($requests, 202, $response))]);
	$options  = ['webhook' => ['url' => 'https://events.example.org/v2/enqueue', 'format' => 'pagerduty', 'routing_key' => 'rk']];

	expect(api_notification_send('Device core1 down', 'Body', new NoRecipient(), ['webhook'], $options, $notifier, $delivered))->toBeTrue()
		->and($delivered)->toBe(['webhook' => ['delivered' => true, 'dedup_key' => 'pd-generated-1']]);

	// A response without a key leaves the caller's own key in the result.
	$notifier                        = new Notifier(['webhook' => new CactiWebhookChannel(webhook_recording_sender($requests, 202, 'not json'))]);
	$options['webhook']['dedup_key'] = 'thold-42';

	expect(api_notification_send('Device core1 down', 'Body', new NoRecipient(), ['webhook'], $options, $notifier, $delivered))->toBeTrue()
		->and($delivered)->toBe(['webhook' => ['delivered' => true, 'dedup_key' => 'thold-42']]);

	// Other formats report no key.
	$notifier = new Notifier(['webhook' => new CactiWebhookChannel(webhook_recording_sender($requests, 202, $response))]);

	expect(api_notification_send('Alert', 'Body', new NoRecipient(), ['webhook'], ['webhook' => ['url' => 'https://hooks.example.org/x']], $notifier, $delivered))->toBeTrue()
		->and($delivered)->toBe(['webhook' => ['delivered' => true]]);
});

test('a long slack subject is cut without splitting an entity', function () : void {
	$requests = [];
	$channel  = new CactiWebhookChannel(webhook_recording_sender($requests, 200));

	$channel->notify(new CactiNotification(str_repeat('a&', 2000), 'Body', ['webhook'], [
		'webhook' => ['url' => 'https://hooks.example.org/slack', 'format' => 'slack'],
	]), new NoRecipient());

	$text = json_decode($requests[0]['options']['body'], true, 512, JSON_THROW_ON_ERROR)['blocks'][0]['text']['text'];

	expect(mb_strlen($text))->toBeLessThanOrEqual(3000)
		->and($text)->toStartWith('*a&amp;')
		->and($text)->toMatch('/^\\*(?:a&amp;)+a?…\\*\\n/u')
		->and($text)->not->toMatch('/&(?!amp;|lt;|gt;)/');
});

test('the webhook channel rejects invalid transport, URLs, and bad options', function () : void {
	$requests = [];
	$channel  = new CactiWebhookChannel(webhook_recording_sender($requests, 200));

	$base = new CactiNotification('Test', 'Body', ['webhook'], [
		'webhook' => ['url' => 'https://hooks.example.org/hook'],
	]);

	expect(fn () => $channel->notify($base, new NoRecipient(), 'custom'))->toThrow(LogicException::class, 'endpoint configured')
		->and(fn () => $channel->notify(new Notification('Test'), new NoRecipient()))->toThrow(LogicException::class, 'target URL')
		->and(fn () => $channel->notify(new CactiNotification('T', 'B', ['webhook'], ['webhook' => ['url' => 'http://:80']]), new NoRecipient()))->toThrow(LogicException::class, 'malformed')
		->and(fn () => $channel->notify(new CactiNotification('T', 'B', ['webhook'], ['webhook' => ['url' => 'ftp://hooks.example.org/x']]), new NoRecipient()))->toThrow(LogicException::class, 'must use https')
		->and(fn () => $channel->notify(new CactiNotification('T', 'B', ['webhook'], ['webhook' => ['url' => 'https://user:pass@hooks.example.org/x']]), new NoRecipient()))->toThrow(LogicException::class, 'embedded credentials')
		->and(fn () => $channel->notify(new CactiNotification('T', 'B', ['webhook'], ['webhook' => ['url' => 'https:/path']]), new NoRecipient()))->toThrow(LogicException::class, 'hostname')
		->and(fn () => $channel->notify(new CactiNotification('T', 'B', ['webhook'], ['webhook' => ['url' => 'https://hooks.example.org/x', 'timeout' => 0]]), new NoRecipient()))->toThrow(LogicException::class, 'timeout')
		->and(fn () => $channel->notify(new CactiNotification('T', 'B', ['webhook'], ['webhook' => ['url' => 'https://hooks.example.org/x', 'metadata' => 'bad']]), new NoRecipient()))->toThrow(LogicException::class, 'metadata')
		->and(fn () => $channel->notify(new CactiNotification('T', 'B', ['webhook'], ['webhook' => ['url' => 'https://hooks.example.org/x', 'format' => 'pagerduty']]), new NoRecipient()))->toThrow(LogicException::class, 'routing_key')
		->and(fn () => $channel->notify(new CactiNotification('T', 'B', ['webhook'], ['webhook' => ['url' => 'https://hooks.example.org/x', 'format' => 'teams']]), new NoRecipient()))->toThrow(LogicException::class, 'Unsupported')
		->and($requests)->toBe([]);

	webhook_test_settings(allowHttp: true);

	expect(fn () => $channel->notify(new CactiNotification('T', 'B', ['webhook'], ['webhook' => ['url' => 'ftp://hooks.example.org/x']]), new NoRecipient()))
		->toThrow(LogicException::class, 'http or https');
});

test('the webhook channel surfaces transport errors and non-2xx HTTP responses', function () : void {
	$transportErr = new CactiWebhookChannel(fn () : array => ['success' => false, 'status' => 0, 'body' => '', 'error' => 'Connection timed out']);
	$httpErr      = new CactiWebhookChannel(fn () : array => ['success' => false, 'status' => 502, 'body' => 'Bad Gateway', 'error' => 'HTTP 502']);
	$bareErr      = new CactiWebhookChannel(fn () : array => ['success' => false, 'status' => 302, 'body' => '', 'error' => '']);

	$n = new CactiNotification('Alert', 'Body', ['webhook'], [
		'webhook' => ['url' => 'https://hooks.example.org/hook'],
	]);

	expect(fn () => $transportErr->notify($n, new NoRecipient()))->toThrow(RuntimeException::class, 'Connection timed out')
		->and(fn () => $httpErr->notify($n, new NoRecipient()))->toThrow(RuntimeException::class, 'HTTP 502')
		->and(fn () => $bareErr->notify($n, new NoRecipient()))->toThrow(RuntimeException::class, 'returned HTTP 302');
});
