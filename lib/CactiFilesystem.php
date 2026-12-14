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

require_once __DIR__ . '/CactiPath.php';
require_once __DIR__ . '/CactiFilesystemException.php';
require_once __DIR__ . '/CactiFilesystemInterface.php';

/**
 * Cacti's own file operations.
 *
 * The object implements CactiFilesystemInterface, so a service can take the interface and a
 * test can pass a replacement. The static methods are thin facades over a default instance
 * for procedural callers. A failure throws CactiFilesystemException.
 *
 * Races: each operation checks its paths and then acts, and another process that may write to
 * the same directories can change them in between. The operations that matter are built so
 * that the change cannot redirect them: replacements are written through the handle of an
 * exclusive temporary file in the target directory and then renamed over the target, and a
 * directory is resolved once with realpath(). copy() replaces a link at the target; writeFile()
 * deliberately follows one, so that a link to a configuration file keeps working. Removal
 * checks each directory before every entry it removes, which narrows, but cannot close, the
 * window for someone who can write in the tree.
 * Ownership, ACLs, extended attributes and setuid/setgid bits are not carried over to
 * replaced or copied files.
 */
class CactiFilesystem implements CactiFilesystemInterface {
	public static function default(): self {
		return new self();
	}

	// ---- Static facades -------------------------------------------------------------------

	public static function exists(string|array $files): bool {
		return self::default()->has($files);
	}

	public static function mkdir(string|array $dirs, int $mode = 0777): void {
		self::default()->ensureDirectory($dirs, $mode);
	}

	public static function mkdirPrivate(string $dir): void {
		self::default()->ensurePrivateDirectory($dir);
	}

	public static function remove(string|array $files): void {
		self::default()->delete($files);
	}

	public static function dumpFile(string $filename, string $content, bool $fsync = false): void {
		self::default()->writeFile($filename, $content, $fsync);
	}

	public static function appendToFile(string $filename, string $content, bool $lock = false, ?int $mode = null): void {
		self::default()->appendFile($filename, $content, $lock, $mode);
	}

	public static function readFile(string $filename, ?int $maxBytes = null): string {
		return self::default()->read($filename, $maxBytes);
	}

	public static function copy(string $originFile, string $targetFile, bool $overwriteNewerFiles = false): void {
		self::default()->copyFile($originFile, $targetFile, $overwriteNewerFiles);
	}

	public static function rename(string $origin, string $target, bool $overwrite = false): void {
		self::default()->move($origin, $target, $overwrite);
	}

	public static function tempnam(string $dir, string $prefix, string $suffix = ''): string {
		return self::default()->temporaryName($dir, $prefix, $suffix);
	}

	public static function resolveWithin(string $base, string $path): ?string {
		return self::default()->resolveInside($base, $path);
	}

	public static function join(string ...$parts): string {
		return CactiPath::below(...$parts);
	}

	public static function canonicalize(string $path): string {
		return CactiPath::tidy($path);
	}

	public static function isAbsolutePath(string $path): bool {
		return CactiPath::startsAtRoot($path);
	}

	// ---- Helpers --------------------------------------------------------------------------

	private function checkName(string $path, string $operation): void {
		if (str_contains($path, "\0")) {
			// Do not interpolate the raw path: the null byte would truncate the message in logs.
			throw new CactiFilesystemException('Invalid path: path contains a null byte', $path, $operation);
		}
	}

	/**
	 * Validate an entire batch before changing any files.
	 *
	 * @param string|array<string> $files     one path or a list of them
	 * @param string               $operation the operation, for the error
	 *
	 * @return array<string>
	 */
	private function paths(string|array $files, string $operation): array {
		$paths = (array) $files;

		foreach ($paths as $path) {
			$this->checkName($path, $operation);

			if ($path === '') {
				throw new CactiFilesystemException('Empty file path', $path, $operation);
			}
		}

		return $paths;
	}

	private function setMode(string $path, int $mode): void {
		if (!@chmod($path, $mode)) {
			throw new CactiFilesystemException("Unable to change mode of $path", $path, 'chmod');
		}
	}

