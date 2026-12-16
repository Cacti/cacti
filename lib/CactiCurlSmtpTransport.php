<?php
declare(strict_types = 1);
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

use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;

require_once __DIR__ . '/CactiMailerTransport.php';

/**
 * Optional SMTP transport. The current PHP runtime must support the configured protocol.
 *
 * @internal
 */
final class CactiCurlSmtpTransport extends AbstractTransport {
	public function __construct(
		private readonly string $host,
		private readonly int $port,
		private readonly string $secure,
		private readonly int $timeout,
		private readonly string $username,
		#[SensitiveParameter] private readonly string $password,
		private readonly bool $oauth
	) {
		parent::__construct();
	}

	public function __toString() : string {
		return 'cacti+curl';
	}

	/** Check the library loaded by this SAPI, which can differ from the poller's. */
	public static function check(string $secure, bool $oauth) : string {
		if (!function_exists('curl_version') || !function_exists('curl_init')) {
			return __('PHP cURL is unavailable in %s.', PHP_SAPI);
		}

		$version  = curl_version();
		$protocol = $secure === 'ssl' ? 'smtps' : 'smtp';

		if (!$version || !in_array($protocol, $version['protocols'], true)) {
			return __('The cURL library in %s does not support %s.', PHP_SAPI, $protocol);
		}

		if ($secure !== 'none' && !($version['features'] & CURL_VERSION_SSL)) {
			return __('The cURL library in %s does not support %s.', PHP_SAPI, 'TLS');
		}

		if ($oauth && (!defined('CURLOPT_XOAUTH2_BEARER') || !defined('CURLOPT_LOGIN_OPTIONS'))) {
			return __('PHP cURL does not support SMTP OAuth2 in %s.', PHP_SAPI);
		}

		return '';
	}

	protected function doSend(SentMessage $message) : void {
		$host = $this->host;

		if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
			$host = '[' . trim($host, '[]') . ']';
		} elseif (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
			throw new TransportException(__('Invalid SMTP host.'));
		}

		$protocol = $this->secure === 'ssl' ? 'smtps' : 'smtp';
		$port     = $this->port ?: ($this->secure === 'ssl' ? 465 : 25);
		$curl     = curl_init("$protocol://$host:$port");

		if (!$curl) {
			throw new TransportException(__('Unable to initialize SMTP with cURL.'));
		}

		$envelope = $message->getEnvelope();
		$finished = false;
		$chunks   = (static function () use ($message) {
			yield from $message->toIterable();
		})();
		$buffer   = '';

		$options = [
			CURLOPT_PROXY          => '',
			CURLOPT_CONNECTTIMEOUT => $this->timeout,
			CURLOPT_TIMEOUT        => $this->timeout,
			CURLOPT_USE_SSL        => $this->secure === 'none' ? CURLUSESSL_NONE : CURLUSESSL_ALL,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_MAIL_FROM      => $envelope->getSender()->getEncodedAddress(),
			CURLOPT_MAIL_RCPT      => array_map(static fn (Address $a) => $a->getEncodedAddress(), $envelope->getRecipients()),
			CURLOPT_UPLOAD         => true,
			CURLOPT_RETURNTRANSFER => true,
			// Stream the MIME writer's chunks and let libcurl handle SMTP dot stuffing.
			CURLOPT_READFUNCTION => static function (CurlHandle $handle, mixed $stream, int $length) use ($chunks, &$buffer, &$finished) : string {
				while (strlen($buffer) < $length && $chunks->valid()) {
					$buffer .= $chunks->current();
					$chunks->next();
				}

				if ($buffer === '') {
					$finished = true;

					return '';
				}

				$out    = substr($buffer, 0, $length);
				$buffer = substr($buffer, $length);

				return $out;
			},
		];

		if ($this->username !== '') {
			$options[CURLOPT_USERNAME] = $this->username;

			if ($this->oauth) {
				$options[CURLOPT_LOGIN_OPTIONS]   = 'AUTH=XOAUTH2';
				$options[CURLOPT_XOAUTH2_BEARER]  = $this->password;
			} else {
				$options[CURLOPT_PASSWORD] = $this->password;
			}
		}

		if (!curl_setopt_array($curl, $options)) {
			throw new TransportException(__('Unable to configure SMTP with cURL.'));
		}

		$sent = curl_exec($curl);
		$code = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

		if ($code >= 400 && $code < 600) {
			throw new TransportException(__('SMTP server rejected the submission (%d).', $code), $code);
		}

		if ($sent === false || $code !== 250) {
			if ($finished) {
				throw CactiSmtpTransport::unknownHandoff();
			}

			throw new TransportException(__('SMTP error: ') . curl_strerror(curl_errno($curl)));
		}
	}
}
