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

		/* A UNC path (//server/share) is a root of its own; the share cannot be climbed out of with '..'.
		 * The device prefixes //?/ and //./ take the same form. A bare //server is the server root. */
		if ($separator === '\\' && $root === '' && preg_match('~^//([^/]+)(?:/([^/]+))?(?:/|$)~', $tail, $unc)) {
			$unc_root = '//' . $unc[1] . '/' . (isset($unc[2]) ? $unc[2] . '/' : '');

			return [$unc_root, ltrim(substr($tail, strlen($unc[0])), '/')];
		}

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

	/**
	 * The home directory of the current user, from the environment or else the password database.
	 *
	 * @throws RuntimeException when no usable home directory is known
	 */
	private static function home(): string {
		$home = getenv('HOME') ?: getenv('USERPROFILE');

		if (!$home && getenv('HOMEDRIVE') && getenv('HOMEPATH')) {
			$home = getenv('HOMEDRIVE') . getenv('HOMEPATH');
		}

		// A service account often has no HOME; ask the password database about the effective user.
		if (!$home && function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
			$entry = posix_getpwuid(posix_geteuid());
			$home  = is_array($entry) ? $entry['dir'] : '';
		}

		if (!$home || str_starts_with($home, '~')) {
			throw new RuntimeException('Cannot determine the home directory.');
		}

		return self::tidy($home);
	}

	/** Whether a path asks for the home directory: a bare '~' or '~' followed by a separator, never '~name'. */
	private static function startsAtHome(string $path, string $separator): bool {
		if ($path === '~' || str_starts_with($path, '~/')) {
			return true;
		}

		return $separator === '\\' && str_starts_with($path, '~\\');
	}

	/**
	 * Resolve '~', '.' and '..' and use '/' between the parts. Only '~' and '~/...' name the home
	 * directory; '~name' is an ordinary file name, as in a shell that does not know the user.
	 *
	 * @param string $path      the path to tidy
	 * @param string $separator the directory separator of the system the path belongs to
	 */
	public static function tidy(string $path, string $separator = DIRECTORY_SEPARATOR): string {
		if (self::startsAtHome($path, $separator)) {
			$path = self::home() . substr($path, 1);
		}

		[$root, $tail] = self::parts($path, $separator);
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

	/**
	 * Whether a path lies at or below a base directory, judged by the text of the paths alone.
	 *
	 * A relative path is taken to start in the base, so '..' that climbs out of it fails. Paths
	 * that name a stream wrapper (phar://, data://, php://) and paths with a null byte are never
	 * within anything. Windows compares without regard to case. This does not look at the disk:
	 * use CactiFilesystem::resolveWithin() when links must be taken into account.
	 *
	 * @param string $base      the directory the path must stay in
	 * @param string $path      an absolute path, or one relative to the base
	 * @param string $separator the directory separator of the system the paths belong to
	 *
	 * @return bool true when the path is the base or below it
	 */
	public static function isWithin(string $base, string $path, string $separator = DIRECTORY_SEPARATOR): bool {
		// data: and the like work as streams without '//'; X:name means the drive's current directory.
		if ($base === '' || $path === '' || str_contains($base . $path, "\0")
			|| preg_match(self::SCHEME, $base) || preg_match(self::SCHEME, $path)
			|| preg_match('~^(?:data|php|phar|glob|zip):~i', $path)
			|| ($separator === '\\' && preg_match('~^[a-zA-Z]:(?![/\\\\])~', $path))) {
			return false;
		}

		$base = self::tidy($base, $separator);

		if (self::startsAtRoot($path, $separator)) {
			$path = self::tidy($path, $separator);
		} else {
			$path = self::tidy(self::tidyJoin($base, self::forwardSlashes($path, $separator)), $separator);
		}

		// A base that still climbs out of its own start has no fixed place to compare with.
		if ($base === '..' || str_starts_with($base, '../') || self::startsAtRoot($base, $separator) !== self::startsAtRoot($path, $separator)) {
			return false;
		}

		if ($separator === '\\') {
			$base = strtolower($base);
			$path = strtolower($path);
		}

		if ($path === $base) {
			return true;
		}

		// The current directory contains every relative path that does not climb out of it.
		if ($base === '') {
			return $path !== '..' && !str_starts_with($path, '../');
		}

		return str_starts_with($path, str_ends_with($base, '/') ? $base : $base . '/');
	}

	private static function tidyJoin(string $base, string $relative): string {
		return $base === '' ? $relative : rtrim($base, '/') . '/' . $relative;
	}
}
