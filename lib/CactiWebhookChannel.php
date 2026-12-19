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

use Symfony\Component\Notifier\Channel\ChannelInterface;
use Symfony\Component\Notifier\Exception\LogicException;
use Symfony\Component\Notifier\Exception\RuntimeException;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Recipient\RecipientInterface;

/**
 * Delivers Symfony notifications to outbound HTTP webhook endpoints
 * (generic JSON, Slack, and PagerDuty Events API v2).
 */
final class CactiWebhookChannel implements ChannelInterface {
	private Closure $sender;

	public function __construct(?callable $sender = null) {
		$sender ??= $this->defaultSender(...);

		$this->sender = Closure::fromCallable($sender);
	}

	public function supports(Notification $notification, RecipientInterface $recipient) : bool {
		return true;
	}

	public function notify(Notification $notification, RecipientInterface $recipient,
		?string $transportName = null) : void {
		if ($transportName !== null) {
			throw new LogicException('The Cacti webhook channel uses the endpoint configured in notification options.');
		}

		$options = $notification instanceof CactiNotification ? $notification->getOptions('webhook') : [];
		$url     = trim((string) ($options['url'] ?? ''));

		if ($url === '') {
			throw new LogicException('The Cacti webhook channel needs a target URL.');
		}

		$allowPrivate = (bool) ($options['allow_private'] ?? false);
		$this->validateUrl($url, $allowPrivate);

		$timeout = (int) ($options['timeout'] ?? 5);

		if ($timeout < 1 || $timeout > 30) {
			throw new LogicException('The Cacti webhook timeout must be between 1 and 30 seconds.');
		}

		$format  = (string) ($options['format'] ?? 'generic');
		$payload = $this->buildPayload($notification, $format, $options);
		$body    = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

		$headers = [
			'Content-Type: application/json',
			'User-Agent: Cacti-Webhook/1.0',
		];

		$secret = (string) ($options['secret'] ?? '');

		if ($secret !== '') {
			$headers[] = 'X-Cacti-Signature-256: sha256=' . hash_hmac('sha256', $body, $secret);
		}

		$result = ($this->sender)($url, $headers, $body, $timeout);
		$status = (int) ($result['status'] ?? 0);
		$error  = trim((string) ($result['error'] ?? ''));

		if ($error !== '') {
			throw new RuntimeException($error);
		}

		if ($status < 200 || $status >= 300) {
			throw new RuntimeException(sprintf('Webhook endpoint returned HTTP %d.', $status));
		}
	}

	private function validateUrl(string $url, bool $allowPrivate) : void {
		$parts = parse_url($url);

		if ($parts === false) {
			throw new LogicException('The Cacti webhook URL is malformed.');
		}

		$scheme = strtolower((string) ($parts['scheme'] ?? ''));

		if (!in_array($scheme, ['http', 'https'], true)) {
			throw new LogicException('The Cacti webhook URL must use http or https.');
		}

		if (isset($parts['user']) || isset($parts['pass'])) {
			throw new LogicException('The Cacti webhook URL must not contain embedded credentials.');
		}

		$host = trim((string) ($parts['host'] ?? ''), '[]');

		if ($host === '') {
			throw new LogicException('The Cacti webhook URL must include a hostname.');
		}

		if ($allowPrivate) {
			return;
		}

		if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
			if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
				throw new LogicException('The Cacti webhook URL must not target a private or reserved IP address.');
			}

			return;
		}

		$resolved = gethostbynamel($host);

		if ($resolved === false || $resolved === []) {
			throw new RuntimeException(sprintf("Unable to resolve webhook host '%s'.", $host));
		}

		foreach ($resolved as $ip) {
			if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
				throw new LogicException('The Cacti webhook URL resolved to a private or reserved IP address.');
			}
		}
	}

	/**
	 * @param array<string, mixed> $options
	 *
	 * @return array<string, mixed>
	 */
	private function buildPayload(Notification $notification, string $format, array $options) : array {
		$subject    = $notification->getSubject();
		$content    = $notification->getContent();
		$importance = $notification->getImportance();
		$metadata   = $options['metadata'] ?? [];

		if (!is_array($metadata)) {
			throw new LogicException('The Cacti webhook metadata option must be an array.');
		}

		return match ($format) {
			'generic' => [
				'event'      => (string) ($options['event'] ?? 'notification'),
				'subject'    => $subject,
				'content'    => $content,
				'importance' => $importance,
				'timestamp'  => gmdate('c'),
				'metadata'   => $metadata,
			],
			'slack' => [
				'text'   => sprintf('[%s] %s', strtoupper($importance), $subject),
				'blocks' => [
					[
						'type' => 'section',
						'text' => [
							'type' => 'mrkdwn',
							'text' => sprintf("*%s*\n%s", $subject, $content),
						],
					],
				],
			],
			'pagerduty' => $this->buildPagerDutyPayload($subject, $content, $importance, $options, $metadata),
			default     => throw new LogicException(sprintf("Unsupported webhook format '%s'.", $format)),
		};
	}

	/**
	 * @param array<string, mixed> $options
	 * @param array<string, mixed> $metadata
	 *
	 * @return array<string, mixed>
	 */
	private function buildPagerDutyPayload(string $subject, string $content, string $importance,
		array $options, array $metadata) : array {
		$routingKey = trim((string) ($options['routing_key'] ?? ''));

		if ($routingKey === '') {
			throw new LogicException('The PagerDuty webhook format requires a routing_key.');
		}

		return [
			'routing_key'  => $routingKey,
			'event_action' => (string) ($options['event_action'] ?? 'trigger'),
			'payload'      => [
				'summary'        => $subject,
				'severity'       => $this->pagerDutySeverity($importance),
				'source'         => (string) ($options['source'] ?? 'cacti'),
				'custom_details' => ['content' => $content] + $metadata,
			],
		];
	}

	private function pagerDutySeverity(string $importance) : string {
		return match ($importance) {
			Notification::IMPORTANCE_URGENT => 'critical',
			Notification::IMPORTANCE_HIGH   => 'error',
			Notification::IMPORTANCE_LOW    => 'info',
			default                         => 'warning',
		};
	}

	/**
	 * @param list<string> $headers
	 *
	 * @return array{status: int, body: string, error: string}
	 */
	/** @codeCoverageIgnoreStart */
	private function defaultSender(string $url, array $headers, string $body, int $timeout) : array {
		if (!function_exists('curl_init')) {
			return [
				'status' => 0,
				'body'   => '',
				'error'  => 'The cURL extension is required for webhook delivery.',
			];
		}

		$ch = curl_init($url);

		if ($ch === false) {
			return [
				'status' => 0,
				'body'   => '',
				'error'  => 'Unable to initialize cURL handle.',
			];
		}

		curl_setopt_array($ch, [
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => $body,
			CURLOPT_HTTPHEADER     => $headers,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_TIMEOUT        => $timeout,
			CURLOPT_CONNECTTIMEOUT => min($timeout, 5),
		]);

		$responseBody = curl_exec($ch);
		$status       = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$error        = curl_error($ch);

		return [
			'status' => $status,
			'body'   => is_string($responseBody) ? $responseBody : '',
			'error'  => $error,
		];
	}
	// @codeCoverageIgnoreEnd
}
