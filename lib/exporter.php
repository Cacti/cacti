<?php
declare(strict_types = 1);
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/** Use the collector identity exposed by each branch's native bootstrap. */
function cacti_exporter_poller_id(): int {
	global $config;
	$value = defined('POLLER_ID') ? constant('POLLER_ID') : ($config['poller_id'] ?? null);

	if ((!is_int($value) && (!is_string($value) || !preg_match('/^[0-9]{1,10}$/D', $value))) ||
		(int) $value < 1 || (float) $value > 2147483647) {
		return 0;
	}

	return (int) $value;
}

/** Only local CLI configuration selects endpoints; graph arguments contain no URL. */
function cacti_exporter_validate_config(array $config): bool {
	$url = $config['url'] ?? null;

	if (!is_string($url) || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url)) {
		return false;
	}
	$parts = parse_url($url);

	if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) ||
		isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) ||
		!in_array($parts['scheme'], ['http', 'https'], true) ||
		($parts['scheme'] === 'http' && (($config['allow_http'] ?? false) !== true || isset($config['bearer_env'])))) {
		return false;
	}

	return !isset($config['bearer_env']) || (is_string($config['bearer_env']) && preg_match('/^[A-Z_][A-Z0-9_]{0,127}$/D', $config['bearer_env']) === 1);
}

/** Resolve only a device owned by this collector, even if settings were copied. */
function cacti_exporter_configuration(int $host_id, string $profile, int $poller_id, string $prefix, ?callable $lookup = null): ?array {
	if ($host_id < 1 || $poller_id < 1 || !preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $profile) || !preg_match('/^[a-z_]{1,20}$/D', $prefix)) {
		return null;
	}
	$lookup ??= static fn (string $key, int $id): mixed => db_fetch_row_prepared(
		'SELECT h.poller_id, s.value FROM host AS h INNER JOIN settings AS s ON s.name = ? WHERE h.id = ?', [$key, $id]
	);
	$row = $lookup($prefix . $host_id . '_' . $profile, $host_id);

	if (!is_array($row) || !isset($row['poller_id'], $row['value']) ||
		(int) $row['poller_id'] !== $poller_id || !is_string($row['value'])) {
		return null;
	}
	$decoded = json_decode($row['value'], true);

	return is_array($decoded) && cacti_exporter_validate_config($decoded) ? $decoded : null;
}

/**
 * Private exporter addresses are intentional device endpoints, and cacti_http()
 * cannot bound the response size, so exporters use their own request. One
 * deadline covers the name lookup, connection, headers and body: the script
 * server runs one check at a time, so a slow exporter would delay every other.
 */
function cacti_exporter_fetch(array $config): ?string {
	if (!cacti_exporter_validate_config($config) || !function_exists('curl_init')) {
		return null;
	}
	$headers = ['Accept: text/plain;version=0.0.4', 'Accept-Encoding: identity', 'Connection: close'];

	if (isset($config['bearer_env'])) {
		$token = getenv($config['bearer_env']);

		if (!is_string($token) || $token === '' || strlen($token) > 8192 || preg_match('/[\x00-\x20\x7f]/', $token)) {
			return null;
		}
		$headers[] = 'Authorization: Bearer ' . $token;
	}
	$body    = '';
	$encoded = false;
	$handle  = curl_init();
	$ready   = curl_setopt_array($handle, [
		CURLOPT_URL               => $config['url'],
		CURLOPT_HTTPHEADER        => $headers,
		CURLOPT_FOLLOWLOCATION    => false,
		CURLOPT_SSL_VERIFYPEER    => true,
		CURLOPT_SSL_VERIFYHOST    => 2,
		CURLOPT_PROTOCOLS         => CURLPROTO_HTTP | CURLPROTO_HTTPS,
		CURLOPT_PROXY             => '',
		CURLOPT_NOSIGNAL          => true,
		CURLOPT_CONNECTTIMEOUT_MS => 2000,
		CURLOPT_TIMEOUT_MS        => 3000,
		CURLOPT_HEADERFUNCTION    => static function (CurlHandle $handle, string $header) use (&$encoded): int {
			if (stripos($header, 'Content-Encoding:') === 0 && strtolower(trim(substr($header, 17))) !== 'identity') {
				$encoded = true;
			}

			return strlen($header);
		},
		CURLOPT_WRITEFUNCTION     => static function (CurlHandle $handle, string $chunk) use (&$body): int {
			if (strlen($body) + strlen($chunk) > 4194304) {
				return -1;
			}
			$body .= $chunk;

			return strlen($chunk);
		},
	]);

	// curl_exec() also fails on a short body or an unfinished chunked response.
	if (!$ready || curl_exec($handle) !== true || $encoded || curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200) {
		return null;
	}

	return $body;
}

