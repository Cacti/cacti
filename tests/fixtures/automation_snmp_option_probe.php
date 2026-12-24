<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

namespace AutomationSnmpOptionFixture;

/*
 * Exercises automation_duplicate_snmp_option() and automation_snmp_item_edit()
 * from automation_snmp.php against an in-memory SQLite copy of the two tables.
 * argv[1]: duplicate-existing | duplicate-missing | edit-new | edit-zero | edit-existing
 */

require dirname(__DIR__, 2) . '/include/global_constants.php';
require dirname(__DIR__) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__) . '/Helpers/SourceSlice.php';

$mode = $argv[1] ?? 'duplicate-existing';
$messages = [];
$hidden = [];
$header = '';
$request = [];

$pdo = new \PDO('sqlite::memory:');
$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE automation_snmp (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT "")');
$pdo->exec('CREATE TABLE automation_snmp_items (id INTEGER PRIMARY KEY AUTOINCREMENT, snmp_id INTEGER NOT NULL DEFAULT 0,
	sequence INTEGER NOT NULL DEFAULT 0, snmp_version INTEGER NOT NULL DEFAULT 1, snmp_community TEXT NOT NULL DEFAULT "",
	snmp_port INTEGER NOT NULL DEFAULT 161, snmp_timeout INTEGER NOT NULL DEFAULT 500, snmp_retries INTEGER NOT NULL DEFAULT 3,
	max_oids INTEGER DEFAULT 10, bulk_walk_size INTEGER DEFAULT -1, snmp_username TEXT, snmp_password TEXT,
	snmp_auth_protocol TEXT DEFAULT "", snmp_priv_passphrase TEXT DEFAULT "", snmp_priv_protocol TEXT DEFAULT "",
	snmp_context TEXT DEFAULT "", snmp_engine_id TEXT DEFAULT "")');
$pdo->exec('INSERT INTO automation_snmp (id, name) VALUES (3, "Lab")');
$pdo->exec('INSERT INTO automation_snmp_items (id, snmp_id, sequence, snmp_community, max_oids, bulk_walk_size)
	VALUES (11, 3, 1, "public", 20, 40)');

function query(string $sql, array $params = []): \PDOStatement {
	$statement = $GLOBALS['pdo']->prepare($sql);
	$statement->execute(array_values($params));
	return $statement;
}

function db_fetch_cell_prepared(string $sql, array $params = []): mixed {
	return query($sql, $params)->fetchColumn();
}

function db_fetch_row_prepared(string $sql, array $params = []): array|false {
	$row = query($sql, $params)->fetch(\PDO::FETCH_ASSOC);
	return $row === false ? [] : $row;
}

function db_execute_prepared(string $sql, array $params = []): bool {
	query($sql, $params);
	return true;
}

function sql_save(array $save, string $table): int {
	$columns = array_keys($save);
	$values = array_values($save);
	if (empty($save['id'])) {
		unset($save['id']);
		$columns = array_keys($save);
		$values = array_values($save);
	}
	query('INSERT INTO ' . $table . ' (' . implode(',', $columns) . ') VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')', $values);
	return (int) $GLOBALS['pdo']->lastInsertId();
}

function raise_message(mixed $id, mixed ...$args): void {
	$GLOBALS['messages'][] = $id;
}

function cacti_sizeof(mixed $value): int {
	return is_array($value) ? count($value) : 0;
}

function __(string $text, mixed ...$args): string {
	return $text;
}

function __esc(string $text, mixed ...$args): string {
	return vsprintf(str_replace('%s', '%s', $text), array_map('strval', $args));
}

function isset_request_var(string $name): bool {
	return isset($GLOBALS['request'][$name]);
}

function isempty_request_var(string $name): bool {
	return empty($GLOBALS['request'][$name]);
}

function get_request_var(string $name, mixed $default = ''): mixed {
	return $GLOBALS['request'][$name] ?? $default;
}

function get_filter_request_var(string $name): mixed {
	if (isset($GLOBALS['request'][$name])) {
		$GLOBALS['request'][$name] = (int) $GLOBALS['request'][$name];
		return $GLOBALS['request'][$name];
	}
	return '';
}

function get_sequence(mixed $id, string $field, string $table, string $where): int {
	return (int) query("SELECT IFNULL(MAX($field), 0) + 1 FROM $table WHERE $where")->fetchColumn();
}

function form_start(mixed ...$args): void {
}

function html_start_box(mixed $label, mixed ...$args): void {
	$GLOBALS['header'] = $label;
}

function html_end_box(mixed ...$args): void {
}

function snmp_auth_protocol_options(mixed $value): array {
	return ['SHA' => 'SHA'];
}

function snmp_priv_protocol_options(mixed $value): array {
	return ['AES' => 'AES'];
}

function snmp_md5_des_enabled(): bool {
	return true;
}

function read_config_option(string $name): string {
	return '';
}

function form_snmp_secret_fields(array &$fields, mixed $id): void {
}

function inject_form_variables(array &$fields, mixed $values = []): array {
	$GLOBALS['injected'] = $values;
	return $fields;
}

function draw_edit_form(array $form): void {
}

function form_hidden_box(string $name, mixed $value, mixed $default): void {
	$GLOBALS['hidden'][$name] = (string) $value;
}

function form_save_button(mixed ...$args): void {
}

final class CactiSecureHeaders {
	public static function getNonceAttribute(): string {
		return '';
	}
}

$snmp_auth_protocols = $snmp_priv_protocols = $snmp_versions = $snmp_security_levels = [];
$fields_snmp_item_with_retry = ['snmp_auth_protocol' => [], 'snmp_priv_protocol' => []];
$injected = null;

\cacti_fixture_source_function(dirname(__DIR__, 2) . '/automation_snmp.php', 'automation_duplicate_snmp_option', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 2) . '/automation_snmp.php', 'automation_snmp_item_edit', __NAMESPACE__);

$result = [];

if (str_starts_with($mode, 'duplicate')) {
	automation_duplicate_snmp_option($mode === 'duplicate-missing' ? 99 : 3, '<name> (1)');
	$result['options'] = query('SELECT id, name FROM automation_snmp ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
	$result['items'] = query('SELECT snmp_id, max_oids, bulk_walk_size FROM automation_snmp_items ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
} else {
	$request = ['id' => '3'];
	if ($mode === 'edit-zero') {
		$request['item_id'] = '0';
	} elseif ($mode === 'edit-existing') {
		$request['item_id'] = '11';
	} elseif ($mode === 'edit-missing') {
		$request['id'] = '99';
	} elseif ($mode === 'edit-noid') {
		$request = [];
	}
	ob_start();
	automation_snmp_item_edit();
	ob_end_clean();
	$result['hidden'] = $hidden;
	$result['header'] = $header;
	$result['injected'] = $injected;
}

$result['messages'] = $messages;
print json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL;
