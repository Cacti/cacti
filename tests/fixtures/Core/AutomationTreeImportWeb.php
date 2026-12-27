<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * A web request that imports a tree rule whose tree path cannot be created
 * reports the failure with the rule name encoded for HTML, and writes neither
 * the rule nor any device rule that maps it. The command line reports the same
 * failure as plain text, which the in-process tests cover.
 *
 * The unchanged importers are loaded into this namespace, where the constant
 * below stands in for the global one the command line defines as false.
 */

namespace Cacti\Test\AutomationTreeImportWeb;

use FakeMySQLPDO;
use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 3);

require $root . '/tests/bootstrap-unit.php';
require_once $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/SourceSlice.php';
require_once $root . '/tests/Helpers/FakeMySQLPDO.php';
require_once $root . '/lib/api_automation.php';

const CACTI_WEB = true;

foreach (['automation_import_text', 'automation_tree_rule_save', 'automation_template_save', 'automation_tree_rule_import', 'automation_template_import'] as $function) {
	\cacti_fixture_source_function($root . '/lib/api_automation.php', $function, __NAMESPACE__);
}

$GLOBALS['passed'] = 0;

function check(bool $condition, string $label) : void {
	if (!$condition) {
		throw new RuntimeException('Failed: ' . $label);
	}

	$GLOBALS['passed']++;
}

global $database_sessions, $database_hostname, $database_port, $database_default;

$conn = new FakeMySQLPDO();
$conn->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
$conn->exec('CREATE TABLE graph_tree (id INTEGER PRIMARY KEY, name TEXT)');
$conn->exec('CREATE TABLE automation_tree_rules (id INTEGER PRIMARY KEY, hash TEXT, name TEXT, tree_id INTEGER, tree_item_id INTEGER)');
$conn->exec('CREATE TABLE host_template (id INTEGER PRIMARY KEY, hash TEXT, name TEXT)');
$conn->exec('CREATE TABLE automation_templates (id INTEGER PRIMARY KEY, hash TEXT, host_template INTEGER)');
$conn->exec('CREATE TABLE automation_templates_rules (id INTEGER PRIMARY KEY, hash TEXT, template_id INTEGER, rule_type INTEGER, rule_id INTEGER)');
$conn->exec("INSERT INTO host_template VALUES (1, 'host', 'Router')");
$conn->exec("INSERT INTO automation_templates VALUES (2, 'template', 1)");

$database_sessions["$database_hostname:$database_port:$database_default"] = $conn;

// A tree rule that names no tree to build its path in cannot be placed.
$rule = [
	'hash'            => 'tree-rule', 'name' => '<b>Edge</b>', 'tree_id' => 1, 'tree_item_id' => 0,
	'tree_rule_items' => [], 'tree_match_items' => [],
];

$result  = automation_tree_rule_import(['tree_rules' => [$rule]], true);
$failure = implode("\n", $result['failure'] ?? []);

check(cacti_sizeof($result['failure'] ?? []) === 1 && str_contains($failure, '&lt;b&gt;Edge&lt;/b&gt;') && !str_contains($failure, '<b>'), 'the tree rule failure encodes the rule name');
check((int) $conn->query('SELECT COUNT(*) FROM automation_tree_rules')->fetchColumn() === 0, 'a tree rule without a path is not stored');

$result  = automation_template_import(['device' => [[
	'hash'          => 'template',
	'host_template' => 'host',
	'graph_rules'   => [],
	'tree_rules'    => [$rule],
	'device_rules'  => [['hash' => 'mapping', 'rule_type' => 2, 'rule_id' => 'tree-rule']],
]]], true);
$failure = implode("\n", $result['failure'] ?? []);

check(str_contains($failure, '&lt;b&gt;Edge&lt;/b&gt;') && !str_contains($failure, '<b>'), 'the device rule import encodes the tree rule name');
check((int) $conn->query('SELECT COUNT(*) FROM automation_tree_rules')->fetchColumn() === 0, 'the device rule import stores no tree rule without a path');
check((int) $conn->query('SELECT COUNT(*) FROM automation_templates_rules')->fetchColumn() === 0, 'a device rule is not mapped to a tree rule that failed');
check(!str_contains($failure, 'Rule Item'), 'a device rule that maps a failed tree rule is skipped before its items are imported');

print json_encode(['assertions' => $GLOBALS['passed'], 'passed' => true], JSON_THROW_ON_ERROR) . "\n";
