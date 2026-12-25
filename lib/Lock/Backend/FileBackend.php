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

namespace Cacti\Lock\Backend;

use Cacti\Lock\Capabilities;
use Cacti\Lock\Exception\LockBackendFailure;
use Cacti\Lock\Exception\LockMisuse;
use Cacti\Lock\Exception\LockTampered;
use Cacti\Lock\Key;
use Cacti\Lock\Lease;
use Cacti\Lock\LockBackend;
use Cacti\Lock\Mode;
use Cacti\Lock\Wait;

/**
 * Locks kept with flock() on one file per name in a lock directory.
 *
 * The kernel lets go of a flock() when its process ends, however it ends, so
 * a crashed holder never leaves a stale lock; locks have no lease. Files are
 * opened for reading and writing where the user may write them (NFS emulates
 * flock() with fcntl() locks, and an exclusive one needs a writable file),
 * read-only otherwise, never truncated, and close-on-exec, so programs the
 * holder starts do not keep the lock.
 *
 * Before using the directory the backend checks it, in this order:
 * - a directory that is a symbolic link is tampering;
 * - a directory anyone can write to (others write) is tampering;
 * - a directory owned by anyone but root, the running user or the service
 *   user (by default the owner of the parent directory) is unusable
 *   (LockBackendFailure), as when root runs the poller by hand and the cache
 *   directory is root's but the service user created the lock directory;
 *   nothing in such a directory is used;
 * - a directory its group can write to is unusable, as after a broad
 *   chmod g+w of the Cacti tree;
 * - a directory that cannot be created, entered or read is unusable.
 * It then works inside the directory (chdir) after checking that it entered
 * the directory it checked, so swapping the directory path afterwards has no
 * effect. Inside, a lock path that is not a regular file is tampering, the
 * file is created if missing and opened, and a path that no longer names
 * the opened file is tampering.
 *
 * Only a process running as the directory's owner creates a missing lock
 * file; any other user (root using the service user's directory, say) only
 * opens one that exists, and otherwise reports the directory as unusable.
 * An unusable directory, which includes something other than a directory at
 * the lock path or a lock file that cannot be opened, leaves a Cacti run to
 * the database named lock alone (see cacti_run_lock()).
 *
 * Residual risk: PHP cannot open, even with the exclusive "x" mode, without
 * following a symbolic link. A link planted by the directory owner itself,
 * or by root, between the check and the creating open can make the owner's
 * process create an empty file where the link points, with the owner's own
 * rights. The lock is still refused.
 *
 * On Windows the owner and mode checks and close-on-exec do not apply.
 * Lock files stay after release, so waiting processes keep locking one file.
 */
final class FileBackend implements LockBackend {
	private readonly string $directory;

	/** @var list<int> */
	private readonly array $owners;

	private readonly ?int $runningAs;

	/** @var \WeakMap<Key, array{handle: resource, mode: Mode}> */
	private readonly \WeakMap $open;

	/**
	 * @param ?int $serviceUser The uid Cacti runs its poller as; the owner of
	 *                          the parent directory by default.
	 * @param ?int $runningAs   The uid of this process; posix_geteuid() by default,
	 *                          which needs ext-posix everywhere except Windows.
	 */
	public function __construct(string $directory, ?int $serviceUser = null, ?int $runningAs = null) {
		if ($directory === '') {
			throw new LockMisuse('The lock directory cannot be empty.');
		}

		$this->directory = rtrim($directory, '/');
		$this->runningAs = $runningAs ?? (self::posix() ? self::effectiveUid() : null);
		$serviceUser ??= self::ownerOf(dirname($this->directory));
		$this->owners    = array_values(array_unique(array_filter([0, $this->runningAs, $serviceUser], static fn (?int $uid) : bool => $uid !== null)));
		$this->open      = new \WeakMap();
	}

	#[\Override]
	public function capabilities() : Capabilities {
		return new Capabilities(shared: true, blocking: true);
	}

	public function directory() : string {
		return $this->directory;
	}

	/**
	 * The uids that may own the lock directory.
	 *
	 * @return list<int>
	 */
	public function owners() : array {
		return $this->owners;
	}

	/**
	 * The lock file for $key: up to 40 safe characters of the name, then the
	 * SHA-256 of the whole name, so different names never share a file.
	 */
	public function fileName(Key $key) : string {
		return preg_replace('/[^A-Za-z0-9._-]/', '_', substr($key->name, 0, 40)) . '-' . hash('sha256', $key->name) . '.lock';
	}

