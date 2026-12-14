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
*/

if (!class_exists('DataDebugSqliteRuntime')) {
	/**
	 * Shared SQLite PDO schema and query runtime used by the DataDebugView,
	 * UserGroupGraphPolicy, integration, and loopback HTTP E2E tests.
	 */
	final class DataDebugSqliteRuntime {
		/** @var PDO|null */
		public static $pdo = null;

		public static function open(string $dsn = 'sqlite::memory:') : PDO {
			$pdo = new PDO($dsn);
			$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
			self::$pdo = $pdo;

			return $pdo;
		}

		public static function createDataDebugSchema(PDO $pdo) : void {
			$pdo->exec('CREATE TABLE IF NOT EXISTS data_debug (id INTEGER PRIMARY KEY, started INTEGER, done INTEGER, user INTEGER, datasource INTEGER, info TEXT, issue TEXT)');
			$pdo->exec('CREATE TABLE IF NOT EXISTS data_template_data (local_data_id INTEGER PRIMARY KEY, name_cache TEXT, data_source_path TEXT, active TEXT, rrd_step INTEGER)');
		}

		public static function createGroupPermsSchema(PDO $pdo) : void {
			$pdo->exec('CREATE TABLE IF NOT EXISTS user_auth_group (id INTEGER PRIMARY KEY, name TEXT, enabled TEXT, policy_graphs INTEGER, policy_hosts INTEGER, policy_graph_templates INTEGER)');
			$pdo->exec('CREATE TABLE IF NOT EXISTS graph_templates_graph (local_graph_id INTEGER, graph_template_id INTEGER, title_cache TEXT, width INTEGER, height INTEGER)');
			$pdo->exec('CREATE TABLE IF NOT EXISTS graph_local (id INTEGER, host_id INTEGER, graph_template_id INTEGER, snmp_index TEXT, snmp_query_id INTEGER)');
			$pdo->exec('CREATE TABLE IF NOT EXISTS graph_templates (id INTEGER, name TEXT)');
			$pdo->exec('CREATE TABLE IF NOT EXISTS host (id INTEGER, description TEXT, disabled TEXT, deleted TEXT)');
			$pdo->exec('CREATE TABLE IF NOT EXISTS user_auth_group_perms (group_id INTEGER, item_id INTEGER, type INTEGER)');
			$pdo->exec('CREATE TABLE IF NOT EXISTS user_auth_perms (user_id INTEGER, item_id INTEGER, type INTEGER)');
		}

		public static function seedDefaultGroupPermsData(PDO $pdo) : void {
			$pdo->exec("INSERT INTO user_auth_group VALUES (3, 'Operators', 'on', 2, 2, 2), (4, 'Disabled Ops', '', 2, 2, 2)");
			$pdo->exec("INSERT INTO host VALUES (1, 'router', '', '')");
			$pdo->exec("INSERT INTO graph_templates VALUES (5, 'Traffic')");
			$pdo->exec("INSERT INTO graph_local VALUES (10, 1, 5, '', 0), (11, 1, 5, '', 0)");
			$pdo->exec("INSERT INTO graph_templates_graph VALUES (10, 5, 'router - eth0', 500, 120), (11, 5, 'router - eth1', 500, 120)");
			$pdo->exec('INSERT INTO user_auth_group_perms VALUES (3, 10, 1), (4, 10, 1)');
			$pdo->exec('INSERT INTO user_auth_perms VALUES (7, 11, 1)');
		}

		public static function tableExists(string $table) : bool {
			$stmt = self::$pdo->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?");
			$stmt->execute(array($table));

			return $stmt->fetchColumn() !== false;
		}

		public static function fetchAll(string $sql, ?PDO $pdo = null) : array {
			$conn = $pdo !== null ? $pdo : self::$pdo;

			return $conn->query($sql)->fetchAll(PDO::FETCH_ASSOC);
		}

		public static function fetchAssocPrepared(string $sql, array $params = array(), ?PDO $pdo = null) : array {
			$conn = $pdo !== null ? $pdo : self::$pdo;
			$stmt = $conn->prepare($sql);
			$stmt->execute(array_values($params));

			return $stmt->fetchAll(PDO::FETCH_ASSOC);
		}

		public static function fetchRowPrepared(string $sql, array $params = array(), ?PDO $pdo = null) : array {
			$conn = $pdo !== null ? $pdo : self::$pdo;
			$stmt = $conn->prepare($sql);
			$stmt->execute(array_values($params));
			$row = $stmt->fetch(PDO::FETCH_ASSOC);

			return is_array($row) ? $row : array();
		}

		public static function executePrepared(string $sql, array $params = array(), ?PDO $pdo = null) : bool {
			$conn = $pdo !== null ? $pdo : self::$pdo;
			$stmt = $conn->prepare($sql);

			return $stmt->execute(array_values($params));
		}

		public static function translate(string $text, array $args) : string {
			return empty($args) ? $text : vsprintf($text, $args);
		}

		public static function safeUnserialize($value) {
			if (!is_string($value) || $value === '') {
				return array();
			}

			return unserialize($value, array('allowed_classes' => false));
		}

		public static function installNamespaceErrorHandler($callback, string $namespace) {
			if (is_string($callback) && function_exists($namespace . '\\' . $callback)) {
				$callback = $namespace . '\\' . $callback;
			}

			return \set_error_handler($callback);
		}

		public static function fetchGroupPolicies(PDO $pdo, int $groupId) : array {
			return self::fetchAssocPrepared(
				"SELECT uag.id, 'group' AS type, uag.name,
					uag.policy_graphs, uag.policy_hosts, uag.policy_graph_templates
				FROM user_auth_group AS uag
				WHERE uag.enabled = 'on'
				AND uag.id = ?",
				array($groupId),
				$pdo
			);
		}

		public static function buildGraphPermsSql(array $details, string $sqlWhere) : string {
			return implode("\n", array(
				'SELECT gtg.local_graph_id, h.description,',
				'h.disabled, h.deleted, gt.name AS template_name,',
				'gtg.title_cache, gtg.width, gtg.height, gl.snmp_index, gl.snmp_query_id, ' . $details['sql_select'],
				'FROM graph_templates_graph AS gtg',
				'INNER JOIN graph_local AS gl ON gl.id = gtg.local_graph_id',
				'LEFT JOIN graph_templates AS gt ON gt.id = gl.graph_template_id',
				'LEFT JOIN host AS h ON h.id = gl.host_id',
				$details['sql_join'],
				$sqlWhere,
				'ORDER BY gtg.title_cache',
				'LIMIT 0,30'
			));
		}
	}
}
