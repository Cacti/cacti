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

namespace Cacti\Plugin;

/**
 * Reads and writes plugin archives as gzip-compressed tar data.
 *
 * Archives come from the plugin_available table (fetched release tarballs) and
 * the plugin_archive table (copies of installed plugins). Both are untrusted
 * until they are checked, so this reader understands only regular files and
 * directories. Any other entry type, such as a symbolic link, hard link or
 * device, makes the whole archive unusable. Sizes and entry counts are capped
 * before anything is written.
 */
final class PluginArchive {
	/** Largest compressed archive accepted, in bytes. */
	public const MAX_ARCHIVE_BYTES = 67108864;

	/** Largest uncompressed tar stream accepted, in bytes. */
	public const MAX_EXPANDED_BYTES = 268435456;

	/**
	 * Largest plugin directory archived before it is replaced, in bytes.
	 * Building, checking and storing an archive holds several copies in memory.
	 */
	public const MAX_SOURCE_BYTES = 67108864;

	/** Most entries accepted in one archive. */
	public const MAX_ENTRIES = 20000;

	private const BLOCK = 512;

	/**
	 * Lists the entries of a tar or tar.gz archive.
	 *
	 * @param string $archive     The archive bytes.
	 * @param int    $maxExpanded The largest uncompressed size accepted.
	 * @param int    $maxEntries  The most entries accepted.
	 *
	 * @throws PluginException When the archive is malformed, too large or holds an unsupported entry.
	 *
	 * @return list<array{path: string, type: string, data: string, mode: int}> Entries in archive order; type is 'file' or 'dir', mode the recorded permission bits.
	 */
	public static function entries(string $archive, int $maxExpanded = self::MAX_EXPANDED_BYTES, int $maxEntries = self::MAX_ENTRIES) : array {
		if (strlen($archive) > self::MAX_ARCHIVE_BYTES) {
			throw new PluginException(__('The plugin archive is larger than the size limit.'));
		}

		$tar = $archive;

		if (str_starts_with($archive, "\x1f\x8b")) {
			// gzdecode() stops at $maxExpanded + 1 bytes, so a stream that would
			// expand past the limit fails here rather than filling memory.
			$tar = @gzdecode($archive, $maxExpanded + 1);

			if ($tar === false) {
				throw new PluginException(__('The plugin archive could not be decompressed or expands past the size limit.'));
			}
		}

		if (strlen($tar) > $maxExpanded) {
			throw new PluginException(__('The plugin archive expands past the size limit.'));
		}

		$entries   = [];
		$offset    = 0;
		$length    = strlen($tar);
		$long_name = null;
		$pax_path  = null;

		while ($offset + self::BLOCK <= $length) {
			$header = substr($tar, $offset, self::BLOCK);

			if (trim($header, "\0") === '') {
				break;
			}

			self::verifyChecksum($header);

			$name = rtrim(substr($header, 0, 100), "\0");
			$size = self::octal(substr($header, 124, 12));
			$mode = trim(substr($header, 100, 8), "\0 ");
			$mode = preg_match('/^[0-7]{1,8}$/D', $mode) ? (int) octdec($mode) & 0777 : -1;
			$type = $header[156];

			// POSIX ustar only; a GNU header keeps other fields where ustar has the prefix.
			if (substr($header, 257, 8) === "ustar\x0000") {
				$prefix = rtrim(substr($header, 345, 155), "\0");

				if ($prefix !== '') {
					$name = $prefix . '/' . $name;
				}
			}

			$offset += self::BLOCK;

			if ($size > $length - $offset) {
				throw new PluginException(__('The plugin archive is truncated.'));
			}

			$data    = substr($tar, $offset, $size);
			$offset += (int) (ceil($size / self::BLOCK) * self::BLOCK);

			if ($type === 'x') {
				$pax_path = self::paxPath($data) ?? $pax_path;

				continue;
			}

			if ($type === 'L') {
				$long_name = rtrim($data, "\0");

				continue;
			}

			if ($type === 'g') {
				continue;
			}

			if ($type === '0' || $type === "\0" || $type === '7') {
				$kind = 'file';
			} elseif ($type === '5') {
				$kind = 'dir';
				$data = '';
			} else {
				// Links, devices, FIFOs and unknown types are never extracted.
				throw new PluginException(__('The plugin archive contains a link or special file, which is not allowed.'));
			}

			$path      = $pax_path ?? $long_name ?? $name;
			$pax_path  = null;
			$long_name = null;

			while (str_starts_with($path, './')) {
				$path = substr($path, 2);
			}

			$path = rtrim($path, '/');

			if ($path === '' || $path === '.') {
				continue;
			}

			if (count($entries) >= $maxEntries) {
				throw new PluginException(__('The plugin archive contains too many entries.'));
			}

			$entries[] = ['path' => $path, 'type' => $kind, 'data' => $data, 'mode' => $mode >= 0 ? $mode : ($kind === 'dir' ? 0755 : 0644)];
		}

		return $entries;
	}

