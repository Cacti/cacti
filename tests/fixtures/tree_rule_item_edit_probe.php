<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

namespace TreeRuleItemEditFixture;

/*
 * Opens the Tree Rule action item editor for an item id that does not exist
 * (a stale link) with "Show Created Trees" on, and reports PHP warnings and
 * whether the matching-tree preview was drawn for the missing item. The page
 * output is returned too, for the inline script it prints.
 */

require dirname(__DIR__, 2) . '/include/global_constants.php';
require dirname(__DIR__) . '/Helpers/SourceSlice.php';

$request = ['id' => 5, 'item_id' => 404, 'rule_type' => AUTOMATION_RULE_TYPE_TREE_ACTION];
$_SESSION = ['automation_tree_rules_show_trees' => true];
$warnings = [];
$previews = 0;

// the function embeds a script whose closing braces sit in column one, so
// slice up to the next section banner rather than the first such brace
\cacti_fixture_source_block(dirname(__DIR__, 2) . '/automation_tree_rules.php', __NAMESPACE__,
	'/^(function automation_tree_rules_item_edit\(\) \{.*?)^\/\* -+\n Rule Functions/ms');

function get_filter_request_var(string $name): mixed {
	return $GLOBALS['request'][$name] ?? '';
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

function cacti_sizeof(mixed $value): int {
	return is_array($value) ? count($value) : 0;
}

function kill_session_var(string $name): void {
}

function db_fetch_row_prepared(string $sql, array $params = []): array {
	return [];
}

function html_escape(mixed $value): string {
	return (string) $value;
}

function __(string $text, mixed ...$args): string {
	return $text;
}

// the editor stops unless the rule and item exist; the item form is drawn
function global_item_edit(mixed ...$args): bool {
	return true;
}

function form_hidden_box(mixed ...$args): void {
}

function form_save_button(mixed ...$args): void {
}

function display_matching_trees(mixed ...$args): void {
	$GLOBALS['previews']++;
}

final class CactiSecureHeaders {
	public static function getNonceAttribute(): string {
		return '';
	}
}

set_error_handler(static function (int $errno, string $message): bool {
	$GLOBALS['warnings'][] = $message;
	return true;
});

ob_start();
automation_tree_rules_item_edit();
$script = (string) ob_get_clean();

print json_encode(['warnings' => $warnings, 'previews' => $previews, 'script' => $script], JSON_THROW_ON_ERROR) . PHP_EOL;
