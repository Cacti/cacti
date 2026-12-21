<?php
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

require_once __DIR__ . '/rrd.php';
require_once __DIR__ . '/boost.php';

/** Samples are keyed by the timestamp ending each consolidated interval. */
final readonly class CactiRRDFetchResult {
	/**
	 * @param array<string, array<int, float|null>> $series Named samples. Null represents an unknown value.
	 */
	public function __construct(
		public int $local_data_id,
		public int $requested_start,
		public int $requested_end,
		public int $resolution,
		public string $cf,
		public ?string $error = null,
		public array $series = [],
		public ?int $start_time = null,
		public ?int $end_time = null,
		public ?int $step = null,
		public int $observed = 0,
		public ?int $expected = null
	) {
	}
}

/** RRDtool metadata without the filename. */
final readonly class CactiRRDInfoResult {
	/**
	 * @param array<string, array<string, mixed>> $ds  Data sources keyed by name.
	 * @param array<int, array<string, mixed>>    $rra Archive definitions keyed by index.
	 */
	public function __construct(
		public int $local_data_id,
		public ?string $error = null,
		public ?int $step = null,
		public ?int $last_update = null,
		public array $ds = [],
		public array $rra = []
	) {
	}
}

/** Keep counters as strings so a 64-bit raw value never passes through a float. */
final readonly class CactiRRDLastUpdateResult {
	/**
	 * @param array<string, numeric-string|null> $values Raw input at the most recent update.
	 */
	public function __construct(
		public int $local_data_id,
		public ?string $error = null,
		public ?int $timestamp = null,
		public array $values = []
	) {
	}
}

/** @internal Share file resolution, read limits and decoding across Cacti readers. */
trait CactiRRDReader {
	private const MAX_SAMPLES = 100000;
	private const MAX_BYTES   = 8388608;

	/** @var array<int, int> Profile resolutions for this reader's single time window. */
	private array $resolutions = [];

	private static function validWindow(int $start, int $end, int $resolution, string $cf): bool {
		return $start > 0 && $end > $start && $resolution >= 0 && in_array($cf, ['AVERAGE', 'MIN', 'MAX', 'LAST'], true);
	}

	/** Fail closed if the legacy helper cached a path before the source moved. */
	private static function metadata(int $id, string $path, mixed $pipe): CactiRRDInfoResult {
		if (get_data_source_path($id, true) !== $path) {
			return new CactiRRDInfoResult($id, 'read_failed');
		}

		$info = rrdtool_function_info($id, $pipe);

		if (!is_array($info) || empty($info['ds']) || empty($info['rra']) ||
			!isset($info['step'], $info['last_update']) || (int) $info['step'] < 1) {
			return new CactiRRDInfoResult($id, 'read_failed');
		}

		return new CactiRRDInfoResult($id, null, (int) $info['step'], (int) $info['last_update'], $info['ds'], $info['rra']);
	}