	/**
	 * Run an action with a umask, which is process-wide, and put the old one back.
	 *
	 * @param int      $mask   the umask
	 * @param callable $action the action
	 *
	 * @return mixed whatever the action returns
	 */
	private function withUmask(int $mask, callable $action): mixed {
		$old = umask($mask);

		try {
			return $action();
		} finally {
			umask($old);
		}
	}

	// ---- Interface ------------------------------------------------------------------------

	#[\Override]
	public function has(string|array $files): bool {
		foreach ($this->paths($files, 'check') as $path) {
			if (!file_exists($path)) {
				return false;
			}
		}

		return true;
	}

	#[\Override]
	public function ensureDirectory(string|array $dirs, int $mode = 0777): void {
		foreach ($this->paths($dirs, 'create') as $dir) {
			if (!is_dir($dir) && !@mkdir($dir, $mode, true) && !is_dir($dir)) {
				throw new CactiFilesystemException("Unable to create directory $dir", $dir, 'create');
			}
		}
	}

	#[\Override]
	public function ensurePrivateDirectory(string $dir): void {
		$this->paths($dir, 'create');
		$this->ensureDirectory(dirname($dir));

		// The umask can only remove bits, so 0700 stays 0700; an existing directory is tightened.
		if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) {
			throw new CactiFilesystemException("Unable to create directory $dir", $dir, 'create');
		}

