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

/** The file operations a service may ask for, so that a test can pass a replacement. Failures throw CactiFilesystemException. */
interface CactiFilesystemInterface {
	/** Whether every one of the paths exists. */
	public function has(string|array $files): bool;

	/** Create directories, and the directories above them. */
	public function ensureDirectory(string|array $dirs, int $mode = 0777): void;

	/** Create a directory only the owner can use, whatever the umask. */
	public function ensurePrivateDirectory(string $dir): void;

	/** Remove files, and directories with everything below them. Links are removed, not followed. */
	public function delete(string|array $files): void;

	/** Replace a file atomically. */
	public function writeFile(string $filename, string $content, bool $fsync = false): void;

	/** Add to the end of a file, creating it with exactly the given mode (whatever the umask) when it does not exist. */
	public function appendFile(string $filename, string $content, bool $lock = false, ?int $mode = null): void;

	/** Read a file, failing when it is longer than the optional limit. */
	public function read(string $filename, ?int $maxBytes = null): string;

	/** Copy a file atomically. */
	public function copyFile(string $originFile, string $targetFile, bool $overwriteNewerFiles = false): void;

	/** Move a file. */
	public function move(string $origin, string $target, bool $overwrite = false): void;

	/** Create an empty file only the owner can use, and return its path. */
	public function temporaryName(string $dir, string $prefix, string $suffix = ''): string;

	/** Whether a path begins at a root. */
	public function isAbsolute(string $path): bool;

	/** The real path of a path, or null when it is not inside the base directory. */
	public function resolveInside(string $base, string $path): ?string;
}