	/**
	 * Load source identities together. An identity never grants access by itself.
	 *
	 * @param non-empty-list<int> $ids Local data source IDs.
	 *
	 * @return array<int, array<string, mixed>>|false
	 */
	private static function sources(array $ids): array|false {
		$marks = implode(', ', array_fill(0, count($ids), '?'));
		$rows  = db_fetch_assoc_prepared("SELECT dl.id, dl.host_id, h.poller_id, dtd.data_source_path, dtd.data_source_profile_id, COUNT(dtr.id) AS width
			FROM data_local AS dl
			LEFT JOIN host AS h ON h.id = dl.host_id
			LEFT JOIN data_template_data AS dtd ON dtd.local_data_id = dl.id
			LEFT JOIN data_template_rrd AS dtr ON dtr.local_data_id = dl.id
			WHERE dl.id IN ($marks)
			GROUP BY dl.id, dl.host_id, h.poller_id, dtd.data_source_path, dtd.data_source_profile_id", $ids);

		return is_array($rows) ? array_column($rows, null, 'id') : false;
	}

	/**
	 * @param array<int, array<string, mixed>>|false $sources Source identities.
	 * @param ?int                                   $user    Cacti user, or null to read as this collector.
	 *
	 * @return array{string, ?string} The resolved path or a stable error code.
	 */
	private function resolve(int $id, array|false $sources, ?int $user, bool $flush, mixed $pipe): array {
		if (!isset($sources[$id])) {
			return ['', $sources === false ? 'read_failed' : 'not_found'];
		}

		$row  = $sources[$id];
		$host = (int) $row['host_id'];

		// A page always acts for a user. Only a command line job may read as the collector.
		// Zero is refused because the permission functions take it for the signed-in user.
		$allowed = $user === null ? CACTI_CLI : $user > 0 && ($host <= 0 || $this->deviceAllowed($host, $user));

		if (!$allowed) {
			return ['', 'access_denied'];
		}

		if ($host > 0 && !$row['poller_id']) {
			return ['', 'access_denied'];
		}

		if (POLLER_ID > 1 && (int) $row['poller_id'] !== POLLER_ID) {
			return ['', 'wrong_collector'];
		}

		$proxy = read_config_option('storage_location') && empty($GLOBALS['config']['local_storage']);

		// A remote daemon or inherited RRDCached address can flush before a read.
		if (!$flush && ($proxy || getenv('RRDCACHED_ADDRESS'))) {
			return ['', 'non_flushing_unavailable'];
		}

		// get_data_source_path() can generate and persist a replacement. Reads must not do that.
		$path = (string) $row['data_source_path'];

		if ($path === '') {
			return ['', 'missing_file'];
		}

		$path = str_contains($path, '/') ? str_replace('<path_rra>/', CACTI_PATH_RRA . '/', $path) : CACTI_PATH_RRA . '/' . $path;

		if (!data_source_path_is_clean($path) || !data_source_path_is_allowed($path)) {
			return ['', 'read_failed'];
		}

		if ($flush) {
			boost_fetch_cache_check($id, $pipe);
		}

		if (!$proxy && !is_file($path)) {
			return ['', 'missing_file'];
		}

		return [$path, null];
	}

	/**
	 * @param array{int, int, int, int, string}      $request Source, start, end, resolution and CF.
	 * @param array<int, array<string, mixed>>|false $sources Source identities.
	 * @param ?int                                   $user    Cacti user, or null to read as this collector.
	 */
	private function read(array $request, array|false $sources, ?int $user, bool $flush, mixed $pipe): CactiRRDFetchResult {
		[$id, $start, $end, $resolution, $cf] = $request;
		[$path, $error]                       = $this->resolve($id, $sources, $user, $flush, $pipe);

		if ($error !== null) {
			return new CactiRRDFetchResult(...$request, error: $error);
		}

		// A requested resolution is only a hint. For windows too large at one
		// second per row, bound the reply using the file's real base step and width.
		$duration = $end - $start;
		$width    = (int) ($sources[$id]['width'] ?? 0);

		if (!$width || $duration >= intdiv(self::MAX_SAMPLES, $width)) {
			$info = self::metadata($id, $path, $pipe);

			if (!$info->step) {
				return new CactiRRDFetchResult(...$request, error: 'read_failed');
			}

			// Allow for alignment at both ends and the trailing RRDtool row.
			if (intdiv($duration, $info->step) > intdiv(self::MAX_SAMPLES, count($info->ds)) - 2) {
				return new CactiRRDFetchResult(...$request, error: 'limit_exceeded');
			}
		}

		// The legacy fetch always runs Boost and represents several failures as [].
		// Keep its resolution choice, transport, parser and upper endpoint.
		if ($resolution === 0) {
			$profile = (int) ($sources[$id]['data_source_profile_id'] ?? 0);

			if (!isset($this->resolutions[$profile])) {
				$this->resolutions[$profile] = rrdtool_function_get_resstep($id, $start, $end);
			}

			$resolution = $this->resolutions[$profile];
		}

		$command = ['fetch', $path, $cf, '-s', (string) $start, '-e', (string) $end];

		if ($resolution > 0) {
			$command[] = '-r';
			$command[] = (string) $resolution;
		}

		$output = $this->fetchOutput($command, $pipe);

		if (!is_string($output) || !preg_match('/^\s*([\w \t-]+)\r?\n\s*\d+:/', $output, $header)) {
			return new CactiRRDFetchResult(...$request, error: 'read_failed');
		}

		$width = count(preg_split('/\s+/', trim($header[1])) ?: []);

		if (strlen($output) > self::MAX_BYTES || substr_count($output, ':') * $width > self::MAX_SAMPLES) {
			return new CactiRRDFetchResult(...$request, error: 'limit_exceeded');
		}

		$parsed   = rrdtool_parse_fetch_output($output, PHP_INT_MAX, true);
		$series   = [];
		$rows     = substr_count($output, ':');
		$interval = (int) ($parsed['timestamp']['step'] ?? 0);

		if (count($parsed['values'] ?? []) !== $width || count(array_unique($parsed['data_source_names'])) !== $width) {
			return new CactiRRDFetchResult(...$request, error: 'read_failed');
		}

		foreach ($parsed['data_source_names'] as $index => $name) {
			if (count($parsed['values'][$index] ?? []) !== $rows) {
				return new CactiRRDFetchResult(...$request, error: 'read_failed');
			}

			$series[$name] = [];
			$previous      = null;

			foreach ($parsed['values'][$index] as $timestamp => $value) {
				if ($previous !== null && ($timestamp <= $previous || ($timestamp - $previous) % $interval !== 0)) {
					return new CactiRRDFetchResult(...$request, error: 'read_failed');
				}

				$previous = $timestamp;

				if ($timestamp > $start && $timestamp <= $end) {
					$series[$name][(int) $timestamp] = $value === 'U' ? null : (float) $value;
				}
			}
		}

		$first    = $series[$parsed['data_source_names'][0]];
		$observed = count($first);
		$step     = $observed > 1 ? $interval : null;

		return new CactiRRDFetchResult(...$request, series: $series, start_time: array_key_first($first),
			end_time: array_key_last($first), step: $step, observed: $observed,
			expected: $step ? intdiv($end, $step) - intdiv($start, $step) : null);
	}
}

/**
 * Read a local data source for a Cacti user, within this collector's scope.
 *
 * Each method checks that the user may see the device. The caller checks access
 * to its own page and to a graph. The error of a result is one of invalid_request,
 * not_found, access_denied, wrong_collector, missing_file,
 * non_flushing_unavailable, read_failed and limit_exceeded.
 */
final class CactiRRD {
	use CactiRRDReader;

