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
		'webhook' => new CactiWebhookChannel(function (string $url) use (&$posts) : array {
			$posts[] = $url;

			return ['status' => 202, 'body' => '', 'error' => ''];
		}),
		'email' => new CactiEmailChannel(function ($from, array $to) use (&$emails) : string {
			$emails[] = $to[0]['email'];

			return '';
		}),
	]);

	$recipients = [new CactiRecipient('one@example.org'), new CactiRecipient('two@example.org')];
	$url        = 'https://93.184.216.34/hooks/cacti';
	$options    = ['webhook' => ['url' => $url]];

	expect(api_notification_send('Alert', 'Body', $recipients, ['email', 'webhook'], $options, $notifier))->toBeTrue()
		->and($posts)->toBe([$url])
		->and($emails)->toBe(['one@example.org', 'two@example.org'])
		->and(api_notification_send('Alert', 'Body', $recipients, ['webhook'], $options, $notifier))->toBeTrue()
		->and($posts)->toBe([$url, $url])
		->and($emails)->toBe(['one@example.org', 'two@example.org']);
});

test('the webhook channel formats generic JSON payloads and signs with HMAC-SHA256', function () : void {
	$captured = [];
	$channel  = new CactiWebhookChannel(function (string $url, array $headers, string $body, int $timeout) use (&$captured) : array {
		$captured = compact('url', 'headers', 'body', 'timeout');

		return ['status' => 202, 'body' => 'ok', 'error' => ''];
	});

	$notification = new CactiNotification('Device Down', 'Router core1 stopped responding', ['webhook'], [
		'importance' => Notification::IMPORTANCE_URGENT,
		'webhook'    => [
			'url'           => 'https://93.184.216.34/hooks/cacti',
			'event'         => 'device.down',
			'secret'        => 'top-secret',
			'timeout'       => 8,
			'metadata'      => ['host_id' => 42],
		],
	]);

	$channel->notify($notification, new NoRecipient());

	$decoded = json_decode($captured['body'], true, 512, JSON_THROW_ON_ERROR);
	$sig     = 'X-Cacti-Signature-256: sha256=' . hash_hmac('sha256', $captured['body'], 'top-secret');

	expect($captured['url'])->toBe('https://93.184.216.34/hooks/cacti')
		->and($captured['timeout'])->toBe(8)
		->and($captured['headers'])->toContain('Content-Type: application/json')
		->and($captured['headers'])->toContain($sig)
		->and($decoded['event'])->toBe('device.down')
		->and($decoded['subject'])->toBe('Device Down')
		->and($decoded['content'])->toBe('Router core1 stopped responding')
		->and($decoded['importance'])->toBe(Notification::IMPORTANCE_URGENT)
		->and($decoded['metadata'])->toBe(['host_id' => 42]);
});

test('the webhook channel formats slack and pagerduty payloads', function () : void {
	$deliveries = [];
	$channel    = new CactiWebhookChannel(function (string $url, array $headers, string $body, int $timeout) use (&$deliveries) : array {
		$deliveries[] = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

		return ['status' => 200, 'body' => 'ok', 'error' => ''];
	});

	$slack = new CactiNotification('Poller Overrun', 'Poller 1 exceeded 300s', ['webhook'], [
		'importance' => Notification::IMPORTANCE_HIGH,
		'webhook'    => [
			'url'           => 'http://127.0.0.1:9000/slack',
			'allow_private' => true,
			'format'        => 'slack',
		],
	]);
	$channel->notify($slack, new NoRecipient());

	$pd = new CactiNotification('Threshold Breach', 'CPU > 95%', ['webhook'], [
		'importance' => Notification::IMPORTANCE_LOW,
		'webhook'    => [
			'url'         => 'https://93.184.216.34/v2/enqueue',
			'format'      => 'pagerduty',
			'routing_key' => 'pd-routing-key',
			'source'      => 'cacti-prod',
			'metadata'    => ['thold_id' => 7],
		],
	]);
	$channel->notify($pd, new NoRecipient());

	expect($deliveries[0]['text'])->toBe('[HIGH] Poller Overrun')
		->and($deliveries[0]['blocks'][0]['text']['text'])->toContain('*Poller Overrun*')
		->and($deliveries[1]['routing_key'])->toBe('pd-routing-key')
		->and($deliveries[1]['event_action'])->toBe('trigger')
		->and($deliveries[1]['payload']['severity'])->toBe('info')
		->and($deliveries[1]['payload']['source'])->toBe('cacti-prod')
		->and($deliveries[1]['payload']['custom_details'])->toBe(['content' => 'CPU > 95%', 'thold_id' => 7]);
});