	/**
	 * Builds a tar.gz archive of a plugin directory.
	 *
	 * Symbolic links and special files are left out, so the archive can always
	 * be restored by entries().
	 *
	 * @param string $directory The plugin directory.
	 *
	 * @throws PluginException When the directory cannot be read.
	 *
	 * @return string The compressed archive.
	 */
	public static function build(string $directory) : string {
		if (!is_dir($directory) || is_link($directory)) {
			throw new PluginException(__('The plugin directory is missing.'));
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::SELF_FIRST
		);

		$tar = '';

		foreach ($iterator as $file) {
			/** @var \SplFileInfo $file */
			$relative = substr($file->getPathname(), strlen($directory) + 1);

			if ($file->isLink()) {
				continue;
			}

			if ($file->isDir()) {
				$tar .= self::header($relative . '/', '5', 0, $file->getPerms() & 0777);
			} elseif ($file->isFile()) {
				$data = file_get_contents($file->getPathname());

				if ($data === false) {
					throw new PluginException(__('A plugin file could not be read.'));
				}

				$tar .= self::header($relative, '0', strlen($data), $file->getPerms() & 0777) . $data . self::padding(strlen($data));
			}
		}

		// gzencode() fails only for an invalid level, and 9 is valid.
		return (string) gzencode($tar . str_repeat("\0", self::BLOCK * 2), 9);
	}

	/**
	 * Writes a ustar header, preceded by a GNU long-name entry when the name is
	 * longer than the 100 bytes the header holds.
	 *
	 * @param string $name The entry name.
	 * @param string $type The tar type flag.
	 * @param int    $size The data size in bytes.
	 * @param int    $mode The permission bits.
	 *
	 * @return string The header block or blocks.
	 */
	private static function header(string $name, string $type, int $size, int $mode) : string {
		$prefix = '';

		if (strlen($name) > 100) {
			$prefix = self::header('././@LongLink', 'L', strlen($name) + 1, 0644) . $name . "\0" . self::padding(strlen($name) + 1);
			$name   = substr($name, 0, 100);
		}

		$block = str_pad($name, 100, "\0")
			. sprintf('%07o', $mode) . "\0"
			. sprintf('%07o', 0) . "\0"
			. sprintf('%07o', 0) . "\0"
			. sprintf('%011o', $size) . "\0"
			. sprintf('%011o', time()) . "\0"
			. '        '
			. $type
			. str_repeat("\0", 100)
			. "ustar\0" . '00'
			. str_repeat("\0", 32 + 32 + 8 + 8 + 155 + 12);

		$checksum = array_sum(array_map(ord(...), str_split($block)));

		return $prefix . substr_replace($block, sprintf('%06o', $checksum) . "\0 ", 148, 8);
	}

	/**
	 * Returns the zero bytes that pad data to a whole block.
	 *
	 * @param int $size The data size in bytes.
	 *
	 * @return string The padding.
	 */
	private static function padding(int $size) : string {
		$remainder = $size % self::BLOCK;

		return $remainder === 0 ? '' : str_repeat("\0", self::BLOCK - $remainder);
	}

	/**
	 * Confirms that a header block carries a correct checksum.
	 *
	 * @param string $header The 512-byte header.
	 *
	 * @throws PluginException When the checksum does not match.
	 */
	private static function verifyChecksum(string $header) : void {
		$expected = self::octal(substr($header, 148, 8));
		$blanked  = substr_replace($header, '        ', 148, 8);

		if (array_sum(array_map(ord(...), str_split($blanked))) !== $expected) {
			throw new PluginException(__('The plugin archive is corrupt.'));
		}
	}

	/**
	 * Parses an octal header field.
	 *
	 * @param string $field The raw field.
	 *
	 * @throws PluginException When the field is not octal.
	 *
	 * @return int The value.
	 */
	private static function octal(string $field) : int {
		$value = trim($field, "\0 ");

		if (!preg_match('/^[0-7]{1,12}$/D', $value)) {
			throw new PluginException(__('The plugin archive is corrupt.'));
		}

		return (int) octdec($value);
	}

	/**
	 * Returns the path from a pax extended header, if it sets one.
	 *
	 * @param string $data The extended header records.
	 *
	 * @return string|null The path, or null when none is set.
	 */
	private static function paxPath(string $data) : ?string {
		$path   = null;
		$offset = 0;

		while ($offset < strlen($data)) {
			$space = strpos($data, ' ', $offset);

			if ($space === false) {
				break;
			}

			$length = (int) substr($data, $offset, $space - $offset);

			if ($length <= 0) {
				break;
			}

			$record = substr($data, $space + 1, $length - ($space - $offset) - 2);
			$offset += $length;

			if (str_starts_with($record, 'path=')) {
				$path = substr($record, 5);
			}
		}

		return $path;
	}
}