	/**
	 * The user of the current session for the RRD readers and checks. Only a
	 * command without a session identity may read as the collector (null); a
	 * web request without one, or with an identity that is not an integer, is 0.
	 *
	 * @internal Shared by CactiRRDBulk and CactiRRDHealth.
	 */
	public static function sessionUser(): ?int {
		if (!array_key_exists(SESS_USER_ID, $_SESSION ?? [])) {
			return CACTI_CLI ? null : 0;
		}

		$id = $_SESSION[SESS_USER_ID];

		return is_int($id) || is_string($id) ? (int) filter_var($id, FILTER_VALIDATE_INT) : 0;
	}

	private function deviceAllowed(int $host, int $user): bool {
		return is_device_allowed($host, $user);
	}

	/** @param list<string> $command RRDtool fetch arguments. */
	private function fetchOutput(array $command, mixed $pipe): mixed {
		return rrdtool_execute($command, false, RRDTOOL_OUTPUT_STDOUT, $pipe);
	}

	/**
	 * Fetch samples ending in (start_time, end_time]. An empty series is a successful read.
	 *
	 * @param int    $local_data_id Local data source ID, never a path.
	 * @param ?int   $user_id       User whose device permissions apply, or null for a command line job reading as the collector.
	 * @param int    $start_time    Exclusive Unix timestamp in seconds.
	 * @param int    $end_time      Inclusive Unix timestamp in seconds.
	 * @param int    $resolution    Requested step in seconds, or zero for Cacti's profile selection.
	 * @param string $cf            AVERAGE, MIN, MAX or LAST.
	 * @param bool   $flush         Allow the same on-demand Boost processing as a graph fetch.
	 * @param mixed  $rrdtool_pipe  Optional caller-owned Cacti RRDtool handle.
	 *
	 * @return CactiRRDFetchResult Check error before using series.
	 */
	public static function fetch(int $local_data_id, ?int $user_id, int $start_time, int $end_time, int $resolution = 0,
		string $cf = 'AVERAGE', bool $flush = true, mixed $rrdtool_pipe = null): CactiRRDFetchResult {
		$request = [$local_data_id, $start_time, $end_time, $resolution, $cf];

		if ($local_data_id <= 0 || !self::validWindow($start_time, $end_time, $resolution, $cf)) {
			return new CactiRRDFetchResult(...$request, error: 'invalid_request');
		}

		try {
			$sources = self::sources([$local_data_id]);

			return (new self())->read($request, $sources, $user_id, $flush, $rrdtool_pipe);
		} catch (Exception) {
			return new CactiRRDFetchResult(...$request, error: 'read_failed');
		}
	}

