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

/** A filesystem entry that knows its path below the directory searched. */
final class CactiFinderFile extends SplFileInfo {
	public function __construct(string $file, private readonly string $pathBelowRoot) {
		parent::__construct($file);
	}

	public function pathBelowRoot(): string {
		return $this->pathBelowRoot;
	}
}

/**
 * Search directory trees, hidden entries included. Results are read as they
 * are found. A symbolic link is reported but never descended into.
 *
 * @implements IteratorAggregate<string, CactiFinderFile>
 */
final class CactiFinder implements IteratorAggregate {
	/** @var list<string> */
	private array $roots         = [];
	/** @var array<string, true> */
	private array $skipped       = [];
	private bool $skipUnreadable = false;
	private bool $regularOnly    = false;

	public function under(string $dir): self {
		if (!is_dir($dir)) {
			throw new RuntimeException("Directory '$dir' does not exist.");
		}

		$this->roots[] = $dir;

		return $this;
	}

	/** Report files, and links to files, but not directories. */
	public function regularFilesOnly(): self {
		$this->regularOnly = true;

		return $this;
	}

	/** Leave out directories that cannot be read instead of failing on them. */
	public function skipUnreadable(): self {
		$this->skipUnreadable = true;

		return $this;
	}

	/**
	 * Leave out directories with everything below them.
	 *
	 * @param array<string> $dirs directory names, or paths below the searched directory
	 */
	public function withoutDirectories(array $dirs): self {
		foreach ($dirs as $dir) {
			$this->skipped[trim(str_replace(DIRECTORY_SEPARATOR, '/', $dir), '/')] = true;
		}

		return $this;
	}

	#[\Override]
	public function getIterator(): Iterator {
		if (!$this->roots) {
			throw new LogicException('Select a directory with under().');
		}

		foreach ($this->roots as $root) {
			yield from $this->walk($root, '');
		}
	}

	private function walk(string $dir, string $relative): Generator {
		try {
			$entries = new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS);
		} catch (UnexpectedValueException $error) {
			if ($this->skipUnreadable) {
				return;
			}

			throw $error;
		}

		/** @var SplFileInfo $entry */
		foreach ($entries as $entry) {
			$name  = $entry->getFilename();
			$path  = $relative === '' ? $name : $relative . DIRECTORY_SEPARATOR . $name;
			$isDir = $entry->isDir();

			if ($isDir && (isset($this->skipped[$name]) || isset($this->skipped[str_replace(DIRECTORY_SEPARATOR, '/', $path)]))) {
				continue;
			}

			if (!$this->regularOnly || $entry->isFile()) {
				yield $entry->getPathname() => new CactiFinderFile($entry->getPathname(), $path);
			}

			if ($isDir && !$entry->isLink()) {
				yield from $this->walk($entry->getPathname(), $path);
			}
		}
	}
}
