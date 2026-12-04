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

namespace Cacti\Sites;

require_once __DIR__ . '/SiteRepository.php';

/**
 * Site repository backed by the sites table and its host associations.
 */
final class DatabaseSiteRepository implements SiteRepository {
	/**
	 * Read one site row.
	 *
	 * @param mixed $id The site id.
	 *
	 * @return array<string, mixed>|bool The row, an empty array when it is missing, or false on a database error.
	 */
	public function find(mixed $id) : array|bool {
		return db_fetch_row_prepared('SELECT * FROM sites WHERE id = ?', [$id]);
	}

	/**
	 * Insert or update a site through sql_save().
	 *
	 * @param array<string, mixed> $values Column values; an empty id inserts a new site.
	 *
	 * @return mixed The saved site id, or a falsy value on failure.
	 */
	public function save(array $values) : mixed {
		return sql_save($values, 'sites');
	}

	/**
	 * Enable or disable one site.
	 *
	 * @param mixed $id       The site id.
	 * @param bool  $disabled True to disable the site, false to enable it.
	 *
	 * @return void
	 */
	public function setDisabled(mixed $id, bool $disabled) : void {
		if ($disabled) {
			db_execute_prepared('UPDATE sites SET disabled = "on" WHERE id = ?', [$id]);
		} else {
			db_execute_prepared('UPDATE sites SET disabled = "" WHERE id = ?', [$id]);
		}
	}

	/**
	 * Read a site's name.
	 *
	 * @param mixed $id The site id.
	 *
	 * @return mixed The name, or a falsy value when the site does not exist.
	 */
	public function name(mixed $id) : mixed {
		return db_fetch_cell_prepared('SELECT name FROM sites WHERE id = ?', [$id]);
	}

	/**
	 * List the active (not deleted) devices that use the sites.
	 *
	 * @param array<mixed> $ids The site ids.
	 *
	 * @return array<int, array<string, mixed>> Rows with the device id.
	 */
	public function activeDevices(array $ids) : array {
		$ids = array_values($ids);

		if (!count($ids)) {
			return [];
		}

		$rows = db_fetch_assoc_prepared("SELECT id FROM host WHERE deleted = '' AND site_id IN (" . $this->placeholders($ids) . ')', $ids);

		return is_array($rows) ? $rows : [];
	}

	/**
	 * List the tree branches that point at the sites.
	 *
	 * @param array<mixed> $ids The site ids.
	 *
	 * @return array<int, array<string, mixed>> Rows with id, graph_tree_id and site_id.
	 */
	public function branches(array $ids) : array {
		$ids = array_values($ids);

		if (!count($ids)) {
			return [];
		}

		$rows = db_fetch_assoc_prepared('SELECT id, graph_tree_id, site_id FROM graph_tree_items WHERE site_id > 0 AND site_id IN (' . $this->placeholders($ids) . ')', $ids);

		return is_array($rows) ? $rows : [];
	}

	/**
	 * Delete the site rows.
	 *
	 * @param array<mixed> $ids The site ids; an empty list deletes nothing.
	 *
	 * @return bool False when the database rejected the delete.
	 */
	public function delete(array $ids) : bool {
		$ids = array_values($ids);

		if (!count($ids)) {
			return true;
		}

		// Bind the ids so callers of this public method cannot inject SQL.
		return (bool) db_execute_prepared('DELETE FROM sites WHERE id IN (' . $this->placeholders($ids) . ')', $ids);
	}

	/**
	 * Clear the deleted sites from every device (deleted ones included) and discovery network.
	 *
	 * @param array<mixed> $ids The site ids; an empty list changes nothing.
	 *
	 * @return void
	 */
	public function detach(array $ids) : void {
		$ids = array_values($ids);

		if (!count($ids)) {
			return;
		}

		$placeholders = $this->placeholders($ids);

		db_execute_prepared("UPDATE host SET site_id = 0 WHERE site_id IN ($placeholders)", $ids);
		db_execute_prepared("UPDATE automation_networks SET site_id = 0 WHERE site_id IN ($placeholders)", $ids);
	}

	/**
	 * Build the placeholder list for a bound IN () clause.
	 *
	 * @param array<mixed> $ids The values to bind.
	 *
	 * @return string
	 */
	private function placeholders(array $ids) : string {
		return implode(',', array_fill(0, count($ids), '?'));
	}
}
