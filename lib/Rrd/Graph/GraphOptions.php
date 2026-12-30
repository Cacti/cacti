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

declare(strict_types = 1);

namespace Cacti\Rrd\Graph;

/**
 * Validates the graph options owned by the RRD graph service.
 */
final class GraphOptions {
	private const FLAG_OPTIONS = [
		'export',
		'export_csv',
		'get_error',
		'graph_nolegend',
		'graphv',
		'print_source',
	];

	private const TEXT_OPTIONS = [
		'export_filename',
		'export_realtime',
		'graph_theme',
		'output_filename',
	];

	private const IMAGE_FORMATS = ['png', 'svg+xml'];

	private const OUTPUT_FLAGS = [0, 1, 2, 3, 4, 5];

	/**
	 * Normalize the options owned by the RRD graph service while retaining
	 * extension values consumed by plugin hooks.
	 *
	 * @param array<string, mixed> $options
	 *
	 * @throws \InvalidArgumentException when a known option has an unusable value
	 *
	 * @return array<string, mixed>
	 */
	public static function resolve(array $options): array {
		foreach ($options as $name => $value) {
			// Callers have always been able to leave these unset-like; keep the value for the legacy consumers.
			if (!self::isTolerated((string) $name, $value)) {
				$options[$name] = self::validate((string) $name, $value);
			}
		}

		return $options;
	}

	/**
	 * Check one option and return the value to use. Unknown options belong to
	 * plugins and are returned unchanged.
	 *
	 * @param string $name  the option name
	 * @param mixed  $value the caller's value
	 *
	 * @throws \InvalidArgumentException when a known option has an unusable value
	 *
	 * @return mixed the accepted value
	 */
	private static function validate(string $name, mixed $value): mixed {
		if (in_array($name, self::FLAG_OPTIONS, true)) {
			if (!is_bool($value) && !is_int($value) && !is_string($value)) {
				throw new \InvalidArgumentException("The '$name' option must be a boolean, an integer or a string.");
			}

			return $value;
		}

		if (in_array($name, self::TEXT_OPTIONS, true)) {
			if (!is_string($value)) {
				throw new \InvalidArgumentException("The '$name' option must be a string.");
			}

			return $value;
		}

		switch ($name) {
			case 'image_format':
				if (!in_array($value, self::IMAGE_FORMATS, true)) {
					throw new \InvalidArgumentException("The 'image_format' option must be one of: " . implode(', ', self::IMAGE_FORMATS) . '.');
				}

				return $value;
			case 'output_flag':
				$flag = self::normalizeInteger($name, $value);

				if (!in_array($flag, self::OUTPUT_FLAGS, true)) {
					throw new \InvalidArgumentException("The 'output_flag' option must be one of: " . implode(', ', self::OUTPUT_FLAGS) . '.');
				}

				return $flag;
			case 'graph_start':
			case 'graph_end':
				return self::normalizeInteger($name, $value);
			case 'graph_height':
			case 'graph_width':
				return self::validateNumber($name, $value);
			default:
				return $value;
		}
	}

	/**
	 * Values the legacy graph code accepted and ignored: null or empty strings, non-positive
	 * sizes, and relative time expressions such as 'now-1d' for the window bounds.
	 *
	 * @param string $name  the option name
	 * @param mixed  $value the caller's value
	 *
	 * @return bool true when the value bypasses validation
	 */
	private static function isTolerated(string $name, mixed $value): bool {
		if ($value === null || $value === '') {
			return true;
		}

		if (in_array($name, ['graph_height', 'graph_width'], true)) {
			return is_numeric($value) && (float) $value <= 0;
		}

		if (in_array($name, ['graph_start', 'graph_end'], true)) {
			return is_string($value) && !is_numeric($value);
		}

		return false;
	}

	/**
	 * Accept an int, a finite float, whose fraction is dropped, or a string that
	 * holds an exact integer.
	 *
	 * @param string $name  the option name, for the exception message
	 * @param mixed  $value the value to normalize
	 *
	 * @throws \InvalidArgumentException when the value is not an exact integer
	 *
	 * @return int the integer value
	 */
	private static function normalizeInteger(string $name, mixed $value): int {
		if (is_int($value)) {
			return $value;
		}

		if ((is_float($value) && is_finite($value)) || (is_string($value) && filter_var($value, FILTER_VALIDATE_INT) !== false)) {
			return (int) $value;
		}

		throw new \InvalidArgumentException("The '$name' option must be an integer.");
	}

	/**
	 * Accept a finite number given as a number or a numeric string, unchanged.
	 *
	 * The graph builder honors a size override only when it is spelled as plain
	 * digits and otherwise falls back to the graph's own size. Returning the
	 * caller's value keeps that output; converting '150.0' or '1e2' to a number
	 * would turn an ignored override into a different --height or --width.
	 *
	 * Non-positive sizes never reach this check: isTolerated() passes them
	 * through unvalidated, as the legacy graph code did.
	 *
	 * @param string $name  the option name, for the exception message
	 * @param mixed  $value the value to check
	 *
	 * @throws \InvalidArgumentException when the value is not a finite number
	 *
	 * @return float|int|string the caller's value
	 */
	private static function validateNumber(string $name, mixed $value): int|float|string {
		if ((is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) && is_finite((float) $value)) {
			return $value;
		}

		throw new \InvalidArgumentException("The '$name' option must be a finite number.");
	}
}