		$this->setMode($dir, 0700);
	}

	/**
	 * Remove a path, and below a directory everything in it. Each directory is listed just
	 * before its entries are removed, and checked to be the same directory (not a link
	 * swapped in meanwhile) before every removal, so a link put in the tree during the removal
	 * is taken off, never followed. A link is removed, not entered.
	 * Some window remains between the last check and the removal that follows it: the directory
	 * cannot be renamed to a private place first, because its parent is not necessarily one only
	 * this process can write to. Where that matters, keep the tree out of reach of other users.
	 *
	 * @param string $path    the path
	 * @param bool   $windows whether Windows rules apply
	 */
	private function removeTree(string $path, bool $windows): void {
		$path = rtrim($path, DIRECTORY_SEPARATOR === '/' ? '/' : '/\\') ?: $path;

		if (!is_link($path) && is_dir($path)) {
			$identity = $this->identity($path);
			$names    = @scandir($path);

			// The directory is checked again after it is read: a link swapped in before the
			// listing is caught here, and one swapped in later by the check before each removal.
			if ($names === false || $identity === 'link-or-missing' || $this->identity($path) !== $identity) {
				throw new CactiFilesystemException("Unable to remove $path", $path, 'remove');
			}

			foreach (array_diff($names, ['.', '..']) as $name) {
				if ($this->identity($path) !== $identity) {
					throw new CactiFilesystemException("Unable to remove $path: it changed during removal", $path, 'remove');
				}

				$this->removeTree($path . DIRECTORY_SEPARATOR . $name, $windows);
			}
		}

		if (!$this->removeEntry($path, $windows)) {
			throw new CactiFilesystemException("Unable to remove $path", $path, 'remove');
		}
	}

	/** The device and inode of a path without following a link; empty where the system has none. */
	protected function identity(string $path): string {
		// PHP caches stat results; a stale answer would hide the very swap this looks for.
		clearstatcache(true, $path);
		$stat = @lstat($path);

		return $stat === false || is_link($path) ? 'link-or-missing' : $stat['dev'] . ':' . $stat['ino'];
	}

	/**
	 * Remove one entry. A link to a directory, and on Windows a junction, is taken off with
	 * rmdir() when unlink() cannot, and on Windows a read-only entry is made writable and tried once more.
	 *
	 * @param string $path    the entry
	 * @param bool   $windows whether Windows rules apply
	 *
	 * @return bool whether the entry is gone
	 */
	private function removeEntry(string $path, bool $windows): bool {
		if (!file_exists($path) && !is_link($path)) {
			return true;
		}

		// A link goes with unlink(); Windows refuses that for a link to a directory or a junction.
		$directory = is_dir($path) && !is_link($path);
		$remove    = static fn (): bool => $directory ? @rmdir($path) : (@unlink($path) || (is_link($path) && is_dir($path) && @rmdir($path)));
		$removed   = $remove();

		if (!$removed && $windows && @chmod($path, $directory ? 0777 : 0666)) {
			$removed = $remove();
		}

		return $removed;
	}

	#[\Override]
	public function delete(string|array $files): void {
		$paths = $this->paths($files, 'remove');

		foreach ($paths as $file) {
			$root = CactiPath::rootOf($file);

			// tidy() makes 'C:\' and '/a/..' equal to the root, which the plain name does not show.
			if (in_array(basename($file), ['', '.', '..'], true) || ($root !== '' && CactiPath::tidy($file) === $root)) {
				throw new CactiFilesystemException("Refusing to remove $file", $file, 'remove');
			}
		}

		foreach ($paths as $path) {
			$this->removeTree($path, DIRECTORY_SEPARATOR === '\\');
		}
	}

	/**
	 * Create an exclusive file that only the owner can use, and keep it open.
	 *
	 * @param string $dir    the directory
	 * @param string $prefix the start of the name
	 * @param string $suffix the end of the name
	 *
	 * @return array{string, resource} the path and the open file
	 */
	private function createTemporary(string $dir, string $prefix, string $suffix = ''): array {
		$this->paths($dir, 'create temporary file');
		$this->checkName($prefix . $suffix, 'create temporary file');

		if (strpbrk($prefix . $suffix, '/\\') !== false) {
			throw new CactiFilesystemException('Invalid temporary file name', $dir, 'create temporary file');
		}

		// Open exclusively in the requested directory, without tempnam's fallback. The umask
		// makes the mode 0600 from the start.
		$path   = $dir . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(12)) . $suffix;
		$handle = $this->withUmask(0177, static fn () => @fopen($path, 'xb'));

		if (!$handle) {
			throw new CactiFilesystemException("Unable to create temporary file in $dir", $dir, 'create temporary file');
		}

		return [$path, $handle];
	}

	/** Make sure the name still leads to the file that is open, and not to a link put there since. */
	private function checkTemporary(mixed $handle, string $path): void {
		$open = fstat($handle);
		$now  = @lstat($path);

		if ($open === false || $now === false || is_link($path) || ($open['ino'] !== 0 && ($open['ino'] !== $now['ino'] || $open['dev'] !== $now['dev']))) {
			throw new CactiFilesystemException("File $path was replaced while it was open", $path, 'write');
		}
	}

	/** Create an empty file with mode 0600, and never with a wider mode, even briefly. */
	#[\Override]
	public function temporaryName(string $dir, string $prefix, string $suffix = ''): string {
		[$path, $handle] = $this->createTemporary($dir, $prefix, $suffix);
		fclose($handle);

		try {
			$this->setMode($path, 0600);
		} catch (CactiFilesystemException $error) {
			@unlink($path);

			throw $error;
		}

		return $path;
	}

	/**
	 * Replace the destination atomically once all bytes and permissions are in place.
	 *
	 * A link at the destination is followed to the file it names, so the link is kept. The
	 * directory is resolved once with realpath() and the temporary file and the rename use
	 * that resolved directory. With $fsync the temporary file is flushed to disk before the
	 * rename, and the directory after it, so that a crash leaves either the old or the new
	 * contents; flushing the directory is skipped where a directory cannot be opened. An
	 * existing file keeps its permission bits; a new one gets 0666 minus the umask. Ownership,
	 * ACLs and setuid/setgid bits are not preserved.
	 */
	#[\Override]
	public function writeFile(string $filename, string $content, bool $fsync = false): void {
		$this->paths($filename, 'write');

		// Preserve the link even when its destination has not been created yet.
		for ($depth = 0; is_link($filename); $depth++) {
			$link = @readlink($filename);

			if ($depth >= 40 || $link === false) {
				throw new CactiFilesystemException("Unable to resolve $filename", $filename, 'write');
			}

			$filename = self::isAbsolutePath($link) ? $link : dirname($filename) . DIRECTORY_SEPARATOR . $link;
		}

		$dir = dirname($filename);
		$this->ensureDirectory($dir);
		$real = realpath($dir);

		if ($real === false) {
			throw new CactiFilesystemException("Unable to resolve $dir", $dir, 'write');
		}

		$filename        = rtrim($real, '/\\') . DIRECTORY_SEPARATOR . basename($filename);
		[$temp, $handle] = $this->createTemporary(dirname($filename), '.cacti-');

		try {
			$this->fillHandle($handle, $content, $fsync, $temp);
			$this->checkTemporary($handle, $temp);
			fclose($handle);

			$mode = file_exists($filename) ? fileperms($filename) & 0777 : 0666 & ~umask();
			$this->setMode($temp, $mode);
			$this->move($temp, $filename, true);

			if ($fsync) {
				$this->syncDirectory($real);
			}
		} finally {
			is_resource($handle) && fclose($handle);

			if (file_exists($temp)) {
				@unlink($temp);
			}
		}
	}

	/**
	 * Put all of the bytes in an open file, and on request on the disk.
	 *
	 * @param resource $handle  the file
	 * @param string   $content the bytes
	 * @param bool     $fsync   whether to flush to disk before returning
	 * @param string   $path    the path, for the error
	 */
	private function fillHandle(mixed $handle, string $content, bool $fsync, string $path): void {
		$written = @fwrite($handle, $content);

		if ($written === strlen($content) && $fsync) {
			$written = fflush($handle) && @fsync($handle) ? $written : false;
		}

		if ($written !== strlen($content)) {
			throw new CactiFilesystemException("Unable to write $path", $path, 'write');
		}
	}

	/** Flush a directory entry change to disk; best effort, because not every system can open a directory. */
	private function syncDirectory(string $dir): void {
		$handle = @fopen($dir, 'rb');

		if ($handle) {
			@fsync($handle);
			fclose($handle);
		}
	}

	#[\Override]
	public function appendFile(string $filename, string $content, bool $lock = false, ?int $mode = null): void {
		$this->paths($filename, 'append');
		$this->ensureDirectory(dirname($filename));

		// Create the file with the mode asked for, instead of fixing it after the first write.
		if ($mode !== null && !file_exists($filename)) {
			$handle = $this->withUmask(~$mode & 0777, static fn () => @fopen($filename, 'xb'));

			// fopen() never makes execute bits. Set them only while the file is still open and
			// the name still leads to it, so a link swapped in meanwhile is not chmodded.
			if ($handle && ($mode & 0111)) {
				$this->checkTemporary($handle, $filename);
				$this->setMode($filename, $mode);
			}

			is_resource($handle) && fclose($handle);
		}

		if (@file_put_contents($filename, $content, FILE_APPEND | ($lock ? LOCK_EX : 0)) === false) {
			throw new CactiFilesystemException("Unable to append to $filename", $filename, 'append');
		}
	}

	/**
	 * Read a file.
	 *
	 * @param string   $filename the file
	 * @param int|null $maxBytes fail instead of reading more than this many bytes
	 *
	 * @throws InvalidArgumentException when the limit is negative
	 */
	#[\Override]
	public function read(string $filename, ?int $maxBytes = null): string {
		$this->paths($filename, 'read');

		if ($maxBytes !== null && $maxBytes < 0) {
			throw new InvalidArgumentException('The byte limit cannot be negative.');
		}

		$handle   = is_dir($filename) ? false : @fopen($filename, 'rb');
		$contents = $handle ? stream_get_contents($handle, $maxBytes === null || $maxBytes >= PHP_INT_MAX ? null : $maxBytes + 1) : false;

		if ($handle) {
			fclose($handle);
		}

		if ($contents === false) {
			throw new CactiFilesystemException("Unable to read file $filename", $filename, 'read');
		}

		if ($maxBytes !== null && strlen($contents) > $maxBytes) {
			throw new CactiFilesystemException("File $filename is larger than $maxBytes bytes", $filename, 'read');
		}

		return $contents;
	}

	/**
	 * Copy a file to a temporary file in the target directory and rename that over the target.
	 *
	 * The copy appears all at once and never with a mode other than the final one, and a link
	 * at the target is replaced instead of being written through to whatever it points at.
	 * The modification time and, where the system has them, the permission bits (minus the
	 * umask) of the origin are kept. Ownership and ACLs are not.
	 */
	#[\Override]
	public function copyFile(string $originFile, string $targetFile, bool $overwriteNewerFiles = false): void {
		$this->paths([$originFile, $targetFile], 'copy');

		if (!is_file($originFile)) {
			throw new CactiFilesystemException("Unable to copy $originFile", $originFile, 'copy');
		}

		if (!$overwriteNewerFiles && is_file($targetFile) && filemtime($originFile) <= filemtime($targetFile)) {
			return;
		}

		$this->ensureDirectory(dirname($targetFile));
		[$temp, $out] = $this->createTemporary(dirname($targetFile), '.cacti-copy-');
		$in           = @fopen($originFile, 'rb');

		try {
			$modified = filemtime($originFile);

			if (!$in || @stream_copy_to_stream($in, $out) === false || ($modified !== false && !@touch($temp, $modified))) {
				throw new CactiFilesystemException("Unable to copy $originFile to $targetFile", $originFile, 'copy');
			}

			$this->checkTemporary($out, $temp);
			fclose($out);

			if (DIRECTORY_SEPARATOR === '/') {
				$this->setMode($temp, fileperms($originFile) & 0777 & ~umask());
			}

			try {
				$this->move($temp, $targetFile, true);
			} catch (CactiFilesystemException $error) {
				throw new CactiFilesystemException("Unable to copy $originFile to $targetFile", $targetFile, 'copy', $error);
			}
		} finally {
			is_resource($in) && fclose($in);
			is_resource($out) && fclose($out);

			if (file_exists($temp)) {
				@unlink($temp);
			}
		}
	}

	#[\Override]
	public function move(string $origin, string $target, bool $overwrite = false): void {
		$this->paths([$origin, $target], 'move');

		if ((!$overwrite && (file_exists($target) || is_link($target))) || !@rename($origin, $target)) {
			throw new CactiFilesystemException("Unable to move $origin to $target", $origin, 'move');
		}
	}

	#[\Override]
	public function isAbsolute(string $path): bool {
		if ($path === '') {
			return false;
		}

		$this->paths($path, 'inspect');

		return self::isAbsolutePath($path);
	}

	/**
	 * Find the real path of a path and make sure it is inside a base directory.
	 *
	 * A relative path starts in the base. The real path of the longest part that exists is
	 * taken, which follows every link in it, and the result must still be inside the real base
	 * directory; a link that points out of it, or a link that leads nowhere, gives null. The
	 * part that does not exist yet is added to the real path lexically, with no '..' left in it.
	 * The check is only as good as the moment it ran: someone who can create links in the
	 * directory can swap one in afterwards, so open the returned path without following links
	 * where that matters.
	 *
	 * @return string|null the real path, or null when it is not inside the base
	 */
	#[\Override]
	public function resolveInside(string $base, string $path): ?string {
		if ($base === '' || $path === '' || str_contains($base . $path, "\0")) {
			return null;
		}

		// '..' after a link means a different place on disk than in the text, so it is refused
		// as 1.2.x's validate_relative_path_within() does.
		if (in_array('..', preg_split('~[/\\\\]~', $path) ?: [], true)) {
			return null;
		}

		$real = realpath($base);

		if ($real === false) {
			return null;
		}

		$candidate = self::isAbsolutePath($path) ? CactiPath::tidy($path) : CactiPath::below($real, $path);

		if (!CactiPath::isWithin($real, $candidate)) {
			return null;
		}

		$existing = $candidate;

		// The base exists and contains the candidate, so climbing from the candidate reaches it.
		while (!file_exists($existing)) {
			// A link that leads nowhere would be created through when the file is written.
			if (is_link($existing)) {
				return null;
			}

			$existing = dirname($existing);
		}

		$resolved = realpath($existing);
		$result   = $resolved === false ? '' : CactiPath::tidy($resolved . substr($candidate, strlen($existing)));

		return $result !== '' && CactiPath::isWithin($real, $result) ? $result : null;
	}
}
