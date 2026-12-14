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

/** A file system operation that failed, with the path and the operation it failed on. */
class CactiFilesystemException extends RuntimeException {
	private readonly string $path;

	/**
	 * @param string         $message   what went wrong
	 * @param string         $path      the path the operation was applied to
	 * @param string         $operation the operation, such as 'copy' or 'remove'
	 * @param Throwable|null $previous  the error that caused this one
	 */
	public function __construct(string $message, string $path = '', private readonly string $operation = '', ?Throwable $previous = null) {
		parent::__construct($message, 0, $previous);

		// A null byte would truncate the path in logs, so show it as text.
		$this->path = str_replace("\0", '\\0', $path);
	}

	/** The path the operation was applied to; a null byte is shown as \0. */
	public function getPath(): string {
		return $this->path;
	}

	/** The operation that failed. */
	public function getOperation(): string {
		return $this->operation;
	}
}
