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

/** Lexical path operations. None of these resolve symlinks or check containment on disk. */
final class CactiPath {
	private const SCHEME = '~^[a-zA-Z0-9+.\-]{2,}://~';

	private static function forwardSlashes(string $path, string $separator = DIRECTORY_SEPARATOR): string {
		// A backslash can be part of a file name on Unix.
		return $separator === '/' ? $path : str_replace('\\', '/', $path);
	}

	/** @return array{string, string} Root (including any stream scheme) and remainder. */
	private static function parts(string $path, string $separator = DIRECTORY_SEPARATOR): array {
		$path = self::forwardSlashes($path, $separator);
		preg_match(self::SCHEME, $path, $match);
		$root = $match[0] ?? '';
		$tail = substr($path, strlen($root));

		if (str_starts_with($tail, '/')) {
			return [$root . '/', ltrim($tail, '/')];
		}

		if ($separator === '\\' && preg_match('~^[a-zA-Z]:(?:/|$)~', $tail)) {
			return [$root . substr($tail, 0, 2) . '/', substr($tail, 3)];
		}

		return [$root, $tail];
	}

	/** Whether a path begins at a root. An explicit separator allows inspection of paths from remote pollers. */
	public static function startsAtRoot(string $path, string $separator = DIRECTORY_SEPARATOR): bool {
		return self::parts($path, $separator)[0] !== '';
	}

	/** The root a path begins at, such as '/' or 'C:/', or '' for none. */
	public static function rootOf(string $path): string {
		[$root] = self::parts($path);

		return str_ends_with($root, '://') ? '' : $root;
	}

	private static function home(): string {
		$home = getenv('HOME') ?: getenv('USERPROFILE');

		if (!$home && getenv('HOMEDRIVE') && getenv('HOMEPATH')) {
			$home = getenv('HOMEDRIVE') . getenv('HOMEPATH');
		}

		if (!$home || str_starts_with($home, '~')) {
			throw new RuntimeException('Cannot determine the home directory.');
		}

		return self::tidy($home);
	}

	/** Resolve '~', '.' and '..' and use '/' between the parts. */
	public static function tidy(string $path): string {
		if (str_starts_with($path, '~')) {
			$path = self::home() . substr($path, 1);
		}

		[$root, $tail] = self::parts($path);
		$segments      = [];

		foreach (explode('/', $tail) as $part) {
			if ($part === '' || $part === '.') {
				continue;
			}

			if ($part === '..') {
				if ($segments && end($segments) !== '..') {
					array_pop($segments);

					continue;
				}

				if ($root !== '') {
					continue;
				}
			}

			$segments[] = $part;
		}

		return $root . implode('/', $segments);
	}

	/** Put paths one below the other; empty ones are left out. */
	public static function below(string ...$paths): string {
		$result = '';

		foreach ($paths as $path) {
			if ($path === '') {
				continue;
			}

			if ($result === '' || str_ends_with($result, '://')) {
				$result .= $path;
			} else {
				$result .= (str_ends_with($result, '/') ? '' : '/') . ltrim($path, '/');
			}
		}

		return self::tidy($result);
	}
}