	/**
	 * Read the file's base step, last update, data sources and archives.
	 *
	 * @param int   $local_data_id Local data source ID.
	 * @param ?int  $user_id       User whose device permissions apply, or null for a command line job reading as the collector.
	 * @param bool  $flush         Allow pending Boost updates before reading metadata.
	 * @param mixed $rrdtool_pipe  Optional caller-owned Cacti RRDtool handle.
	 *
	 * @return CactiRRDInfoResult The metadata or an error code.
	 */
	public static function info(int $local_data_id, ?int $user_id, bool $flush = false, mixed $rrdtool_pipe = null): CactiRRDInfoResult {
		if ($local_data_id <= 0) {
			return new CactiRRDInfoResult($local_data_id, 'invalid_request');
		}

		try {
			$sources        = self::sources([$local_data_id]);
			[$path, $error] = (new self())->resolve($local_data_id, $sources, $user_id, $flush, $rrdtool_pipe);

			if ($error !== null) {
				return new CactiRRDInfoResult($local_data_id, $error);
			}

			return self::metadata($local_data_id, $path, $rrdtool_pipe);
		} catch (Exception) {
			return new CactiRRDInfoResult($local_data_id, 'read_failed');
		}
	}

	/**
	 * Read the last raw input, before rate conversion and archive consolidation.
	 *
	 * @param int   $local_data_id Local data source ID.
	 * @param ?int  $user_id       User whose device permissions apply, or null for a command line job reading as the collector.
	 * @param bool  $flush         Allow pending Boost updates before reading metadata.
	 * @param mixed $rrdtool_pipe  Optional caller-owned Cacti RRDtool handle.
	 *
	 * @return CactiRRDLastUpdateResult The last update with one raw value per name, or an error code.
	 */
	public static function lastUpdate(int $local_data_id, ?int $user_id, bool $flush = false, mixed $rrdtool_pipe = null): CactiRRDLastUpdateResult {
		$info   = self::info($local_data_id, $user_id, $flush, $rrdtool_pipe);
		$values = [];

		foreach ($info->ds as $name => $ds) {
			$raw           = $ds['last_ds'] ?? null;
			$values[$name] = is_string($raw) && is_numeric($raw) ? $raw : null;
		}

		return new CactiRRDLastUpdateResult($local_data_id, $info->error, $info->last_update, $values);
	}
}
