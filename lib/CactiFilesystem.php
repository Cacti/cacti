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

/** Native file operations with an optional instance adapter for existing callers. */
class CactiFilesystem {
	public function __construct(private readonly ?object $filesystem = null) {
	}

	public static function default(): self {
		return new self();
	}

	private static function checkName(string $path): void {
		if (str_contains($path, "\0")) {
			throw new RuntimeException('Invalid path: path contains a null byte');
		}
	}

	/** Validate an entire batch before changing any files. */
	private static function paths(string|array $files): array {
		$paths = (array) $files;

		foreach ($paths as $path) {
			self::checkName($path);

			if ($path === '') {
				throw new RuntimeException('Empty file path');
			}
		}

		return $paths;
	}

	public static function exists(string|array $files): bool {
		foreach (self::paths($files) as $path) {
			if (!file_exists($path)) {
				return false;
			}
		}

		return true;
	}

	public static function mkdir(string|array $dirs, int $mode = 0777): void {
		foreach (self::paths($dirs) as $dir) {
			if (!is_dir($dir) && !@mkdir($dir, $mode, true) && !is_dir($dir)) {
				throw new RuntimeException("Unable to create directory $dir");
			}
		}
	}

	/** Visit children first and never descend through a link. */
	private static function walk(array $files): Generator {
		foreach ($files as $path) {
			$path = rtrim($path, DIRECTORY_SEPARATOR === '/' ? '/' : '/\\') ?: $path;

			if (!is_link($path) && is_dir($path)) {
				$iterator = new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS);

				foreach (new RecursiveIteratorIterator($iterator, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
					yield $entry->getPathname();
				}
			}

			yield $path;
		}
	}

	public static function remove(string|array $files): void {
		$paths = self::paths($files);

		foreach ($paths as $file) {
			if (in_array(basename($file), ['', '.', '..'], true) || CactiPath::rootOf($file) === $file) {
				throw new RuntimeException("Refusing to remove $file");
			}
		}

		foreach (self::walk($paths) as $path) {
			if (is_link($path) || is_file($path)) {
				$removed = @unlink($path);
			} elseif (is_dir($path)) {
				$removed = @rmdir($path);
			} else {
				$removed = !file_exists($path) || @unlink($path);
			}

			if (!$removed) {
				throw new RuntimeException("Unable to remove $path");
			}
		}
	}

	private static function setMode(string $path, int $mode): void {
		if (!@chmod($path, $mode)) {
			throw new RuntimeException("Unable to change mode of $path");
		}
	}

	public static function tempnam(string $dir, string $prefix, string $suffix = ''): string {
		self::paths($dir);
		self::checkName($prefix . $suffix);

		if (strpbrk($prefix . $suffix, '/\\') !== false) {
			throw new RuntimeException('Invalid temporary file name');
		}

		// Open exclusively in the requested directory, without tempnam's fallback.
		$path   = $dir . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(12)) . $suffix;
		$handle = @fopen($path, 'xb');

		if (!$handle) {
			throw new RuntimeException("Unable to create temporary file in $dir");
		}

		fclose($handle);

		try {
			self::setMode($path, 0600);
		} catch (RuntimeException $error) {
			@unlink($path);

			throw $error;
		}