/** @return array<string, string>|null */
function cacti_exporter_labels(string $text): ?array {
	$labels = [];
	$offset = 0;

	while ($offset < strlen($text)) {
		if (count($labels) >= 64 || !preg_match('/\G\s*([a-zA-Z_][a-zA-Z0-9_]*)\s*=\s*"((?:[^"\\\\]++|\\\\[\\\\"n])*+)"\s*(?:,\s*|$)/', $text, $match, 0, $offset)) {
			return null;
		}

		if (isset($labels[$match[1]])) {
			return null;
		}
		$labels[$match[1]] = strtr($match[2], ['\\n' => "\n", '\\"' => '"', '\\\\' => '\\']);
		$offset += strlen($match[0]);
	}

	return $labels;
}

/** Parse a bounded scalar subset shared by the supported exporter contracts.
 * @return list<array{metric: string, labels: array<string, string>, value: string, timestamp: string|null}>|null
 */
function cacti_exporter_samples(string $text, array $accepted): ?array {
	if (strlen($text) > 4194304 || ($text !== '' && !str_ends_with($text, "\n"))) {
		return null;
	}
	$lines = explode("\n", $text);

	if (count($lines) > 65536) {
		return null;
	}
	$rows = [];

	foreach ($lines as $line) {
		$line = trim($line);

		if ($line === '' || $line[0] === '#') {
			continue;
		}

		if (strlen($line) > 16384) {
			return null;
		}

		if (!preg_match('/^([a-zA-Z_:][a-zA-Z0-9_:]*)/', $line, $name) || !isset($accepted[$name[1]])) {
			continue;
		}

		if (!preg_match('/^([a-zA-Z_:][a-zA-Z0-9_:]*)(?:\{(.*)\})?[\t ]+([^\t ]+)(?:[\t ]+(-?[0-9]+))?$/D', $line, $sample)) {
			return null;
		}
		$labels = cacti_exporter_labels($sample[2]);

		if ($labels === null) {
			return null;
		}
		$rows[] = ['metric' => $sample[1], 'labels' => $labels, 'value' => $sample[3], 'timestamp' => $sample[4] ?? null];
	}

	return $rows;
}

/** Normalize integer-valued samples for RRDtool without floating-point rounding. */
function cacti_exporter_integer_string(string $value, string $positive_maximum = '18446744073709551615'): ?string {
	if (strlen($value) > 16384 || !preg_match('/^[+-]?([0-9]*)(?:\.([0-9]*))?(?:[eE]([+-]?[0-9]+))?$/D', $value, $parts)) {
		return null;
	}
	$digits = $parts[1] . ($parts[2] ?? '');

	if ($digits === '') {
		return null;
	}

	if (trim($digits, '0') === '') {
		return '0';
	}
	$exponent = $parts[3] ?? '0';

	if (strlen(ltrim($exponent, '+-0')) > 5) {
		return null;
	}
	$scale = (int) $exponent - strlen($parts[2] ?? '');

	if ($scale < 0) {
		$places = -$scale;

		if ($places > strlen($digits) || trim(substr($digits, -$places), '0') !== '') {
			return null;
		}
		$digits = substr($digits, 0, -$places);
	}
	$digits = ltrim($digits, '0');

	if ($scale > 0) {
		if (strlen($digits) + $scale > 20) {
			return null;
		}
		$digits .= str_repeat('0', $scale);
	}
	$negative = str_starts_with($value, '-');
	$maximum  = $negative ? '9223372036854775808' : $positive_maximum;

	if (strlen($digits) > strlen($maximum) || (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) > 0)) {
		return null;
	}

	return ($negative ? '-' : '') . $digits;
}

/** Check the same exact integer grammar and width accepted by the protocol. */
function cacti_exporter_integer(string $value): bool {
	return cacti_exporter_integer_string($value) !== null;
}

