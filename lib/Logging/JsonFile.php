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

namespace Cacti\Logging;

/** @internal One private local stream per directory. No remote transports. */
final readonly class JsonFile implements Sink {
	private const string FILE = 'cacti.jsonl';

	/** Longest wait for another process to finish its write, in nanoseconds. */
	private const int LOCK_WAIT = 100_000_000;

	/** The wait and its duration after that wait ran out, so that a stuck lock does not delay every event. */
	private const int SHORT_WAIT       = 1_000_000;
	private const int SHORT_WAIT_LASTS = 10_000_000_000;

	public function __construct(private string $directory, private string $textLog = '') {
	}

	#[\Override]
	public function write(LogEvent $event) : void {
		$line = json_encode($event->fields(), JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";

		$this->locked(function (string $path) use ($line) : void {
			$stream = $this->open($path);

			try {
				if (fseek($stream, 0, SEEK_END) !== 0 || ($offset = ftell($stream)) === false || $offset < 0) {
					throw new \RuntimeException('Cannot seek in the JSON log.');
				}

				try {
					if (fwrite($stream, $line) !== strlen($line) || !fflush($stream)) {
						throw new \RuntimeException('Incomplete JSON log write.');
					}
				} catch (\Throwable $error) {
					// PHP warnings also throw under the dispatcher's error handler.
					ftruncate($stream, $offset);

					throw $error;
				}
			} finally {
				fclose($stream);
			}
		});
	}

	public function rotate(\DateTimeInterface $date, int $days) : void {
		$this->locked(function (string $path) use ($date, $days) : void {
			if (file_exists($path) || is_link($path)) {
				fclose($this->open($path));
				$archive = $path . '-' . $date->format('Ymd');
				$target  = $archive;

				for ($i = 1; file_exists($target) || is_link($target); $i++) {
					if ($i > 99) {
						throw new \RuntimeException('Too many rotations.');
					}

					$target = $archive . '-' . $i;
				}

				if (!rename($path, $target)) {
					throw new \RuntimeException('Cannot rotate the JSON log.');
				}
			}

			if ($days <= 0) {
				return;
			}

			$cutoff = \DateTimeImmutable::createFromInterface($date)->modify("-$days days")->format('Ymd');

			foreach (new \DirectoryIterator($this->directory) as $file) {
				if (preg_match('/^cacti\.jsonl-(\d{8})(?:-\d{1,2})?$/D', $file->getFilename(), $match)
					&& $match[1] < $cutoff && !$file->isLink() && $file->isFile()) {
					$this->check($file->getPathname(), false);

					if (!unlink($file->getPathname())) {
						throw new \RuntimeException('Cannot expire the JSON log.');
					}
				}
			}
		});
	}

	/** @param callable(string): void $operation */
	private function locked(callable $operation) : void {
		$dir = $this->directory;

		if ($dir === '' || str_contains($dir, '://') || str_starts_with($dir, '\\\\') || str_starts_with($dir, '//') || realpath($dir) !== $dir || !is_dir($dir)) {
			throw new \RuntimeException('Use a canonical local directory.');
		}

		foreach ([dirname(__DIR__, 2), $_SERVER['DOCUMENT_ROOT'] ?? ''] as $root) {
			if ($root === '') {
				continue;
			}

			$prefix = rtrim(realpath($root) ?: $root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

			if (strncasecmp($dir . DIRECTORY_SEPARATOR, $prefix, strlen($prefix)) === 0) {
				throw new \RuntimeException('Keep structured logs outside the application and web root.');
			}
		}

		if ($this->textLog !== '' && (realpath(dirname($this->textLog)) === $dir || dirname((string) realpath($this->textLog)) === $dir)) {
			throw new \RuntimeException('Use a dedicated directory for JSON logs.');
		}

		$this->check($dir, true);
		$path = $dir . DIRECTORY_SEPARATOR . self::FILE;
		$lock = $this->open($path . '.lock');

		/** @var int $shortUntil */
		static $shortUntil = 0;

		try {
			$start    = hrtime(true);
			$deadline = $start + ($start < $shortUntil ? self::SHORT_WAIT : self::LOCK_WAIT);

			do {
				if (flock($lock, LOCK_EX | LOCK_NB)) {
					$operation($path);

					return;
				}

				usleep(250);
			} while (hrtime(true) < $deadline);

			if ($start >= $shortUntil) {
				$shortUntil = hrtime(true) + self::SHORT_WAIT_LASTS;
			}

			throw new \RuntimeException('JSON log is busy.');
		} finally {
			fclose($lock);
		}
	}

	/** @return array<string|int, int> */
	private function check(string $path, bool $directory) : array {
		clearstatcache(true, $path);
		$stat = lstat($path);

		if (!$stat || ($stat['mode'] & 0170000) !== ($directory ? 0040000 : 0100000)
			|| (!$directory && $stat['nlink'] !== 1)
			|| (PHP_OS_FAMILY !== 'Windows' && (($stat['mode'] & 0027) !== 0
				|| !function_exists('posix_geteuid') || $stat['uid'] !== posix_geteuid()))) {
			throw new \RuntimeException('Unsafe JSON log path, owner or permissions.');
		}

		return $stat;
	}

	/** @return resource */
	private function open(string $path) {
		clearstatcache(true, $path);

		if (file_exists($path) || is_link($path)) {
			$this->check($path, false);
			$stream = fopen($path, 'r+b');
		} else {
			$mask = umask(0077);
			// Another process can create the file first; its warning is expected.
			set_error_handler(static fn () : bool => true);

			try {
				$stream = fopen($path, 'x+b');
			} finally {
				restore_error_handler();
				umask($mask);
			}

			if (!$stream) {
				$this->check($path, false);
				$stream = fopen($path, 'r+b');
			}
		}

		if (!$stream) {
			throw new \RuntimeException('Cannot open JSON log.');
		}

		$stat   = $this->check($path, false);
		$opened = fstat($stream);

		if (!$opened || $opened['dev'] !== $stat['dev'] || $opened['ino'] !== $stat['ino']) {
			fclose($stream);

			throw new \RuntimeException('JSON log changed during open.');
		}

		return $stream;
	}
}
