<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * grow_dhtml_trees() prints the script that leaves the Tree view when the tree
 * loads the login page instead of its branches. The text it looks for is the
 * translated login prompt, printed through json_encode() so a quote or a
 * non-ASCII letter in a translation cannot break the script. The unchanged
 * function runs with its database and page helpers stubbed.
 */

namespace Cacti\Test\TreeLogoutScript;

use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);
require_once $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/SourceSlice.php';
require_once $root . '/include/global_constants.php';

// The function includes the data query library; an empty one is enough here.
$library = sys_get_temp_dir() . '/cacti-tree-logout-' . getmypid();

if (!mkdir($library, 0700) || file_put_contents($library . '/data_query.php', "<?php\n") === false) {
	throw new RuntimeException('Cannot create the library stub');
}
define(__NAMESPACE__ . '\\CACTI_PATH_LIBRARY', $library);

function __(string $text) : string {
	return $text === 'Login to Cacti' ? 'Connexion à "Cacti"' : $text;
}
function cacti_sizeof($value) : int {
	return is_countable($value) ? count($value) : 0;
}
function draw_tree_filter() : void {
}
function read_user_setting(string $name, mixed $default = '') : mixed {
	return $name === 'default_tree_id' ? 1 : $default;
}
function db_fetch_cell(string $sql) : mixed {
	return 1;
}
function create_dhtml_tree() : array {
	return [];
}
function isrv(string $name) : bool {
	return false;
}
function api_plugin_hook_function(string $hook) : string {
	return '';
}

cacti_fixture_source_function($root . '/lib/html_tree.php', 'grow_dhtml_trees', __NAMESPACE__);

ob_start();

try {
	grow_dhtml_trees();
} finally {
	$output = ob_get_clean();
	unlink($library . '/data_query.php');
	rmdir($library);
}

$expected = 'var found = html.indexOf("Connexion \u00e0 \"Cacti\"");';

if (!str_contains($output, $expected) || !str_contains($output, 'function checkTreeForLogout()')) {
	throw new RuntimeException('The logout check script did not print the encoded login prompt: ' . $output);
}

print json_encode(['logout_prompt_encoded' => true], JSON_THROW_ON_ERROR) . "\n";
