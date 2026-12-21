<?php
declare(strict_types = 1);
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once __DIR__ . '/CactiRRD.php';

/** A serial, request-scoped reader for Cacti dashboards and reports. */
final class CactiRRDBulk {
	use CactiRRDReader;

	private const CHUNK_SIZE = 64;
	private const MAX_IDS    = 10000;

	/** @var array<int, bool> Device permissions for the current metadata chunk. */
	private array $allowed = [];
	private mixed $pipe    = null;
	private float $deadline;

	private function __construct(private readonly ?int $user, private readonly ?int $session) {
	}

	/**
	 * Read each distinct ID once in first-seen order. One reader owns the pipe.
	 *
	 * @param array<mixed>           $local_data_ids Up to 10,000 local IDs, including duplicates.
	 * @param ?int                   $user_id        Viewer or report owner, null only for a collector CLI job.
	 * @param int                    $start_time     Exclusive Unix start in seconds.
	 * @param int                    $end_time       Inclusive Unix end in seconds.
	 * @param int                    $resolution     Requested step or zero for profile selection.
	 * @param string                 $cf             AVERAGE, MAX, MIN or LAST.
	 * @param bool                   $flush          Allow pending Boost updates on authorized sources.
	 * @param int                    $timeout_ms     Elapsed budget from first iteration, 1 to 120,000 ms.
	 * @param (callable():bool)|null $cancelled      Return true to cancel the remainder.
	 *
	 * @return Generator<int, CactiRRDFetchResult> Per-source results keyed by local ID.
	 *
	 * @throws InvalidArgumentException For non-integer IDs or invalid budget.
	 * @throws LengthException          When the input exceeds 10,000 IDs.
	 */
	public static function fetchMany(array $local_data_ids, ?int $user_id, int $start_time, int $end_time, int $resolution = 0,
		string $cf = 'AVERAGE', bool $flush = true, int $timeout_ms = 30000, ?callable $cancelled = null): Generator {
		if (count($local_data_ids) > self::MAX_IDS) {
			throw new LengthException('Too many local data source IDs.');
		}

		if ($timeout_ms < 1 || $timeout_ms > 120000) {
			throw new InvalidArgumentException('The read budget must be between 1 and 120000 milliseconds.');
		}

		$ids = [];

		foreach ($local_data_ids as $id) {
			if (!is_int($id)) {
				throw new InvalidArgumentException('Local data source IDs must be integers.');
			}

			$ids[$id] = $id;
		}

		// Capture the caller before the generator can be passed to another session.
		$reader = new self($user_id, self::sessionUser());

		return $reader->iterate(array_values($ids), $start_time, $end_time, $resolution, $cf, $flush, $timeout_ms, $cancelled);
	}

	/** Only a command without a session identity may read as the collector. */
	private static function sessionUser(): ?int {
		if (!array_key_exists(SESS_USER_ID, $_SESSION ?? [])) {
			return CACTI_CLI ? null : 0;
		}

		$id = $_SESSION[SESS_USER_ID];

		return is_int($id) || is_string($id) ? (int) filter_var($id, FILTER_VALIDATE_INT) : 0;
	}

	/**
	 * @param list<int>              $ids
	 * @param (callable():bool)|null $cancelled
	 *
	 * @return Generator<int, CactiRRDFetchResult>
	 */
	private function iterate(array $ids, int $start, int $end, int $resolution, string $cf, bool $flush, int $timeout_ms, ?callable $cancelled): Generator {
		$this->deadline = hrtime(true) / 1e9 + $timeout_ms / 1000;
		$stop           = self::validWindow($start, $end, $resolution, $cf) ? null : 'invalid_request';

		try {
			foreach (array_chunk($ids, self::CHUNK_SIZE) as $chunk) {
				$sources = null;

				foreach ($chunk as $id) {
					$request = [$id, $start, $end, $resolution, $cf];

					if ($stop === null) {
						if ($cancelled !== null && $cancelled()) {
							$stop = 'cancelled';
						} elseif (self::sessionUser() !== $this->session) {
							$stop = 'context_changed';
						} elseif ($this->session !== null && $this->session !== $this->user) {
							$stop = 'access_denied';
						} elseif (hrtime(true) / 1e9 >= $this->deadline) {
							$stop = 'deadline_exceeded';
						}

						if ($stop !== null) {
							$this->close();
						}
					}

					if ($stop !== null || $id <= 0) {
						yield $id => new CactiRRDFetchResult(...$request, error: $stop ?? 'invalid_request');

						continue;
					}

					$failed = false;

					try {
						if ($sources === null) {
							// A failed metadata lookup must not be retried for every ID.
							$sources = false;
							$sources = $this->load($chunk);
						}

						$result = $this->read($request, $sources, $this->user, $flush, $this->pipe);
					} catch (Throwable $e) {
						$failed = true;
						$result = new CactiRRDFetchResult(...$request, error: 'read_failed');

						cacti_log(sprintf('ERROR: RRD bulk read of Data Source %d failed: %s', $id, $e->getMessage()), false, 'RRD');
					} finally {
						// After an error the RRDtool process may be mid-reply, so the next read starts a new one.
						if ($failed) {
							$this->close();
						}
					}

					// A read that finished is kept. Only a read that failed once the
					// budget ran out is reported as a timeout, and the rest are skipped.
					if (hrtime(true) / 1e9 >= $this->deadline) {
						if ($result->error === 'read_failed') {
							$result = new CactiRRDFetchResult(...$request, error: 'timeout');
						}

						$stop = 'deadline_exceeded';
						$this->close();
					}

					yield $id => $result;
				}
			}
		} finally {
			$this->close();
		}
	}

	private function close(): void {
		if ($this->pipe) {
			rrd_close($this->pipe);
			$this->pipe = null;
		}
	}

	/**
	 * Use the same policy query as is_device_allowed(), restricted to this chunk.
	 *
	 * @param non-empty-list<int> $ids
	 *
	 * @return array<int, array<string, mixed>>|false
	 */
	private function load(array $ids): array|false {
		$sources       = self::sources($ids);
		$this->allowed = [];

		if ($sources && $this->user > 0) {
			$hosts         = array_unique(array_map('intval', array_column($sources, 'host_id')));
			$rows          = -1;
			$devices       = get_allowed_devices('h.id IN (' . implode(',', $hosts) . ')', '', '', $rows, $this->user);
			$this->allowed = array_fill_keys(array_column($devices, 'id'), true);
		}

		return $sources;
	}

	private function deviceAllowed(int $host, int $user): bool {
		return $this->user === $user && isset($this->allowed[$host]);
	}

	/** @param list<string> $command Validated fetch arguments. */
	private function fetchOutput(array $command, mixed $pipe): mixed {
		// Open lazily, only after file resolution and permission checks.
		if ($pipe === null) {
			$this->pipe = rrd_init(false);
		}

		$remaining = $this->deadline - hrtime(true) / 1e9;

		$line = rrdtool_build_command($command);

		if (!$this->pipe || $remaining <= 0 || $line === false) {
			return false;
		}

		if (!rrdtool_is_process($this->pipe)) {
			return rrdtool_execute($line, false, RRDTOOL_OUTPUT_STDOUT, $this->pipe);
		}

		// The public execute wrapper uses a fixed 60 seconds for every command.
		cacti_session_close();
		$result = rrdtool_process_command($this->pipe, rrd_strip_control_chars($line), min(60.0, $remaining));

		return rrdtool_format_result($result, RRDTOOL_OUTPUT_STDOUT);
	}
}
