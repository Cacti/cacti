<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Probe for the Copy action of User Management.  Runs the unchanged
 * form_actions() from user_admin.php in its own process, with a database
 * that either still holds the template user or no longer does, and reports
 * what the handler did.  The handler ends with exit, so the verdict is
 * printed on shutdown.
 */

namespace Cacti\Test\UserCopyMissingTemplate;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

// Started before the source slice loads, so a run for the changed-line gates credits it to user_admin.php.
require dirname(__DIR__) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__) . '/Helpers/SourceSlice.php';

$GLOBALS['probe'] = ['template_exists' => ($argv[1] ?? '') === 'present', 'copies' => [], 'messages' => [], 'redirect' => null];

function isrv(string $name) : bool {
	return in_array($name, ['selected_items', 'drp_action', 'new_username', 'new_realm', 'new_fullname'], true);
}

function gnrv(string $name, mixed $default = '') : mixed {
	return ['drp_action' => '2', 'selected_items' => 'serialized', 'new_username' => 'copied', 'new_realm' => 0, 'new_fullname' => 'Copied User'][$name] ?? $default;
}

function gfrv(string $name) : mixed {
	return gnrv($name);
}

function csrf_require_post() : void {
}

function sanitize_unserialize_selected_item(mixed $items) : int|false {
	return 42;
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return $GLOBALS['probe']['template_exists'] ? ['username' => 'template', 'realm' => 0] : [];
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return [];
}

function user_copy(string $template_user, string $new_user, int $template_realm = 0, int $new_realm = 0, bool $overwrite = false, array $data_override = []) : mixed {
	$GLOBALS['probe']['copies'][] = [$template_user, $new_user];

	return 43;
}

function raise_message(mixed $id) : void {
	$GLOBALS['probe']['messages'][] = $id;
}

function header(string $header) : void {
	$GLOBALS['probe']['redirect'] = $header;
}

register_shutdown_function(static function () : void {
	$probe = $GLOBALS['probe'];

	print json_encode(['copies' => $probe['copies'], 'messages' => $probe['messages'], 'redirect' => $probe['redirect'], 'error' => error_get_last()['message'] ?? null]) . PHP_EOL;
});

\cacti_fixture_source_function(dirname(__DIR__, 2) . '/user_admin.php', 'form_actions', __NAMESPACE__);

form_actions();