/**
 * Write a sample as plain decimal digits, without floating-point rounding. Go
 * exporters use an exponent from 1e+06, which discovery rules do not recognize.
 */
function cacti_exporter_decimal(string $value): string {
	if (strlen($value) > 16384 || !preg_match('/^([+-]?)(?=[.]?[0-9])([0-9]*)(?:\.([0-9]*))?(?:[eE]([+-]?[0-9]+))?$/D', $value, $parts)) {
		return 'U';
	}
	$whole    = $parts[2];
	$fraction = $parts[3] ?? '';

	if (trim($whole . $fraction, '0') === '') {
		return '0';
	}
	$written = ltrim($parts[4] ?? '0', '+');

	if (strlen(ltrim($written, '-0')) > 5) {
		return str_starts_with($written, '-') ? '0' : 'U';
	}
	$exponent = (int) $written;

	// Position of the first significant digit. No collected quantity needs a wider
	// range, and the limit keeps the result short.
	$digits    = $whole . $fraction;
	$magnitude = strlen($whole) + $exponent - (strlen($digits) - strlen(ltrim($digits, '0'))) - 1;

	if ($magnitude > 40) {
		return 'U';
	}

	if ($magnitude < -40) {
		return '0';
	}

	if ($exponent > 0) {
		$fraction = str_pad($fraction, $exponent, '0');
		$whole .= substr($fraction, 0, $exponent);
		$fraction = substr($fraction, $exponent);
	} elseif ($exponent < 0) {
		$whole    = str_pad($whole, -$exponent, '0', STR_PAD_LEFT);
		$fraction = substr($whole, $exponent) . $fraction;
		$whole    = substr($whole, 0, $exponent);
	}
	$whole = ltrim($whole, '0');

	return ($parts[1] === '-' ? '-' : '') . ($whole === '' ? '0' : $whole) . ($fraction === '' ? '' : '.' . $fraction);
}

/** Return a plain decimal, or U for negative, malformed and out-of-range samples. */
function cacti_exporter_nonnegative(string $value): string {
	$decimal = cacti_exporter_decimal($value);

	return str_starts_with($decimal, '-') ? 'U' : $decimal;
}

/**
 * One exporter snapshot serves all fields/components for five seconds. Fetching a
 * full response for every data source would otherwise issue 168 requests for
 * eight GPUs and 21 fields. Cache failures too; never retain a failed renewal.
 */
class CactiExporterSnapshots {
	private array $cache = [];
	private Closure $configuration;
	private Closure $fetch;
	private Closure $parse;
	private Closure $profiles;

	public function __construct(callable $configuration, callable $fetch, callable $parse, callable $profiles) {
		$this->configuration = Closure::fromCallable($configuration);
		$this->fetch         = Closure::fromCallable($fetch);
		$this->parse         = Closure::fromCallable($parse);
		$this->profiles      = Closure::fromCallable($profiles);
	}

	/** @return array<string, array<string, string>> */
	public function read(int $host_id, string $profile, ?float $now = null): array {
		if ($host_id < 1 || !isset(($this->profiles)()[$profile])) {
			return [];
		}
		$now ??= hrtime(true) / 1000000000;
		$key = $host_id . ':' . $profile;

		if (isset($this->cache[$key]) && $now < $this->cache[$key]['expires']) {
			return $this->cache[$key]['rows'];
		}
		unset($this->cache[$key]);

		if (count($this->cache) >= 8) {
			array_shift($this->cache);
		}
		$config            = ($this->configuration)($host_id, $profile);
		$raw               = is_array($config) && cacti_exporter_validate_config($config) ? ($this->fetch)($config) : null;
		$rows              = is_string($raw) ? ($this->parse)($raw, $profile) : [];
		$this->cache[$key] = ['expires' => $now + 5.0, 'rows' => $rows];

		return $rows;
	}
}