		return $path;
	}

	/** Replace the destination atomically once all bytes and permissions are in place. */
	public static function dumpFile(string $filename, string $content): void {
		self::paths($filename);

		// Preserve the link even when its destination has not been created yet.
		for ($depth = 0; is_link($filename); $depth++) {
			$link = @readlink($filename);

			if ($depth >= 40 || $link === false) {
				throw new RuntimeException("Unable to resolve $filename");
			}

			$filename = self::isAbsolutePath($link) ? $link : dirname($filename) . DIRECTORY_SEPARATOR . $link;
		}

		$dir = dirname($filename);
		self::mkdir($dir);
		$temp = self::tempnam($dir, '.cacti-');

		try {
			$written = @file_put_contents($temp, $content);

			if ($written !== strlen($content)) {
				throw new RuntimeException("Unable to write $filename");
			}

			$mode = file_exists($filename) ? fileperms($filename) & 0777 : 0666 & ~umask();
			self::setMode($temp, $mode);
			self::rename($temp, $filename, true);
		} finally {
			if (file_exists($temp)) {
				@unlink($temp);
			}
		}
	}

	public static function appendToFile(string $filename, string $content, bool $lock = false): void {
		self::paths($filename);
		self::mkdir(dirname($filename));

		if (@file_put_contents($filename, $content, FILE_APPEND | ($lock ? LOCK_EX : 0)) === false) {
			throw new RuntimeException("Unable to append to $filename");
		}
	}

	public static function readFile(string $filename): string {
		self::paths($filename);
		$contents = is_dir($filename) ? false : @file_get_contents($filename);

		if ($contents === false) {
			throw new RuntimeException("Unable to read file $filename");
		}

		return $contents;
	}

	public static function copy(string $originFile, string $targetFile, bool $overwriteNewerFiles = false): void {
		self::paths([$originFile, $targetFile]);

		if (!is_file($originFile)) {
			throw new RuntimeException("Unable to copy $originFile");
		}

		if (!$overwriteNewerFiles && is_file($targetFile) && filemtime($originFile) <= filemtime($targetFile)) {
			return;
		}

		self::mkdir(dirname($targetFile));

		if (!@copy($originFile, $targetFile)) {
			throw new RuntimeException("Unable to copy $originFile to $targetFile");
		}

		$modified = filemtime($originFile);

		if ($modified !== false && !@touch($targetFile, $modified)) {
			throw new RuntimeException("Unable to set the time of $targetFile");
		}

		if (DIRECTORY_SEPARATOR === '/') {
			self::setMode($targetFile, fileperms($originFile) & 0777 & ~umask());
		}
	}

	public static function rename(string $origin, string $target, bool $overwrite = false): void {
		self::paths([$origin, $target]);

		if ((!$overwrite && (file_exists($target) || is_link($target))) || !@rename($origin, $target)) {
			throw new RuntimeException("Unable to move $origin to $target");
		}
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

	/** Preserve the original injectable API without requiring a vendor autoloader. */
	private function invoke(string $method, mixed ...$arguments): mixed {
		$operation = [$this->filesystem ?? self::class, $method];

		if (!is_callable($operation)) {
			throw new InvalidArgumentException("Filesystem does not support $method");
		}

		return $operation(...$arguments);
	}

	public function has(string|array $files): bool {
		self::paths($files);

		return $this->invoke('exists', $files);
	}

	public function ensureDirectory(string|array $dirs, int $mode = 0777): void {
		self::paths($dirs);
		$this->invoke('mkdir', $dirs, $mode);
	}

	public function delete(string|array $files): void {
		self::paths($files);
		$this->invoke('remove', $files);
	}

	public function writeFile(string $filename, string $content): void {
		self::paths($filename);
		$this->invoke('dumpFile', $filename, $content);
	}

	public function appendFile(string $filename, string $content, bool $lock = false): void {
		self::paths($filename);
		$this->invoke('appendToFile', $filename, $content, $lock);
	}

	public function read(string $filename): string {
		return self::readFile($filename);
	}

	public function copyFile(string $originFile, string $targetFile, bool $overwriteNewerFiles = false): void {
		self::paths([$originFile, $targetFile]);
		$this->invoke('copy', $originFile, $targetFile, $overwriteNewerFiles);
	}

	public function move(string $origin, string $target, bool $overwrite = false): void {
		self::paths([$origin, $target]);
		$this->invoke('rename', $origin, $target, $overwrite);
	}

	public function temporaryName(string $dir, string $prefix, string $suffix = ''): string {
		self::paths($dir);
		self::checkName($prefix . $suffix);

		return $this->invoke('tempnam', $dir, $prefix, $suffix);
	}

	public function isAbsolute(string $path): bool {
		if ($path === '') {
			return false;
		}

		self::paths($path);

		return $this->invoke('isAbsolutePath', $path);
	}
}
