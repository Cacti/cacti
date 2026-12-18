<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the checked-in form_actions() of tree.php, with the unchanged
 * cacti_authorize_resource() of lib/auth.php, for user 5, who owns tree 7 but
 * not tree 8, and prints which trees the confirmation lists, which ids the
 * action changes, the messages raised and the redirect. With :manager user 5
 * holds the Trees realm (4), with :owner it does not, and with :admin it is a system
 * administrator. The database, the
 * request and the page shell are stubs.
 *
 *   php TreeActionsOwnershipProbe.php confirm|execute[:manager|:owner] <drp_action> <tree id>...
 */

namespace CactiTreeActionsOwnershipFixture;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 3);

require $root . '/tests/Helpers/RequestCoverage.php';
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';

const MESSAGE_LEVEL_ERROR = 3;

[$mode, $role] = explode(':', $argv[1] . ':manager');
$ids     = array_slice($argv, 3);
$request = array('drp_action' => $argv[2]);
$probe   = array('messages' => array(), 'changed' => array(), 'location' => '', 'output' => '');

$_SESSION = array('sess_user_id' => 5);
$_POST    = array();

if ($mode == 'execute') {
	$request['selected_items'] = serialize($ids);
} else {
	foreach ($ids as $id) {
		$_POST['chk_' . $id] = 'on';
	}
}

function __($text, ...$args) {
	return cacti_sizeof($args) ? vsprintf($text, $args) : $text;
}

function __n($single, $plural, $count) {
	return $count == 1 ? $single : $plural;
}

function __esc($text, ...$args) {
	return html_escape(__($text, ...$args));
}

function cacti_sizeof($value) {
	return is_countable($value) ? count($value) : 0;
}

function get_filter_request_var($name) {
	return $GLOBALS['request'][$name] ?? '';
}

function get_nfilter_request_var($name) {
	return $GLOBALS['request'][$name] ?? '';
}

function isset_request_var($name) {
	return isset($GLOBALS['request'][$name]);
}

function sanitize_unserialize_selected_items($items) {
	return unserialize($items);
}

function input_validate_input_number($value) {}
function csrf_require_post() {}
function set_config_option(...$arguments) {}

foreach (array('cacti_authorize_resource', 'cacti_authorize_has_realm', 'cacti_authorize_is_admin') as $function) {
	cacti_fixture_source_function($root . '/lib/auth.php', $function, __NAMESPACE__);
}

function raise_message($id, $message = '', $level = 0) {
	$GLOBALS['probe']['messages'][] = (string) $id;
}

function db_execute_prepared($sql, $params) {
	if (strpos($sql, 'UPDATE graph_tree') !== false || strpos($sql, 'DELETE FROM graph_tree ') !== false) {
		$GLOBALS['probe']['changed'] = array_values(array_map('intval', array_slice($params, strpos($sql, 'modified_by') !== false ? 1 : 0)));
	}
}

/* user 5 owns tree 7 and tree 8 belongs to user 9; user 5 is a system administrator only as :admin */
function db_fetch_cell_prepared($sql, $params) {
	if (strpos($sql, 'UNION') !== false) {
		return $GLOBALS['role'] == 'manager' && $params[0] == 5 && $params[1] == 4 ? 1 : false;
	} elseif (strpos($sql, 'user_auth_realm') !== false) {
		return $GLOBALS['role'] == 'admin' ? 1 : false;
	} elseif (strpos($sql, 'SELECT user_id') !== false) {
		return array(7 => 5, 8 => 9)[$params[0]] ?? false;
	}

	return array(7 => 'Own tree', 8 => 'Foreign tree')[$params[0]];
}

function header($location) {
	$GLOBALS['probe']['location'] = $location;
}

function escape_page_action($actions, $action) {
	return '';
}

/* the page shell prints only a mark that the page was started */
function top_header() {
	print '[top_header]';
}
function bottom_footer() {}
function form_start(...$arguments) {
	print '[form]';
}
function form_end(...$arguments) {}
function html_start_box(...$arguments) {}
function html_end_box(...$arguments) {}

$tree_actions = array(1 => 'Delete', 2 => 'Publish', 3 => 'Un-Publish', 4 => 'Un-Lock');

register_shutdown_function(static function () : void {
	$GLOBALS['probe']['output'] = ob_get_level() ? ob_get_clean() : '';

	print json_encode($GLOBALS['probe']);
});

cacti_fixture_source_function($root . '/lib/html.php', 'html_escape', __NAMESPACE__);
cacti_fixture_source_function($root . '/tree.php', 'form_actions', __NAMESPACE__);

ob_start();
form_actions();
