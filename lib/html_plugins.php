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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Use the same status labels for the main and remote collectors.
 */
function plugin_status_label(string $name, int|string $status, array $labels) : string {
	if ($status == '-1') {
		$compat = plugin_is_compatible($name);

		return __esc('Not Compatible, \'%s\'', $compat['requires']);
	}

	return $status < -1 ? __('Plugin Error') : $labels[$status];
}

/**
 * Render the installed status and, when available, the update link.
 */
function plugin_status_cell(array $plugin, array $labels) : string {
	$row = "<td class='nowrap'>" . plugin_status_label($plugin['plugin'], $plugin['status'], $labels);

	if ($plugin['last_updated'] != '0000-00-00 00:00:00') {
		if (read_config_option('github_allow_unsafe') == 'on') {
			$newer = db_fetch_cell_prepared('SELECT COUNT(*)
				FROM plugin_available
				WHERE plugin = ?
				AND published_at > ?',
				[$plugin['plugin'], $plugin['last_updated']]);
		} else {
			$newer = db_fetch_cell_prepared('SELECT COUNT(*)
				FROM plugin_available
				WHERE plugin = ?
				AND last_updated > ?
				AND is_branch = 0',
				[$plugin['plugin'], $plugin['last_updated']]);
		}
	} else {
		$newer = 0;
	}

	if ($newer > 0) {
		$row .= ", <a class='pic deviceUp' href='" . htmle('plugins.php?action=list&state=6&type=3&filter=' . $plugin['plugin']) . "'>" . __('New Version') . '</a>';
	}

	if (POLLER_ID > 1) {
		if (isset($plugin['capabilities']) && (str_contains($plugin['capabilities'], 'remote_collect:1') || str_contains($plugin['capabilities'], 'remote_poller:1'))) {
			$row .= ' / ' . plugin_status_label($plugin['plugin'], $plugin['remote_status'], $labels);
		} else {
			$row .= ' / ' . __('N/A');
		}
	}

	return $row . '</td>';
}
