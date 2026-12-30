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
 *
 * Every request goes through cacti_http(), which resolves the host once,
 * refuses disallowed address space, pins the connection to the checked
 * addresses and never follows redirects. Two administrator settings widen
 * what a webhook may target; neither can be set per notification:
 * notification_webhook_allow_http (plain http) and
 * notification_webhook_private_network (private or loopback addresses).
 */
final class CactiWebhookChannel implements ChannelInterface {
	/** Slack rejects section text longer than this. */
	private const SLACK_SECTION_MAX = 3000;

	/** PagerDuty Events API v2 rejects a summary longer than this. */
	private const PAGERDUTY_SUMMARY_MAX = 1024;

	/** PagerDuty Events API v2 rejects a dedup_key longer than this. */
	private const PAGERDUTY_DEDUP_KEY_MAX = 255;

	private Closure $sender;

	/**
	 * @param null|callable(string, array<string, mixed>): array{success: bool, status: int, body: string, error: string} $sender
	 *                                                                                                                            Receives the URL and cacti_http() options; defaults to a cacti_http() POST.
	 */
	public function __construct(?callable $sender = null) {
		$sender ??= static fn (string $url, array $options) : array => cacti_http('POST', $url, $options);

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

		$this->validateUrl($url);

		$timeout = (int) ($options['timeout'] ?? 5);

		if ($timeout < 1 || $timeout > 30) {
			throw new LogicException('The Cacti webhook timeout must be between 1 and 30 seconds.');
		}

		$format  = (string) ($options['format'] ?? 'generic');
		$payload = $this->buildPayload($notification, $format, $options);
		// Device text is not always valid UTF-8, and one bad byte must not cost the alert.
		$body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

		$headers = [
			'Content-Type: application/json',
			'User-Agent: Cacti-Webhook/1.0',
		];

		$secret = (string) ($options['secret'] ?? '');

		if ($secret !== '') {
			$headers[] = 'X-Cacti-Signature-256: sha256=' . hash_hmac('sha256', $body, $secret);
		}

		$request = [
			'body'    => $body,
			'headers' => $headers,
			'timeout' => $timeout,
		];

		if (read_config_option('notification_webhook_private_network') === 'on') {
			$request['private_network_origins'] = [cacti_http_origin($url)];
		}

		$result = ($this->sender)($url, $request);
		$status = (int) ($result['status'] ?? 0);
		$error  = trim((string) ($result['error'] ?? ''));

		if ($status >= 200 && $status < 300 && $error === '') {
			if ($format === 'pagerduty' && $notification instanceof CactiNotification) {
				$this->recordPagerDutyKey($notification, (string) ($result['body'] ?? ''), (string) ($payload['dedup_key'] ?? ''));
			}

			return;
		}

		throw new RuntimeException($error !== '' ? $error : sprintf('Webhook endpoint returned HTTP %d.', $status));
	}

	/**
	 * Checks the URL shape and scheme policy. Address checks belong to
	 * cacti_http(), which repeats the lookup it connects with.
	 */
	private function validateUrl(string $url) : void {
		$parts = parse_url($url);

		if ($parts === false) {
			throw new LogicException('The Cacti webhook URL is malformed.');
		}

		$scheme  = strtolower((string) ($parts['scheme'] ?? ''));
		$schemes = read_config_option('notification_webhook_allow_http') === 'on' ? ['https', 'http'] : ['https'];

		if (!in_array($scheme, $schemes, true)) {
			throw new LogicException($schemes === ['https']
				? 'The Cacti webhook URL must use https.'
				: 'The Cacti webhook URL must use http or https.');
		}

		if (isset($parts['user']) || isset($parts['pass'])) {
			throw new LogicException('The Cacti webhook URL must not contain embedded credentials.');
		}

		if (trim((string) ($parts['host'] ?? ''), '[]') === '') {
			throw new LogicException('The Cacti webhook URL must include a hostname.');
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
				'text'   => sprintf('[%s] %s', strtoupper($importance), $this->slackEscape($subject)),
				'blocks' => [
					[
						'type' => 'section',
						'text' => [
							'type' => 'mrkdwn',
							'text' => $this->slackSection($subject, $content),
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

		$action = (string) ($options['event_action'] ?? 'trigger');

		if (!in_array($action, ['trigger', 'acknowledge', 'resolve'], true)) {
			throw new LogicException(sprintf("Unsupported PagerDuty event_action '%s'.", $action));
		}

		// PagerDuty rejects an empty source; fall back to this host's name, and
		// to the default when the system cannot report one.
		$source = trim((string) ($options['source'] ?? 'cacti'));
		$source = $source !== '' ? $source : (gethostname() ?: 'cacti');

		// Without a caller key PagerDuty opens a new alert and returns its key,
		// which notify() hands back to the caller. A key derived here would
		// merge unrelated alerts that share a subject.
		$dedupKey = trim((string) ($options['dedup_key'] ?? ''));

		if ($dedupKey === '' && $action !== 'trigger') {
			throw new LogicException('The PagerDuty acknowledge and resolve actions require a dedup_key.');
		}

		if (strlen($dedupKey) > self::PAGERDUTY_DEDUP_KEY_MAX) {
			throw new LogicException('The PagerDuty dedup_key must be at most 255 characters.');
		}

		$event = [
			'routing_key'  => $routingKey,
			'event_action' => $action,
		];

		if ($dedupKey !== '') {
			$event['dedup_key'] = $dedupKey;
		}

		return $event + [
			'payload'      => [
				'summary'        => mb_substr($subject, 0, self::PAGERDUTY_SUMMARY_MAX),
				'severity'       => $this->pagerDutySeverity($importance),
				'source'         => $source,
				'custom_details' => ['content' => $content] + $metadata,
			],
		];
	}

	/**
	 * Records the dedup_key PagerDuty answered with, or the caller's own key,
	 * so the caller can acknowledge or resolve the alert later.
	 */
	private function recordPagerDutyKey(CactiNotification $notification, string $body, string $sentKey) : void {
		$response = json_decode($body, true);
		$key      = is_array($response) && is_string($response['dedup_key'] ?? null) ? $response['dedup_key'] : $sentKey;

		if ($key !== '') {
			$notification->recordDeliveryDetail('dedup_key', $key);
		}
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
	 * Escapes the three characters Slack treats as control characters in
	 * message text, so alert text cannot form links, mentions or markup.
	 */
	private function slackEscape(string $text) : string {
		return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
	}

	/**
	 * Builds the section text: the subject in bold, then the content, both
	 * escaped and cut so the whole stays within Slack's limit.
	 */
	private function slackSection(string $subject, string $content) : string {
		// Three characters for the asterisks and the newline.
		$head = '*' . $this->slackFit($subject, self::SLACK_SECTION_MAX - 3) . "*\n";

		return $head . $this->slackFit($content, self::SLACK_SECTION_MAX - mb_strlen($head));
	}

	/**
	 * Escapes $text and cuts it to at most $max characters, ending a cut text
	 * with an ellipsis and never splitting an escaped entity.
	 */
	private function slackFit(string $text, int $max) : string {
		$escaped = $this->slackEscape($text);

		if (mb_strlen($escaped) <= $max) {
			return $escaped;
		}

		if ($max < 1) {
			return '';
		}

		$cut = mb_substr($escaped, 0, $max - 1);
		$amp = mb_strrpos($cut, '&');

		if ($amp !== false && mb_strpos($cut, ';', $amp) === false) {
			$cut = mb_substr($cut, 0, $amp);
		}

		return $cut . '…';
	}
}
