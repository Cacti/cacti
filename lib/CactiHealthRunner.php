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

use Cacti\Clock\Clock;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/** @internal Supervise a single CLI worker and restart only after a failed check. */
final class CactiHealthRunner {
	/**
	 * One Cacti bootstrap per healthy batch. A worker flushes one line after
	 * each probe. Its last complete line identifies where to resume.
	 *
	 * @param list<string> $pending Registered check IDs.
	 *
	 * @return array<string, array{reason: string, observed_at: int, duration_ms: int}>
	 */
	public static function collect(array $pending): array {
		$deadline = hrtime(true) + 10000000000;
		$results  = [];

		while ($pending) {
			$start     = hrtime(true);
			$remaining = ($deadline - $start) / 1e9;
			$failure   = 'unavailable';

			if ($remaining <= 0) {
				$failure = 'budget';
			} else {
				try {
					$worker = new Process([PHP_BINARY, CACTI_PATH_CLI . '/health.php', '--worker', ...$pending]);
					$worker->setTimeout($remaining);
					$worker->setIdleTimeout(2);
					$worker->run();
					$output = $worker->getOutput();
				} catch (ProcessTimedOutException $timeout) {
					$output  = $timeout->getProcess()->getOutput();
					$failure = 'timeout';
				} catch (Throwable) {
					$output = '';
				}

				foreach (explode("\n", $output) as $line) {
					$row = json_decode($line, true);

					if (!$pending || !is_array($row) || ($row[0] ?? null) !== $pending[0] ||
						!is_string($row[1] ?? null) || !preg_match('/^[a-z][a-z0-9_]{0,47}$/D', $row[1]) ||
						!is_int($row[2] ?? null) || !is_int($row[3] ?? null)) {
						break;
					}

					$results[array_shift($pending)] = ['reason' => $row[1], 'observed_at' => $row[2], 'duration_ms' => $row[3]];
					$start += $row[3] * 1000000;
				}
			}

			if ($pending) {
				$results[array_shift($pending)] = [
					'reason'      => $failure,
					'observed_at' => Clock::get()->now()->getTimestamp(),
					'duration_ms' => max(0, (int) ((hrtime(true) - $start) / 1e6)),
				];
			}
		}

		return $results;
	}
}
