<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\GraphAreaDisabledDevice;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * Draws both graph areas from rows that name no device, as the data query
 * grouping of a device in the tree view passes them. The production functions
 * are loaded unchanged; only their I/O boundaries are stubbed. Graph 4 was
 * deleted after the list was read.
 */

class CactiSecureHeaders {
	public static function getNonceAttribute() : string {
		return '';
	}
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return [
		1 => ['host_id' => 51, 'disabled' => 'on'],
		2 => ['host_id' => 52, 'disabled' => ''],
		3 => ['host_id' => 0, 'disabled' => null],
	][$params[0]] ?? [];
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function htmle(mixed $value) : string {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function html_escape_attr(mixed $value) : string {
	return htmle($value);
}

function read_config_option(string $name) : string {
	return '';
}

function read_user_setting(string $name) : int {
	return 2;
}

function get_current_page() : string {
	return 'graph_view.php';
}

function get_current_graph_start() : int {
	return 1000;
}

function get_current_graph_end() : int {
	return 2000;
}

function is_realm_allowed(int $realm) : bool {
	return false;
}

$warnings = [];

set_error_handler(static function (int $level, string $message) use (&$warnings) : bool {
	$warnings[] = $message;

	return true;
});

$marks = [];

foreach (['html_graph_area', 'html_graph_thumbnail_area'] as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/html.php', $function, __NAMESPACE__);

	$graphs = [];

	foreach ([1, 2, 3, 4] as $id) {
		$graphs[] = ['local_graph_id' => $id, 'width' => 500, 'height' => 100, 'title_cache' => 'Graph ' . $id];
	}

	ob_start();
	(__NAMESPACE__ . '\\' . $function)($graphs);
	preg_match_all("/data-disabled='(\w+)'/", (string) ob_get_clean(), $matches);

	$marks[$function] = $matches[1];
}

print json_encode(['marks' => $marks, 'warnings' => $warnings], JSON_THROW_ON_ERROR) . "\n";