test('the webhook channel maps urgent, high, and default severities for pagerduty', function () : void {
	$severities = [];
	$channel    = new CactiWebhookChannel(function (string $url, array $headers, string $body, int $timeout) use (&$severities) : array {
		$payload      = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
		$severities[] = $payload['payload']['severity'];

		return ['status' => 200, 'body' => '', 'error' => ''];
	});

	foreach ([Notification::IMPORTANCE_URGENT, Notification::IMPORTANCE_HIGH, Notification::IMPORTANCE_MEDIUM] as $level) {
		$n = new CactiNotification('Alert', 'Body', ['webhook'], [
			'importance' => $level,
			'webhook'    => ['url' => 'https://93.184.216.34/pd', 'format' => 'pagerduty', 'routing_key' => 'rk'],
		]);
		$channel->notify($n, new NoRecipient());
	}

	expect($severities)->toBe(['critical', 'error', 'warning']);
});

test('the webhook channel rejects invalid transport, URLs, SSRF targets, and bad options', function () : void {
	$channel = new CactiWebhookChannel(fn () : array => ['status' => 200, 'body' => '', 'error' => '']);

	$base = new CactiNotification('Test', 'Body', ['webhook'], [
		'webhook' => ['url' => 'https://93.184.216.34/hook'],
	]);

	expect(fn () => $channel->notify($base, new NoRecipient(), 'custom'))->toThrow(LogicException::class, 'endpoint configured')
		->and(fn () => $channel->notify(new Notification('Test'), new NoRecipient()))->toThrow(LogicException::class, 'target URL')
		->and(fn () => $channel->notify(new CactiNotification('T', 'B', ['webhook'], ['webhook' => ['url' => 'http://:80']]), new NoRecipient()))->toThrow(LogicException::class, 'malformed')
		->and(fn () => $channel->notify(new CactiNotification('T', 'B', ['webhook'], ['webhook' => ['url' => 'ftp://93.184.216.34/x']]), new NoRecipient()))->toThrow(LogicException::class, 'http or https')
		->and(fn () => $channel->notify(new CactiNotification('T', 'B', ['webhook'], ['webhook' => ['url' => 'https://user:pass@93.184.216.34/x']]), new NoRecipient()))->toThrow(LogicException::class, 'embedded credentials')
		->and(fn () => $channel->notify(new CactiNotification('T', 'B', ['webhook'], ['webhook' => ['url' => 'https:/path']]), new NoRecipient()))->toThrow(LogicException::class, 'hostname')
		->and(fn () => $channel->notify(new CactiNotification('T', 'B', ['webhook'], ['webhook' => ['url' => 'http://127.0.0.1/hook']]), new NoRecipient()))->toThrow(LogicException::class, 'private or reserved')
		->and(fn () => $channel->notify(new CactiNotification('T', 'B', ['webhook'], ['webhook' => ['url' => 'http://localhost/hook']]), new NoRecipient()))->toThrow(LogicException::class, 'resolved to a private')
		->and(fn () => $channel->notify(new CactiNotification('T', 'B', ['webhook'], ['webhook' => ['url' => 'https://invalid.cacti.invalid/hook']]), new NoRecipient()))->toThrow(RuntimeException::class, 'Unable to resolve')
		->and(fn () => $channel->notify(new CactiNotification('T', 'B', ['webhook'], ['webhook' => ['url' => 'https://93.184.216.34/x', 'timeout' => 0]]), new NoRecipient()))->toThrow(LogicException::class, 'timeout')
		->and(fn () => $channel->notify(new CactiNotification('T', 'B', ['webhook'], ['webhook' => ['url' => 'https://93.184.216.34/x', 'metadata' => 'bad']]), new NoRecipient()))->toThrow(LogicException::class, 'metadata')
		->and(fn () => $channel->notify(new CactiNotification('T', 'B', ['webhook'], ['webhook' => ['url' => 'https://93.184.216.34/x', 'format' => 'pagerduty']]), new NoRecipient()))->toThrow(LogicException::class, 'routing_key')
		->and(fn () => $channel->notify(new CactiNotification('T', 'B', ['webhook'], ['webhook' => ['url' => 'https://93.184.216.34/x', 'format' => 'teams']]), new NoRecipient()))->toThrow(LogicException::class, 'Unsupported');
});

test('the webhook channel surfaces transport errors and non-2xx HTTP responses', function () : void {
	$transportErr = new CactiWebhookChannel(fn () : array => ['status' => 0, 'body' => '', 'error' => 'Connection timed out']);
	$httpErr      = new CactiWebhookChannel(fn () : array => ['status' => 502, 'body' => 'Bad Gateway', 'error' => '']);

	$n = new CactiNotification('Alert', 'Body', ['webhook'], [
		'webhook' => ['url' => 'https://93.184.216.34/hook'],
	]);

	expect(fn () => $transportErr->notify($n, new NoRecipient()))->toThrow(RuntimeException::class, 'Connection timed out')
		->and(fn () => $httpErr->notify($n, new NoRecipient()))->toThrow(RuntimeException::class, 'HTTP 502');
});
