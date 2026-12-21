<?php

declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Console\Command;

use PDO;
use PDOStatement;

// The commands execute their own SQL against a fresh in-memory database per test.
final class PermissionsFixture {
	public static PDO $db;
	public static array $listed      = [];
	public static array $invalidated = [];
	public static array $groupsReset = [];
	public static array $saved       = [];
	public static array $copied      = [];
	public static int $switches      = 0;
	public static bool $saveFails    = false;
	public static bool $writeFails   = false;
	public static bool $copyFails    = false;
	public static bool $skipInsert   = false;
	public static bool $coldStart    = false;

	public static function initialize(): void {
		self::$db = new PDO('sqlite::memory:');
		self::$db->exec("
			CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, realm INTEGER);
			INSERT INTO user_auth VALUES (7,'reader',0),(8,'external',1);
			CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, name TEXT);
			INSERT INTO user_auth_group VALUES (9,'Operators');
			CREATE TABLE user_auth_perms (user_id INTEGER, item_id INTEGER, type INTEGER, PRIMARY KEY(user_id,item_id,type));
			CREATE TABLE user_auth_group_perms (group_id INTEGER, item_id INTEGER, type INTEGER, PRIMARY KEY(group_id,item_id,type));
			CREATE TABLE graph_templates_graph (local_graph_id INTEGER);
			INSERT INTO graph_templates_graph VALUES (11);
			CREATE TABLE graph_tree (id INTEGER);
			INSERT INTO graph_tree VALUES (12);
			CREATE TABLE host (id INTEGER, hostname TEXT);
			INSERT INTO host VALUES (13,'edge');
			CREATE TABLE graph_templates (id INTEGER);
			INSERT INTO graph_templates VALUES (14);
		");
	}

	public static function query(string $sql, array $params): PDOStatement {
		$statement = self::$db->prepare($sql);
		$statement->execute($params);

		return $statement;
	}
}

function db_switch_remote_to_main(): void {
	PermissionsFixture::$switches++;
}

function db_fetch_cell_prepared(string $sql, array $params): mixed {
	return PermissionsFixture::query($sql, $params)->fetchColumn();
}

function db_fetch_row_prepared(string $sql, array $params): mixed {
	return PermissionsFixture::query($sql, $params)->fetch(PDO::FETCH_ASSOC);
}

function db_execute_prepared(string $sql, array $params): bool {
	if (PermissionsFixture::$writeFails) {
		return false;
	}

	PermissionsFixture::query($sql, $params);

	return true;
}

function reset_user_perms(int $id): void {
	PermissionsFixture::$invalidated[] = $id;
}

function reset_group_perms(int $id): void {
	PermissionsFixture::$groupsReset[] = $id;
}

function sql_save(array $record, string $table): int|false {
	PermissionsFixture::$saved[] = [$table, $record];

	return PermissionsFixture::$saveFails ? false : 17;
}

function user_copy(string $source, string $target, int $from, int $to, bool $overwrite, array $data): bool {
	PermissionsFixture::$copied[] = [$source, $target, $from, $to, $overwrite, $data];

	if (PermissionsFixture::$copyFails) {
		return false;
	}

	if (!PermissionsFixture::$skipInsert) {
		PermissionsFixture::query('INSERT INTO user_auth (username,realm) VALUES (?,?)', [$target, $to]);
	}

	return true;
}

function getHosts(): array {
	return [['id' => 13, 'hostname' => 'edge']];
}

function getGraphTemplates(): array {
	return [['id' => 14, 'name' => 'Traffic']];
}

function displayGroups(bool $quiet): void {
	PermissionsFixture::$listed[] = ['groups', $quiet];
}

function displayUsers(bool $quiet): void {
	PermissionsFixture::$listed[] = ['users', $quiet];
}

function displayTrees(bool $quiet): void {
	PermissionsFixture::$listed[] = ['trees', $quiet];
}

function displayHosts(array $hosts, bool $quiet): void {
	PermissionsFixture::$listed[] = ['hosts', $quiet, $hosts];
}

function displayGraphTemplates(array $templates, bool $quiet): void {
	PermissionsFixture::$listed[] = ['graph-templates', $quiet, $templates];
}

function displayHostGraphs(int $id, bool $quiet): void {
	PermissionsFixture::$listed[] = ['graphs', $quiet, $id];
}

function db_get_permissions(bool $includeUnknown = false): array {
	return ['Metrics' => ['SELECT' => true, 'DELETE' => false] + ($includeUnknown ? ['OTHER' => 1] : [])];
}

function db_get_grants(): array {
	return [['GRANT SELECT ON Metrics.*']];
}

function function_exists(string $name): bool {
	return ($name !== 'get_cacti_cli_version' || !PermissionsFixture::$coldStart) && \function_exists($name);
}
