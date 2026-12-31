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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

namespace Cacti\Logging;

/** A normalized event. Only explicitly supported context leaves the process. */
final readonly class LogEvent {
	public const array LEVELS = ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'];

	private const array TAGS = [
		'Device' => 'device_ids',
		'DS'     => 'data_source_ids',
		'DQ'     => 'data_query_ids',
		'Graph'  => 'graph_ids',
		'Poller' => 'poller_ids',
	];

	private const array METRICS = ['duration_ms', 'count', 'attempt', 'exit_code', 'status_code', 'rows', 'bytes'];

	/** @param array<array-key, mixed> $context */
	public function __construct(public string $severity, private string|\Stringable $message, private array $context, public string $app) {
	}

	/** @param array<array-key, mixed>|string $input */
	public static function legacy(array|string $input, string $app) : self {
		$context = is_array($input) ? $input : [];
		$text    = is_string($input) ? $input : (is_string($context['message'] ?? null) ? $context['message'] : 'Structured event');
		$level   = $context['severity'] ?? $context['level'] ?? null;
		$level   = is_string($level) ? strtolower($level) : '';

		if (!in_array($level, self::LEVELS, true)) {
			$level = match (true) {
				str_contains($text, 'ERROR:')   => 'error',
				str_contains($text, 'WARNING:') => 'warning',
				str_contains($text, 'STATS:')   => 'info',
				str_contains($text, 'NOTICE:')  => 'notice',
				default                         => 'info',
			};
		}

		return new self($level, $text, $context, $app);
	}

	/** Resolve lazy messages only after Cacti's verbosity filter, once for both outputs. */
	public function resolved() : self {
		if (is_string($this->message)) {
			return $this;
		}

		try {
			$text = (string) $this->message;
		} catch (\Throwable) {
			$text = '[unavailable]';
		}

		return new self($this->severity, $text, $this->context, $this->app);
	}

	/** Interpolate only numeric metrics and IDs. Never stringify arbitrary context. */
	public function render() : string {
		$values = [];

		foreach ([...self::METRICS, 'device_id', 'poller_id', 'graph_id', 'data_source_id', 'data_query_id'] as $key) {
			$value = $this->context[$key] ?? null;

			if (is_int($value) || (is_float($value) && is_finite($value))) {
				$values['{' . $key . '}'] = (string) $value;
			}
		}

		return strtr(self::cut(self::redact((string) $this->message), 8193), $values);
	}

	public function legacyText() : string {
		$prefix = match ($this->severity) {
			'emergency', 'alert', 'critical', 'error' => 'ERROR: ',
			'warning'                                 => 'WARNING: ',
			'notice'                                  => 'NOTICE: ',
			default                                   => '',
		};

		return $prefix . $this->render();
	}

	/**
	 * Cut a text without splitting a character. mb_strcut() drops the text in front
	 * of invalid bytes in PHP 8.4 and later.
	 */
	private static function cut(string $text, int $length) : string {
		if (strlen($text) <= $length) {
			return $text;
		}

		// A UTF-8 character has at most three continuation bytes.
		for ($end = $length; $end > $length - 4 && (ord($text[$end]) & 0xC0) === 0x80; $end--);

		return substr($text, 0, (ord($text[$end]) & 0xC0) === 0x80 ? $length : $end);
	}

	private static function redact(string $text) : string {
		// Drop the entire sensitive line. Values can contain spaces, quotes or newlines.
		$sensitive = '~(?:authorization|cookie|password|passwd|auth_pass|priv_pass|pass\s*[:=]|passphrase|secret|token|community|(?:api|private)[_-]?key|bearer\s|(?:mysql|pgsql|odbc):|://[^/\s]+@|(?:^|\s)-(?:c|A|X)\s|\b(?:dsn|pwd|request[_ ]?body|sql[_ ]?params?)\b)~i';

		return preg_match($sensitive, $text) === 0 ? $text : '[redacted]';
	}

	/** @return array<string, mixed> */
	public function fields() : array {
		$text   = $this->render();
		$fields = [
			'schema_version' => 1,
			'timestamp'      => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z'),
			'severity'       => $this->severity,
			'app'            => self::cut(self::redact($this->app), 128),
			'message'        => self::cut($text, 8192),
		];

		if (strlen((string) $this->message) > 8192 || strlen($text) > 8192 || strlen($this->app) > 128) {
			$fields['truncated'] = true;
		}

		if (defined('POLLER_ID')) {
			$fields['poller_id'] = (int) POLLER_ID;
		}

		$host = gethostname();

		if ($host !== false) {
			$fields['hostname'] = $host;
		}

		if (str_contains($fields['message'], 'STATS:')) {
			$fields['category'] = 'stats';
		}

		foreach (self::TAGS as $tag => $key) {
			$ids = $this->context[$key] ?? $this->context[substr($key, 0, -1)] ?? null;

			if ($ids === null) {
				preg_match_all('/\b' . $tag . '\[([0-9, ]+)\]/i', $fields['message'], $matches);
				$ids = preg_split('/[ ,]+/', implode(',', $matches[1]), -1, PREG_SPLIT_NO_EMPTY) ?: [];
			}

			$list = is_array($ids) ? $ids : [$ids];

			if (count($list) > 32) {
				$fields['truncated'] = true;
			}

			foreach (array_slice($list, 0, 32) as $id) {
				if ((is_int($id) || (is_string($id) && ctype_digit($id))) && (int) $id > 0) {
					$fields[$key][] = (int) $id;
				}
			}
		}

		$metadata = is_array($this->context['metadata'] ?? null) ? $this->context['metadata'] : $this->context;

		foreach (self::METRICS as $key) {
			$value = $metadata[$key] ?? null;

			if (is_int($value) || (is_float($value) && is_finite($value))) {
				$fields['metadata'][$key] = $value;
			}
		}

		return $fields;
	}
}
