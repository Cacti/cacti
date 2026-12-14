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

/** The outcome of one plugin operation; the message is safe to show an administrator. */
final readonly class PluginResult {
	/**
	 * @param bool   $ok          Whether the operation succeeded.
	 * @param string $message     What happened, for the administrator.
	 * @param string $fromVersion The plugin version before the operation.
	 * @param string $toVersion   The plugin version after it, or the archive it produced.
	 * @param int    $archiveId   The archive taken of the previous files, 0 when none was.
	 */
	public function __construct(public bool $ok, public string $message, public string $fromVersion = '', public string $toVersion = '', public int $archiveId = 0) {
	}

	/**
	 * Creates a failed result.
	 *
	 * @param string $message     Why it failed.
	 * @param string $fromVersion The plugin version before the operation.
	 * @param string $toVersion   The version it would have become.
	 *
	 * @return self The result.
	 */
	public static function failed(string $message, string $fromVersion = '', string $toVersion = '') : self {
		return new self(false, $message, $fromVersion, $toVersion);
	}
}
