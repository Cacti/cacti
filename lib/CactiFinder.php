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

require_once __DIR__ . '/CactiPath.php';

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
 * are found. A symbolic link is reported but, unless followLinks() is used,
 * never descended into.
 *
 * Every setting returns a modified copy, so a finder can be shared and
 * refined without changing the finder it came from.
 *
 * @implements IteratorAggregate<string, CactiFinderFile>
 */
final class CactiFinder implements IteratorAggregate {
	/** @var list<string> */
	private array $roots         = [];
	/** @var array<string, true> */
	private array $skipped        = [];
	private bool $skipUnreadable  = false;
	private bool $regularOnly     = false;
	private bool $sorted          = false;
	private bool $followLinks     = false;
	private ?string $followWithin = null;
	private ?int $minDepth        = null;
	private ?int $maxDepth        = null;

	/**
	 * Add a directory to search.
	 *
	 * @param string $dir the directory
	 *
	 * @throws RuntimeException when the directory does not exist
	 */
	public function under(string $dir): self {
		if (!is_dir($dir)) {
			throw new RuntimeException("Directory '$dir' does not exist.");
		}

		$copy          = clone $this;
		$copy->roots[] = $dir;

		return $copy;
	}

	/** Report files, and links to files, but not directories. */
	public function regularFilesOnly(): self {
		$copy              = clone $this;
		$copy->regularOnly = true;

		return $copy;
	}

	/** Leave out directories that cannot be read instead of failing on them. */
	public function skipUnreadable(): self {
		$copy                 = clone $this;
		$copy->skipUnreadable = true;

		return $copy;
	}

	/**
	 * Leave out directories with everything below them.
	 *
	 * @param array<string> $dirs directory names, or paths below the searched directory
	 */
	public function withoutDirectories(array $dirs): self {
		$copy = clone $this;

		foreach ($dirs as $dir) {
			$copy->skipped[trim(str_replace(DIRECTORY_SEPARATOR, '/', $dir), '/')] = true;
		}

		return $copy;
	}

	/**
	 * Visit the entries of each directory in byte-wise order of their names, so the
	 * sequence is the same on every host whatever order the file system lists them in.
	 */
	public function sortByName(): self {
		$copy         = clone $this;
		$copy->sorted = true;

		return $copy;
	}

	/**
	 * Report only entries at most this deep. The entries of the searched directory are at depth 1.
	 *
	 * @param int $depth the deepest level to report and descend to
	 *
	 * @throws InvalidArgumentException when the depth is negative
	 */
	public function maxDepth(int $depth): self {
		if ($depth < 0) {
			throw new InvalidArgumentException('The depth cannot be negative.');
		}

		$copy           = clone $this;
		$copy->maxDepth = $depth;

		return $copy;
	}

	/**
	 * Report only entries at least this deep. Shallower directories are still searched.
	 *
	 * @param int $depth the shallowest level to report
	 *
	 * @throws InvalidArgumentException when the depth is negative
	 */
	public function minDepth(int $depth): self {
		if ($depth < 0) {
			throw new InvalidArgumentException('The depth cannot be negative.');
		}

		$copy           = clone $this;
		$copy->minDepth = $depth;

		return $copy;
	}

	/**
	 * Descend into links to directories. A link is only followed when its target lies inside
	 * a containing directory, and a directory reached by a link is skipped when it was entered
	 * before, so a link that leads back to an ancestor cannot cause a loop. A directory that is
	 * also reachable by its own name can be listed once more under the name of the link.
	 *
	 * @param string|null $within the directory links must stay inside; the searched directory when null
	 */
	public function followLinks(?string $within = null): self {
		$copy               = clone $this;
		$copy->followLinks  = true;
		$copy->followWithin = $within;

		return $copy;
	}

	#[\Override]
	public function getIterator(): Iterator {
		if (!$this->roots) {
			throw new LogicException('Select a directory with under().');
		}

		foreach ($this->roots as $root) {
			$real      = $this->followLinks ? realpath($root) : false;
			$visited   = $real               === false ? [] : [$real => true];
			$contained = $this->followWithin === null ? $real : realpath($this->followWithin);

			yield from $this->walk($root, '', 1, $visited, $contained === false ? '' : $contained);
		}
	}

	/**
	 * @param string              $dir       the directory to list
	 * @param string              $relative  its path below the searched directory
	 * @param int                 $depth     the depth of its entries
	 * @param array<string, true> $visited   real paths of the directories entered so far
	 * @param string              $contained real path of the searched directory, when links are followed
	 */
	private function walk(string $dir, string $relative, int $depth, array &$visited, string $contained): Generator {
		try {
			$entries = new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS);
		} catch (UnexpectedValueException $error) {
			if ($this->skipUnreadable) {
				return;
			}

			throw $error;
		}

		/** @var list<SplFileInfo> $list */
		$list = iterator_to_array($entries, false);

		if ($this->sorted) {
			usort($list, static fn (SplFileInfo $left, SplFileInfo $right): int => strcmp($left->getFilename(), $right->getFilename()));
		}

		/** @var SplFileInfo $entry */
		foreach ($list as $entry) {
			$name  = $entry->getFilename();
			$path  = $relative === '' ? $name : $relative . DIRECTORY_SEPARATOR . $name;
			$isDir = $entry->isDir();

			if ($isDir && (isset($this->skipped[$name]) || isset($this->skipped[str_replace(DIRECTORY_SEPARATOR, '/', $path)]))) {
				continue;
			}

			if ($depth >= ($this->minDepth ?? 0) && $depth <= ($this->maxDepth ?? PHP_INT_MAX) && (!$this->regularOnly || $entry->isFile())) {
				yield $entry->getPathname() => new CactiFinderFile($entry->getPathname(), $path);
			}

			if ($isDir && ($this->maxDepth === null || $depth < $this->maxDepth) && $this->mayEnter($entry, $visited, $contained)) {
				yield from $this->walk($entry->getPathname(), $path, $depth + 1, $visited, $contained);
			}
		}
	}

	/**
	 * Whether to descend into a directory entry.
	 *
	 * @param SplFileInfo         $entry     a directory, or a link to one
	 * @param array<string, true> $visited   real paths already entered; this one is added
	 * @param string              $contained real path links must stay within, or '' when links are not followed
	 */
	private function mayEnter(SplFileInfo $entry, array &$visited, string $contained): bool {
		if (!$this->followLinks) {
			return !$entry->isLink();
		}

		$real = realpath($entry->getPathname());

		// An ordinary directory is reached once through its parent; only a link needs the checks.
		if ($real === false || ($entry->isLink() && (isset($visited[$real]) || !CactiPath::isWithin($contained, $real)))) {
			return false;
		}

		$visited[$real] = true;

		return true;
	}
}