	#[\Override]
	public function claim(Key $key, Mode $mode, Wait $wait, ?float $lifetime) : ?Lease {
		$operation = ($mode === Mode::Shared ? LOCK_SH : LOCK_EX) | ($wait->blocks ? 0 : LOCK_NB);
		$known     = $this->open[$key] ?? null;
		$handle    = $known['handle'] ?? $this->openFile($key);

		if (flock($handle, $operation, $wouldBlock)) {
			$this->open[$key] = ['handle' => $handle, 'mode' => $mode];

			return Lease::forever();
		}

		// A failed conversion may have dropped the lock already held; a shared
		// holder takes its shared lock back, anything else lets go.
		if ($known === null || $known['mode'] !== Mode::Shared || !flock($handle, LOCK_SH | LOCK_NB)) {
			fclose($handle);
			unset($this->open[$key]);
		}

		// Anything but "held elsewhere" (a file system without locking, say) is a failure.
		$wouldBlock === 1 || throw new LockBackendFailure(sprintf('flock() failed on the lock file "%s/%s".', $this->directory, $this->fileName($key)));

		return null;
	}

	#[\Override]
	public function renew(Key $key, float $lifetime) : ?Lease {
		return $this->holds($key) ? Lease::forever() : null;
	}

	#[\Override]
	public function release(Key $key) : bool {
		$known = $this->open[$key] ?? null;

		if ($known === null) {
			return false;
		}

		flock($known['handle'], LOCK_UN);
		fclose($known['handle']);
		unset($this->open[$key]);

		return true;
	}

	#[\Override]
	public function holds(Key $key) : bool {
		return isset($this->open[$key]);
	}

	/**
	 * Runs $work with the current directory set to $directory, provided it is
	 * the directory described by $checked (same device and inode), and comes
	 * back to the previous directory afterwards. When the previous directory
	 * cannot be named (it was removed, say) the process stays where it is
	 * rather than moving to a guessed directory.
	 *
	 * @template T
	 *
	 * @param array<int|string, int> $checked lstat() of the directory as it was checked
	 * @param \Closure(): T          $work
	 *
	 * @return T
	 */
	public static function inside(string $directory, array $checked, \Closure $work) : mixed {
		$error    = '';
		$previous = getcwd();

		self::quietly(static fn () : bool => chdir($directory), $error) || throw new LockBackendFailure(sprintf('Cannot enter the lock directory "%s": %s', $directory, $error));

		try {
			$entered = stat('.') ?: throw new LockBackendFailure(sprintf('Cannot inspect the lock directory "%s".', $directory));

			if ($entered['dev'] !== $checked['dev'] || $entered['ino'] !== $checked['ino']) {
				throw new LockTampered(sprintf('The lock directory "%s" changed while it was being entered.', $directory));
			}

			return $work();
		} finally {
			$previous === false || chdir($previous);
		}
	}

	/**
	 * Whether $handle is open on the regular file $path names now.
	 *
	 * @param resource $handle
	 */
	public static function sameFile(mixed $handle, string $path) : bool {
		$error  = '';
		$opened = fstat($handle);
		// The name may have changed since the pre-open lstat().
		clearstatcache();
		$named = self::quietly(static fn () : array|false => lstat($path), $error);

		// 0o170000 masks the file type in a stat() mode; 0o100000 is a regular file.
		return $opened !== false
			&& $named !== false
			&& ($named['mode'] & 0o170000) === 0o100000
			&& $opened['dev']              === $named['dev']
			&& $opened['ino']              === $named['ino'];
	}

	/**
	 * @return resource
	 */
	private function openFile(Key $key) : mixed {
		$checked = $this->checkDirectory();
		$file    = $this->fileName($key);
		$path    = $this->directory . '/' . $file;

		// Only the owner of the directory creates files in it: anyone else (root
		// using the service user's directory, say) could be steered by a link
		// into creating a file elsewhere with its own rights.
		$mayCreate = !self::posix() || $this->runningAs === $checked['uid'];

		return self::inside($this->directory, $checked, static function () use ($file, $path, $mayCreate) : mixed {
			// A previous open may have resolved a link that another process
			// has since replaced. PHP caches the absolute name even for fopen()
			// relative to the checked directory.
			clearstatcache(true, getcwd() . DIRECTORY_SEPARATOR . $file);
			$error = '';
			$found = self::quietly(static fn () : array|false => lstat($file), $error);

			if ($found !== false && ($found['mode'] & 0o170000) !== 0o100000) {
				throw new LockTampered(sprintf('The lock file "%s" is not a regular file.', $path));
			}

			if ($found === false) {
				$mayCreate || throw new LockBackendFailure(sprintf('The lock file "%s" does not exist, and only the owner of the lock directory creates lock files.', $path));
				$created = self::quietly(static fn () : mixed => fopen($file, 'x'), $error);
				$created === false || fclose($created);
			}

			return self::openRegular($file, $path);
		});
	}