/** Dispatch the native script-server indexed-query protocol without URL arguments. */
function cacti_exporter_query(int $host_id, string $profile, string $cmd, string $field, string $index, callable $reader, array $profiles): mixed {
	if (!isset($profiles[$profile]) || !in_array($cmd, ['index', 'num_indexes', 'query', 'get'], true)) {
		return $cmd === 'get' ? 'U' : '';
	}
	$fields = array_merge($profiles[$profile]['metadata_fields'] ?? ['index', 'identity', 'uuid', 'name'], array_keys($profiles[$profile]['fields']));

	if (($cmd === 'query' || $cmd === 'get') && !in_array($field, $fields, true)) {
		return $cmd === 'get' ? 'U' : '';
	}

	if ($cmd === 'get' && !preg_match('/^[a-f0-9]{64}$/D', $index)) {
		return 'U';
	}
	$rows = $reader($host_id, $profile);

	if ($cmd === 'num_indexes') {
		return count($rows);
	}

	if ($cmd === 'get') {
		return $rows[$index][$field] ?? 'U';
	}

	foreach ($rows as $key => $row) {
		print $key . ($cmd === 'query' ? '!' . ($row[$field] ?? 'U') : '') . PHP_EOL;
	}

	return '';
}

/** Serialize the stored bytes before touching settings.value (VARCHAR4096). */
function cacti_exporter_serialize_config(array $config): ?string {
	try {
		$value = json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
	} catch (JsonException $error) {
		return null;
	}

	return strlen($value) <= 4096 ? $value : null;
}

/**
 * Persist one local setup setting with verified readback on the same connection.
 * A caller-owned transaction remains owned by that caller after a savepoint.
 */
function cacti_exporter_write_setting(string $name, ?string $value, ?PDO $connection = null): bool {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	if (!preg_match('/^[a-z][a-z0-9_]{0,49}$/D', $name) || ($value !== null && strlen($value) > 4096)) {
		return false;
	}
	$connection ??= $database_sessions["$database_hostname:$database_port:$database_default"] ?? null;

	if (!$connection instanceof PDO) {
		return false;
	}
	$owned     = !$connection->inTransaction();
	$savepoint = 'cacti_exporter_' . bin2hex(random_bytes(8));
	$started   = false;

	try {
		if ($owned ? !$connection->beginTransaction() : $connection->exec('SAVEPOINT ' . $savepoint) === false) {
			return false;
		}
		$started = true;
		// Lock this key and retain the table's metadata lock through verification.
		$lock = $connection->prepare('SELECT value FROM settings WHERE name = ? FOR UPDATE');

		if ($lock === false || !$lock->execute([$name])) {
			throw new RuntimeException('Cannot lock exporter setting.');
		}
		$lock->fetch(PDO::FETCH_ASSOC);

		if ($lock->errorCode() !== '00000') {
			throw new RuntimeException('Exporter setting lock read failed.');
		}
		$definition = $connection->query('SHOW CREATE TABLE settings');
		$table      = $definition === false ? false : $definition->fetch(PDO::FETCH_NUM);

		if (!is_array($table) || !is_string($table[1] ?? null) || preg_match('/^CREATE TEMPORARY TABLE/i', $table[1]) || !preg_match('/\bENGINE=InnoDB\b/i', $table[1])) {
			throw new RuntimeException('Transactional settings table required.');
		}
		$sql   = $value === null ? 'DELETE FROM settings WHERE name = ?' : 'INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)';
		$write = $connection->prepare($sql);

		if ($write === false || !$write->execute($value === null ? [$name] : [$name, $value])) {
			throw new RuntimeException('Exporter setting write failed.');
		}
		$read = $connection->prepare('SELECT value FROM settings WHERE name = ?');

		if ($read === false || !$read->execute([$name])) {
			throw new RuntimeException('Exporter setting readback failed.');
		}
		$stored = $read->fetch(PDO::FETCH_ASSOC);

		if ($read->errorCode() !== '00000') {
			throw new RuntimeException('Exporter setting readback failed.');
		}

		if ($value === null ? $stored !== false : (!is_array($stored) || ($stored['value'] ?? null) !== $value)) {
			throw new RuntimeException('Exporter setting readback mismatch.');
		}

		if ($owned ? !$connection->commit() : $connection->exec('RELEASE SAVEPOINT ' . $savepoint) === false) {
			throw new RuntimeException('Exporter setting commit failed.');
		}

		return true;
	} catch (Throwable $error) {
		try {
			if ($started && $connection->inTransaction()) {
				if ($owned) {
					$connection->rollBack();
				} else {
					$connection->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
					$connection->exec('RELEASE SAVEPOINT ' . $savepoint);
				}
			}
		} catch (Throwable $cleanup_error) {
			cacti_log('ERROR: Exporter setting rollback failed; check local database state.', false, 'SYSTEM');
		}

		return false;
	}
}
