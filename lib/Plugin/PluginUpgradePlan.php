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
 * A plugin upgrade waiting to run: the versions on either side, the archive
 * taken before the new files went in, and the state to put back if it fails.
 *
 * A Load or Restore that changes an installed plugin's version records one.
 * The upgrade runs in a later request or process, so it loads the plugin's
 * new setup.php rather than a copy an earlier hook already included.
 */
final readonly class PluginUpgradePlan {
	/** The settings key prefix that holds a pending plan. */
	public const SETTING = 'plugin_upgrade_pending_';

	/**
	 * @param string $plugin      The plugin directory name.
	 * @param string $fromVersion The version recorded before the files changed.
	 * @param string $toVersion   The version of the files now in place.
	 * @param int    $archiveId   The archive of the previous files, 0 when there is none.
	 * @param int    $priorStatus The plugin_config status to put back.
	 */
	public function __construct(public string $plugin, public string $fromVersion, public string $toVersion, public int $archiveId, public int $priorStatus) {
	}

	/**
	 * Whether the plan moves to an older version.
	 *
	 * @return bool True for a downgrade.
	 */
	public function isDowngrade() : bool {
		return $this->fromVersion !== '' && $this->toVersion !== '' && cacti_version_compare($this->toVersion, $this->fromVersion, '<');
	}

	/**
	 * Stores the plan until the upgrade runs.
	 */
	public function save() : void {
		set_config_option(self::SETTING . $this->plugin, json_encode([
			'from'    => $this->fromVersion,
			'to'      => $this->toVersion,
			'archive' => $this->archiveId,
			'status'  => $this->priorStatus,
		], JSON_THROW_ON_ERROR));
	}

	/**
	 * Removes a stored plan.
	 *
	 * @param string $plugin The plugin directory name.
	 */
	public static function clear(string $plugin) : void {
		db_execute_prepared('DELETE FROM settings WHERE name = ?', [self::SETTING . $plugin]);
	}

	/**
	 * Reads a stored plan.
	 *
	 * @param string $plugin The plugin directory name.
	 *
	 * @return self|null The plan, or null when none is stored or it is unreadable.
	 */
	public static function load(string $plugin) : ?self {
		$value = db_fetch_cell_prepared('SELECT value FROM settings WHERE name = ?', [self::SETTING . $plugin]);
		$data  = is_string($value) && $value !== '' ? json_decode($value, true) : null;

		if (!is_array($data) || !isset($data['from'], $data['to'], $data['archive'], $data['status'])) {
			return null;
		}

		return new self($plugin, (string) $data['from'], (string) $data['to'], (int) $data['archive'], (int) $data['status']);
	}
}