	/**
	 * Opens $file and checks the handle is still on the regular file it names,
	 * so a file swapped in after it was checked is refused. It does not check
	 * the directory: call it only inside() a directory checkDirectory() passed.
	 *
	 * @param string $path The full path, for messages
	 *
	 * @return resource
	 */
	public static function openRegular(string $file, string $path) : mixed {
		$error = '';

		$flags = self::posix() ? 'ne' : '';

		// Non-blocking, so a pipe swapped in cannot stall the open. Writable
		// where allowed, without creating or truncating; read-only otherwise.
		$handle = self::quietly(static fn () : mixed => fopen($file, 'r+' . $flags), $error)
			?: self::quietly(static fn () : mixed => fopen($file, 'r' . $flags), $error)
			?: throw new LockBackendFailure(sprintf('Cannot open the lock file "%s": %s', $path, $error));

		// $handle is closed as the exception unwinds this frame.
		if (!self::sameFile($handle, $file)) {
			throw new LockTampered(sprintf('The lock file "%s" changed while it was being opened.', $path));
		}

		return $handle;
	}

	/**
	 * Creates the lock directory if needed and checks it.
	 *
	 * @return array<int|string, int> lstat() of the directory
	 */
	private function checkDirectory() : array {
		$directory = $this->directory;
		$error     = '';

		if (is_link($directory)) {
			throw new LockTampered(sprintf('The lock directory "%s" is a symbolic link.', $directory));
		}

		if (!is_dir($directory) && !self::quietly(static fn () : bool => mkdir($directory, 0700, true), $error) && !is_dir($directory)) {
			throw new LockBackendFailure(sprintf('Cannot create the lock directory "%s": %s', $directory, $error));
		}

		$checked = self::quietly(static fn () : array|false => lstat($directory), $error) ?: throw new LockBackendFailure(sprintf('Cannot inspect the lock directory "%s": %s', $directory, $error));

		// Windows reports no POSIX owner or mode to check.
		if (self::posix()) {
			$this->checkOwnership($directory, $checked);
		}

		return $checked;
	}

	/**
	 * @param array<int|string, int> $checked
	 */
	private function checkOwnership(string $directory, array $checked) : void {
		$mode = $checked['mode'] & 0o777;

		if (($mode & 0o002) !== 0) {
			throw new LockTampered(sprintf('The lock directory "%s" is writable by others (mode %o).', $directory, $mode));
		}

		// The service user is only a guess (the owner of the parent directory),
		// so another owner is a mismatch to report, not proof of tampering.
		if (!in_array($checked['uid'], $this->owners, true)) {
			throw new LockBackendFailure(sprintf('The lock directory "%s" belongs to uid %d, which is neither root, the running user nor the service user.', $directory, $checked['uid']));
		}

		// Group write access is usually a broad chmod of the Cacti tree rather
		// than an attack: the directory is not trusted, but it is not tampering.
		if (($mode & 0o020) !== 0) {
			throw new LockBackendFailure(sprintf('The lock directory "%s" is writable by its group (mode %o); remove that with chmod g-w.', $directory, $mode));
		}
	}

	private static function ownerOf(string $path) : ?int {
		$error = '';
		$owner = self::quietly(static fn () : int|false => fileowner($path), $error);

		return $owner === false ? null : $owner;
	}

	/**
	 * The ownership checks need the effective uid; without ext-posix it is
	 * unknown, so refuse cleanly instead of calling an undefined function.
	 */
	private static function effectiveUid() : int {
		return function_exists('posix_geteuid') ? posix_geteuid() : throw new LockBackendFailure('The file lock backend needs the posix extension to learn which user it runs as.');
	}

	private static function posix() : bool {
		return PHP_OS_FAMILY !== 'Windows';
	}

	/**
	 * Runs a file-system call and keeps its warning as text for the error
	 * message, instead of passing it to the error handler.
	 *
	 * @template T
	 *
	 * @param \Closure(): T $call
	 *
	 * @return T
	 */
	private static function quietly(\Closure $call, string &$error) : mixed {
		set_error_handler(static function (int $level, string $message) use (&$error) : bool {
			$error = $message;

			return true;
		});

		try {
			return $call();
		} finally {
			restore_error_handler();
		}
	}
}
