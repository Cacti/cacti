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

require_once __DIR__ . '/graph_variables.php';

/** Statistics of previously authorized, consolidated RRD samples. No I/O. */
final readonly class CactiRRDStatistics {
	private const MAX_SAMPLES = 100000;
	private const MAX_SERIES  = 128;

	/**
	 * @param array<int, float|null> $percentiles Values keyed by requested integer percentile.
	 */
	private function __construct(
		public ?int $expected,
		public int $observed,
		public int $known,
		public ?float $coverage,
		public ?float $minimum,
		public ?float $maximum,
		public ?float $mean,
		public ?float $median,
		public ?float $stddev,
		public array $percentiles
	) {
	}

	/**
	 * Summarize one named series in (start_time, end_time].
	 *
	 * @param array<mixed> $samples     Unix timestamps mapped to finite floats, integers or null.
	 * @param int|null     $step        Observed interval in seconds, unknown for zero or one sample.
	 * @param int          $start_time  Exclusive Unix timestamp in seconds.
	 * @param int          $end_time    Inclusive Unix timestamp in seconds.
	 * @param array<mixed> $percentiles Integer ranks from 1 to 99.
	 *
	 * @return self Known / expected coverage, population deviation and unrounded values.
	 *
	 * @throws InvalidArgumentException For invalid windows, samples, steps or ranks.
	 * @throws LengthException          For more than 100,000 samples.
	 * @throws OverflowException        For non-finite arithmetic.
	 */
	public static function summarize(array $samples, ?int $step, int $start_time, int $end_time, array $percentiles = [95]): self {
		if ($start_time < 0 || $end_time <= $start_time || ($step === null ? count($samples) > 1 : $step <= 0)) {
			throw new InvalidArgumentException('Supply a nonempty window and the actual sample interval.');
		}

		if (count($samples) > self::MAX_SAMPLES) {
			throw new LengthException('Too many RRD samples.');
		}

		if (count($percentiles) > 99) {
			throw new InvalidArgumentException('Specify at most 99 percentiles.');
		}

		$ranks = [];

		foreach ($percentiles as $rank) {
			if (!is_int($rank) || $rank < 1 || $rank > 99) {
				throw new InvalidArgumentException('Percentiles must be integers between 1 and 99.');
			}

			$ranks[$rank] = null;
		}

		$expected = $step === null ? null : intdiv($end_time, $step) - intdiv($start_time, $step);
		$observed = 0;
		$values   = [];

		foreach ($samples as $timestamp => $sample) {
			self::validate($timestamp, $sample, $step);

			if ($timestamp > $start_time && $timestamp <= $end_time) {
				$observed++;

				if ($sample !== null) {
					$values[] = (float) $sample;
				}
			}
		}

		$known    = count($values);
		$coverage = $expected ? $known / $expected : null;

		if (!$known) {
			return new self($expected, $observed, 0, $coverage, null, null, null, null, null, $ranks);
		}

		// Keep the same order and rank convention as cacti_stats_calc(), sorting only once.
		rsort($values, SORT_NUMERIC);

		foreach (array_keys($ranks) as $rank) {
			$ranks[$rank] = $values[cacti_percentile_index($known, $rank)];
		}

		$middle = intdiv($known, 2);
		$median = $known % 2 ? $values[$middle] : $values[$middle - 1] / 2 + $values[$middle] / 2;
		$mean   = array_sum($values) / $known;
		$square = 0.0;

		foreach ($values as $value) {
			$square += ($value - $mean) ** 2;
		}

		if (!is_finite($square)) {
			throw new OverflowException('RRD statistics exceed the floating point range.');
		}

		return new self($expected, $observed, $known, $coverage, $values[$known - 1], $values[0],
			$mean, $median, sqrt($square / $known), $ranks);
	}

	/**
	 * Sum aligned series before ranking. A missing row omits the timestamp, while
	 * an explicit null makes an otherwise complete timestamp unknown.
	 *
	 * @param array<mixed> $series      Each entry has a samples map and its observed step in seconds.
	 * @param int          $start_time  Exclusive Unix timestamp in seconds.
	 * @param int          $end_time    Inclusive Unix timestamp in seconds.
	 * @param array<mixed> $percentiles Integer ranks from 1 to 99.
	 *
	 * @return self Statistics of the complete timestamp sums.
	 *
	 * @throws InvalidArgumentException For missing, incompatible or invalid inputs.
	 * @throws LengthException          For more than 128 series or 100,000 input samples in total.
	 * @throws OverflowException        For non-finite arithmetic.
	 */
	public static function summarizeSum(array $series, int $start_time, int $end_time, array $percentiles = [95]): self {
		if (count($series) < 2) {
			throw new InvalidArgumentException('Supply at least two series to sum.');
		}

		if (count($series) > self::MAX_SERIES) {
			throw new LengthException('Too many RRD series.');
		}

		$total = null;
		$step  = null;
		$size  = 0;

		foreach ($series as $item) {
			if (!is_array($item) || !is_array($item['samples'] ?? null) || !is_int($item['step'] ?? null)
				|| $item['step'] <= 0 || ($step !== null && $item['step'] !== $step)) {
				throw new InvalidArgumentException('Supply series with the same known positive step.');
			}

			$step = $item['step'];
			$size += count($item['samples']);

			if ($size > self::MAX_SAMPLES) {
				throw new LengthException('Too many RRD samples.');
			}

			// Intersect as we go. Never expand gaps into an array the size of the requested window.
			$next = [];

			foreach ($item['samples'] as $time => $value) {
				self::validate($time, $value, $step);

				if ($time <= $start_time || $time > $end_time || ($total !== null && !array_key_exists($time, $total))) {
					continue;
				}

				$previous    = $total    === null ? 0.0 : $total[$time];
				$next[$time] = $previous === null || $value === null ? null : $previous + $value;

				if ($next[$time] !== null && !is_finite($next[$time])) {
					throw new OverflowException('The RRD sample sum exceeds the floating point range.');
				}
			}

			$total = $next;
		}

		return self::summarize($total, $step, $start_time, $end_time, $percentiles);
	}

	/** Validate even rows which do not contribute to the intersection. */
	private static function validate(mixed $time, mixed $value, ?int $step): void {
		if (!is_int($time) || $time < 0 || ($step !== null && $time % $step !== 0)) {
			throw new InvalidArgumentException('Sample timestamps must be nonnegative and aligned to the step.');
		}

		if ($value !== null && ((!is_int($value) && !is_float($value)) || !is_finite($value))) {
			throw new InvalidArgumentException('Samples must be finite numbers or null.');
		}
	}
}
