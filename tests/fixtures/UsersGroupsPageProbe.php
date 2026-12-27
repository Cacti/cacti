<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\UsersGroupsPages;

use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

/*
 * Runs checked-in regions of the user, group, profile and password-change
 * pages with a fixture request and records what they render, store or
 * redirect to. Each scenario owns its process, because some regions exit.
 *
 *   php UsersGroupsPageProbe.php SCENARIO
 */

$root = realpath(dirname(__DIR__, 2));

require_once $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/SourceSlice.php';
require_once $root . '/include/global_constants.php';

$scenarios = [
	'profile-setting-names', 'profile-graph-views', 'profile-2fa-referer',
	'password-history', 'password-prompt',
	'referer-ip', 'referer-ipv6', 'referer-aaaa', 'referer-ip-mismatch', 'referer-no-address',
	'user-header', 'user-device-filter', 'user-group-form', 'user-tree-header', 'user-template-action',
	'group-remove', 'group-settings', 'group-edit', 'group-device-filter',
	'user-permission-reset', 'group-permission-reset', 'group-member-removed',
	'user-reset-graph', 'user-reset-template', 'user-reset-groups', 'user-reset-tree', 'user-reset-policy', 'user-reset-perm-remove',
	'group-reset-graph', 'group-reset-template', 'group-reset-tree', 'group-reset-policy', 'group-reset-perm-remove',
	'profile-get-clear', 'profile-get-reset', 'profile-post-clear',
];

$scenario = $argv[1] ?? '';

if (!in_array($scenario, $scenarios, true)) {
	fwrite(STDERR, 'Usage: UsersGroupsPageProbe.php ' . implode('|', $scenarios) . "\n");

	exit(2);
}

$GLOBALS['fixture_request'] = [];
$GLOBALS['fixture_calls']   = [];
$GLOBALS['fixture_rows']    = [];
$GLOBALS['fixture_config']  = [];

function check(mixed $actual, mixed $expected, string $message) : void {
	if ($actual !== $expected) {
		throw new RuntimeException($message . ': got ' . json_encode($actual) . ', expected ' . json_encode($expected));
	}
}

function call(string $name, mixed ...$args) : mixed {
	$GLOBALS['fixture_calls'][] = array_merge([$name], $args);

	return null;
}

function calls(string $name) : array {
	return array_values(array_map(static fn (array $call) : array => array_slice($call, 1),
		array_filter($GLOBALS['fixture_calls'], static fn (array $call) : bool => $call[0] === $name)));
}

// The loop in form_actions() that hands each association flag to the shared handler.
const ASSOCIATIONS = "/^(\\tforeach \\(\\['associate_host'.*?\\n\\t\\}\\n)/ms";

// Run a checked-in region of a page file in this namespace.
function region(string $file, string $pattern, array $locals = []) : array {
	return \cacti_fixture_source_block($GLOBALS['root'] . '/' . $file, __NAMESPACE__, $pattern, $locals);
}

function slice(string $file, string $function) : void {
	\cacti_fixture_source_function($GLOBALS['root'] . '/' . $file, $function, __NAMESPACE__);
}

// Report the verdict even when the region under test exits.
function verdict(callable $assert) : void {
	register_shutdown_function(static function () use ($assert) : void {
		$assert();
		print json_encode(['scenario' => $GLOBALS['scenario'], 'calls' => $GLOBALS['fixture_calls']], JSON_THROW_ON_ERROR) . "\n";
	});
}

// Request, message and translation boundaries.
function gnrv(string $name, mixed $default = '') : mixed {
	return $GLOBALS['fixture_request'][$name] ?? $default;
}

function grv(string $name, mixed $default = '') : mixed {
	return gnrv($name, $default);
}

function gfrv(string $name, mixed ...$args) : mixed {
	return gnrv($name, 0);
}

function isrv(string $name) : bool {
	return isset($GLOBALS['fixture_request'][$name]);
}

function ierv(string $name) : bool {
	return empty($GLOBALS['fixture_request'][$name]);
}

function __(string $text, mixed ...$args) : string {
	return vsprintf($text, $args);
}

function __esc(string $text, mixed ...$args) : string {
	return htmle(vsprintf($text, $args));
}

function read_config_option(string $name, bool $force = false) : mixed {
	return $GLOBALS['fixture_config'][$name] ?? '';
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function cacti_count(mixed $value) : int {
	return cacti_sizeof($value);
}

function cacti_log(string $message, mixed ...$args) : bool {
	call('cacti_log', $message);

	return true;
}

function raise_message(mixed $id, mixed ...$args) : bool {
	call('raise_message', $id);

	return true;
}

function header(string $value) : void {
	call('header', $value);
}

// Database boundary: rows keyed by the query, writes recorded.
function db_fetch_row_prepared(string $sql, array $params = []) : mixed {
	call('db_fetch_row_prepared', $sql, $params);

	return $GLOBALS['fixture_rows'][$sql] ?? [];
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	return $GLOBALS['fixture_cell']($sql, $params);
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	call('db_execute_prepared', preg_replace('/\s+/', ' ', $sql), $params);

	return true;
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return $GLOBALS['fixture_rows'][preg_replace('/\s+/', ' ', $sql)] ?? [];
}

function kill_session_var(string $name) : void {
	unset($_SESSION[$name]);
}

function input_validate_input_number(mixed $value, string $variable = '') : void {
}

function http_response_code(int $code) : void {
	call('http_response_code', $code);
}

// The token itself is checked by csrf_check(); the fixture says whether it matched.
function csrf_check(bool $fatal = true) : bool {
	return $GLOBALS['fixture_token_valid'] ?? false;
}

function api_auth_clear_user_settings() : void {
	call('api_auth_clear_user_settings');
}

function api_auth_logout_everywhere() : void {
	call('api_auth_logout_everywhere');
}

// Page helpers, recorded in call order.
function api_auth_clear_user_setting(mixed ...$args) : mixed {
	return call('api_auth_clear_user_setting', ...$args);
}

function api_auth_update_user_setting(mixed ...$args) : mixed {
	return call('api_auth_update_user_setting', ...$args);
}

function api_plugin_hook_function(mixed ...$args) : mixed {
	return call('api_plugin_hook_function', ...$args);
}

function auth_profile_require_post(mixed ...$args) : mixed {
	return call('auth_profile_require_post', ...$args);
}

function form_hidden_box(mixed ...$args) : mixed {
	return call('form_hidden_box', ...$args);
}

function form_start(mixed ...$args) : mixed {
	return call('form_start', ...$args);
}

function html_start_box(mixed ...$args) : mixed {
	return call('html_start_box', ...$args);
}

function html_end_box(mixed ...$args) : mixed {
	return call('html_end_box', ...$args);
}

function html_header_checkbox(mixed ...$args) : mixed {
	return call('html_header_checkbox', ...$args);
}

function draw_edit_form(mixed ...$args) : mixed {
	return call('draw_edit_form', ...$args);
}

function form_save_button(mixed ...$args) : mixed {
	return call('form_save_button', ...$args);
}

function html_nav_bar(mixed ...$args) : string {
	call('html_nav_bar', $args[0]);

	return '<nav>';
}

function is_view_allowed(string $view) : bool {
	return true;
}

function is_user_group_realm_allowed(int $realm, mixed $group) : bool {
	call('is_user_group_realm_allowed', $realm, $group);

	return true;
}

function user_group_auto_assignment_inject_fields(array $fields, array $group) : array {
	return $fields;
}

function inject_form_variables(array $fields, array $values) : array {
	return $fields;
}

function create_device_filter() : array {
	return ['rows' => []];
}

function get_client_addr() : string {
	return '192.0.2.1';
}

// DNS answers for the fixture host names; no lookup leaves the process.
function dns_get_record(string $name, int $type) : array {
	return $GLOBALS['fixture_dns'][$name] ?? [];
}

function gethostbyname(string $name) : string {
	return $GLOBALS['fixture_hosts'][$name] ?? $name;
}

class CactiTableFilter {
	public string $rows_label       = '';
	public bool $has_associated     = false;
	public string $associated_label = '';

	public function __construct(string $title, string $url, string $form, string $session) {
		call('CactiTableFilter', $url);
	}

	public function set_filter_array(array $filters) : void {
	}

	public function render() : void {
		call('render');
	}
}

slice('lib/html.php', 'htmle');
slice('lib/html.php', 'html_escape');
// the real permission cache resets, so a test sees which cache rows they clear
slice('lib/functions.php', 'array_rekey');
slice('lib/auth.php', 'tree_visible_branches_cache');
slice('lib/auth.php', 'reset_tree_visible_branches');
slice('lib/auth.php', 'reset_user_perms');
slice('lib/auth.php', 'reset_group_perms');
// the shared handler the pages run for every permission and membership change
slice('lib/auth.php', 'auth_permission_association_queries');
slice('lib/auth.php', 'auth_update_permission_associations');
slice('include/csrf.php', 'csrf_require_post');

$GLOBALS['fixture_cell'] = static fn (string $sql, array $params) : mixed => '';

switch ($scenario) {
	case 'profile-setting-names':
		// reset_default and update_data only store a setting named by a string
		$reset  = "/case 'reset_default':\\n(.*?)\\n\\t\\tbreak;/s";
		$update = "/case 'update_data':\\n(.*?)\\n\\t\\tbreak;/s";

		foreach ([['name' => ['x']], ['name' => ''], ['name' => 'default_view_mode']] as $request) {
			$GLOBALS['fixture_request'] = $request;
			region('auth_profile.php', $reset);
		}

		foreach ([['name' => ['x'], 'value' => '1'], ['name' => 'a', 'value' => ['1']], ['name' => 'default_view_mode', 'value' => '2']] as $request) {
			$GLOBALS['fixture_request'] = $request + ['tab' => 'general'];
			region('auth_profile.php', $update);
		}

		$GLOBALS['fixture_request'] = ['tab' => 'plugin', 'name' => ['x']];
		region('auth_profile.php', $update);

		check(calls('api_auth_clear_user_setting'), [['default_view_mode']], 'reset_default cleared a setting without a name');
		check(calls('api_auth_update_user_setting'), [['default_view_mode', '2']], 'update_data stored a non-string setting');
		check(calls('api_plugin_hook_function'), [['auth_profile_update_data', 'plugin']], 'a plugin tab did not reach its hook');

		break;
	case 'profile-graph-views':
		// A deleted account cannot load graph preferences for another user.
		slice('lib/html_utility.php', 'validate_redirect_url');
		slice('auth_profile.php', 'auth_profile_current_user');
		slice('auth_profile.php', 'settings');
		$GLOBALS['fixture_config']['auth_method'] = AUTH_METHOD_CACTI;
		$_SESSION[SESS_USER_ID]                   = 7;
		$GLOBALS['fixture_request']['id']         = 12;
		check(settings(), false, 'a missing account stops the profile form');
		check(array_column(calls('db_fetch_row_prepared'), 1), [[7]], 'the profile uses the session account');

		// every allowed view keeps its own entry in the default view choices
		$vars = region('auth_profile.php', "/^(\\tunset\\(\\\$graph_views\\);\\n.*?\\tunset\\(\\\$settings_user\\['general'\\]\\['default_view_mode'\\]\\);\\n\\t\\}\\n)/ms", ['settings_user' => ['general' => ['default_view_mode' => []]]]);
		check($vars['settings_user']['general']['default_view_mode']['array'], [1 => 'Tree View', 2 => 'List View', 3 => 'Preview View'], 'the default view choices');

		break;
	case 'profile-2fa-referer':
		// the 2FA page only returns to a local page
		foreach (['is_urlencoded', 'sanitize_uri'] as $function) {
			slice('lib/functions.php', $function);
		}

		slice('lib/html_utility.php', 'cacti_redirect_host_key');
		slice('lib/html_utility.php', 'validate_redirect_url');

		$block = "/^(\\tif \\(isset\\(\\\$_SERVER\\['HTTP_REFERER'\\]\\)\\) \\{\\n\\t\\t\\\$referer = \\\$_SERVER\\['HTTP_REFERER'\\];\\n.*?\\n\\t\\}\\n)/ms";
		$_SERVER['SERVER_NAME'] = 'cacti.example';

		foreach ([
			'https://elsewhere.example/steal'                       => 'graph_view.php',
			'javascript:alert(1)'                                   => 'graph_view.php',
			'graph_view.php?action=tree&predefined_timespan=7'      => 'graph_view.php?action=tree',
			'https://cacti.example/cacti/graphs.php?action=edit&id=3' => '/cacti/graphs.php?action=edit&id=3',
			'auth_profile.php?action=edit'                          => 'graph_view.php',
		] as $referer => $expected) {
			$_SESSION                = [];
			$_SERVER['HTTP_REFERER'] = $referer;
			region('auth_profile.php', $block);
			check($_SESSION['profile_referer'] ?? null, $expected, 'the 2FA return page for ' . $referer);
		}

		break;
	case 'password-history':
		// an account without a password history still records the old password
		set_error_handler(static function (int $level, string $message) : bool {
			throw new RuntimeException($message);
		});

		$GLOBALS['fixture_config'] = ['secpass_history' => 3];
		$GLOBALS['fixture_rows']   = [
			"SELECT password, password_history\n\t\t\t\t\tFROM user_auth\n\t\t\t\t\tWHERE id = ?\n\t\t\t\t\tAND realm = 0\n\t\t\t\t\tAND enabled = 'on'" => ['password' => 'old-hash', 'password_history' => null],
		];

		region('auth_changepassword.php', "/^(\\t\\t\\t\\\$history = intval\\(read_config_option\\('secpass_history'\\)\\);\\n.*?\\n\\t\\t\\t\\}\\n)/ms", ['user_id' => 7]);
		restore_error_handler();

		check(calls('db_execute_prepared'), [["UPDATE user_auth SET password_history = ? WHERE id = ? AND realm = 0 AND enabled = 'on'", ['|old-hash', 7]]], 'the stored password history');

		break;
	case 'password-prompt':
		// an account without a password is not asked for its current one
		$prompt = "/^(if \\(\\\$skip_current\\) \\{\\n\\t\\\$title_message.*?\\n\\}\\n)/ms";
		$name   = "/^<\\?php (if \\(\\\$skip_current\\) \\{ \\?>\\n.*?<\\?php \\} \\?>\\n)/ms";

		check(region('auth_changepassword.php', $prompt, ['skip_current' => true])['title_message'], 'Please enter your new Cacti password.', 'the prompt without a password');
		check(region('auth_changepassword.php', $prompt, ['skip_current' => false])['title_message'], 'Please enter your current password and your new<br>Cacti password.', 'the prompt with a password');

		ob_start();
		region('auth_changepassword.php', $name, ['skip_current' => true, 'user' => ['username' => '<b>ann</b>']]);
		$html = ob_get_clean();

		check(str_contains($html, '&lt;b&gt;ann&lt;/b&gt;') && !str_contains($html, '<b>ann'), true, 'the user name is escaped');

		ob_start();
		region('auth_changepassword.php', $name, ['skip_current' => true, 'user' => []]);
		check(str_contains(ob_get_clean(), "name='current_password' value=''></td>"), true, 'an account without a name renders no name');

		break;
	case 'referer-ip':
	case 'referer-ipv6':
	case 'referer-aaaa':
	case 'referer-ip-mismatch':
	case 'referer-no-address':
		// an absolute return address must name this server
		[$server, $address, $ref, $valid] = [
			'referer-ip'          => ['192.0.2.10', '192.0.2.10', 'http://192.0.2.10/cacti/index.php', true],
			'referer-ipv6'        => ['[2001:db8::1]', '2001:db8::1', 'http://[2001:db8:0::1]/cacti/index.php', true],
			'referer-aaaa'        => ['cacti.example', '2001:db8::5', 'https://cacti.example/cacti/index.php', true],
			'referer-ip-mismatch' => ['192.0.2.10', '192.0.2.10', 'http://198.51.100.7/cacti/index.php', false],
			'referer-no-address'  => ['cacti.example', null, 'https://cacti.example/cacti/index.php', false],
		][$scenario];

		$_SERVER['SERVER_NAME']     = $server;
		$_SERVER['SERVER_ADDR']     = $address;
		$GLOBALS['fixture_request'] = ['ref' => $ref];
		// cacti.example resolves to IPv4 but the client reached the server over IPv6
		$GLOBALS['fixture_hosts']   = ['cacti.example' => '192.0.2.10'];
		$GLOBALS['fixture_dns']     = ['cacti.example' => [
			['host' => 'cacti.example', 'type' => 'A', 'ip' => '192.0.2.10'],
			['host' => 'cacti.example', 'type' => 'AAAA', 'ipv6' => '2001:db8:0:0::5'],
		]];

		if ($address === null) {
			unset($_SERVER['SERVER_ADDR']);
		}

		verdict(static function () use ($valid) : void {
			check(calls('header'), $valid ? [] : [['Location:index.php']], 'the return address check');
		});

		region('auth_changepassword.php', "/^(if \\(isrv\\('ref'\\)\\) \\{\\n.*?\\n\\}\\n)/ms");

		break;
	case 'user-header':
		// a user that no longer exists is edited as a new one
		$pattern = "/^(\\tif \\(!ierv\\('id'\\)\\) \\{\\n\\t\\t\\\$user         = db_fetch_row_prepared.*?\\n\\t\\}\\n)/ms";

		$GLOBALS['fixture_request'] = ['id' => 4];
		check(region('user_admin.php', $pattern)['header_label'], '[new]', 'the header for a missing user');

		$GLOBALS['fixture_rows'] = ['SELECT * FROM user_auth WHERE id = ?' => ['id' => 4, 'username' => 'ann']];
		check(region('user_admin.php', $pattern)['header_label'], '[edit: ann]', 'the header for a user');

		break;
	case 'user-device-filter':
	case 'group-device-filter':
		// the device permission filter stays on the device tab
		$file = $scenario === 'user-device-filter' ? 'user_admin.php' : 'user_group_admin.php';
		$GLOBALS['fixture_request'] = ['id' => 4];

		slice($file, 'device_filter');
		device_filter('[edit: ann]');

		check(calls('form_hidden_box')[1], ['tab', 'permsd', ''], 'the device filter tab');

		break;
	case 'user-group-form':
		// the group membership form posts back to the group membership tab
		$GLOBALS['fixture_request'] = ['id' => 4];
		region('user_admin.php', "/^(\\t\\t\\tform_start\\('user_admin.php\\?tab=permsgr&id='.*?\\n)/m");

		check(calls('form_start'), [['user_admin.php?tab=permsgr&id=4', 'chk']], 'the group membership form');

		break;
	case 'user-template-action':
		// the replace-settings action posts the template user under the name its handler reads
		$vars = region('user_admin.php', "/^(\\t\\t\\\$form_data = \\[\\n.*?\\n\\t\\t\\];\\n)/ms", [
			'actions'     => [5 => 'Replace User Settings'],
			'auth_realms' => [],
			'user_realm'  => 0,
			'iarray'      => [4],
			'ilist'       => '<li>admin</li>',
			'template'    => 'admin',
			'usernames'   => [['id' => 1, 'username' => 'admin']],
		]);

		check(array_keys($vars['form_data']['options'][5]['extra']), ['template_user'], 'the replace-settings field');
		check($vars['form_data']['options'][5]['extra']['template_user']['array'], [['id' => 1, 'username' => 'admin']], 'the template user choices');

		break;
	case 'user-tree-header':
		// the tree permission header row is drawn inside the table
		$GLOBALS['fixture_request'] = ['id' => 4, 'page' => 1];
		ob_start();
		region('user_admin.php', "/^(\\t\\t\\t\\\$nav = html_nav_bar\\('user_admin.php\\?action=user_edit&tab=permstr.*?\\n\\t\\t\\thtml_header_checkbox\\(\\\$display_text, false\\);\\n)/ms", [
			'display_text' => ['Tree Name', 'ID', 'Effective Policy'], 'rows' => 30, 'total_rows' => 1,
		]);
		ob_end_clean();

		check(array_column($GLOBALS['fixture_calls'], 0), ['html_nav_bar', 'form_start', 'html_start_box', 'html_header_checkbox'], 'the tree permission table order');

		break;
	case 'user-permission-reset':
	case 'group-permission-reset':
	case 'user-reset-graph':
	case 'user-reset-template':
	case 'user-reset-groups':
	case 'user-reset-tree':
	case 'user-reset-policy':
	case 'user-reset-perm-remove':
	case 'group-reset-graph':
	case 'group-reset-template':
	case 'group-reset-tree':
	case 'group-reset-policy':
	case 'group-reset-perm-remove':
		// a permission, membership or policy change clears the cached
		// permissions of every affected account before the page redirects, so
		// it applies at once
		$user  = str_starts_with($scenario, 'user-');
		$file  = $user ? 'user_admin.php' : 'user_group_admin.php';
		$key   = [
			'user-permission-reset' => 'associate_host', 'group-permission-reset' => 'associate_host',
			'user-reset-graph'      => 'associate_graph', 'group-reset-graph' => 'associate_graph',
			'user-reset-template'   => 'associate_template', 'group-reset-template' => 'associate_template',
			'user-reset-tree'       => 'associate_tree', 'group-reset-tree' => 'associate_tree',
			'user-reset-groups'     => 'associate_groups',
		][$scenario] ?? '';
		$_POST = ['chk_12' => 'on'];

		$GLOBALS['fixture_request'] = [$key => '1', 'drp_action' => '1', 'id' => 4, 'policy_graphs' => '1', 'tab' => 'permsd'];
		$GLOBALS['fixture_rows']    = ['SELECT user_id FROM user_auth_group_members WHERE group_id = ?' => [['user_id' => 9], ['user_id' => 11]]];

		verdict(static function () use ($user) : void {
			$order = [];

			foreach ($GLOBALS['fixture_calls'] as $call) {
				if ($call[0] === 'header') {
					$order[] = 'redirect';
				} elseif ($call[0] === 'db_execute_prepared' && str_starts_with($call[1], 'DELETE FROM user_auth_cache')) {
					$order[] = $call[2];
				}
			}

			check($order, [$user ? [4] : [9, 11], 'redirect'], 'the cached permissions cleared before the redirect');
		});

		if (str_ends_with($scenario, '-reset-policy')) {
			slice($file, 'update_policies');
			update_policies();
		} elseif (str_ends_with($scenario, '-reset-perm-remove')) {
			$GLOBALS['fixture_request'] = [$user ? 'user_id' : 'group_id' => 4, 'id' => 12, 'type' => 'graph'];
			slice($file, 'perm_remove');
			perm_remove();
		} else {
			region($file, ASSOCIATIONS);
		}

		break;
	case 'group-member-removed':
		// a user removed from a group loses the group's cached permissions at
		// once, although the group reset no longer reaches them
		$_POST = ['chk_9' => 'on'];

		$GLOBALS['fixture_request'] = ['associate_member' => '1', 'drp_action' => '2', 'id' => 4];
		$GLOBALS['fixture_rows']    = ['SELECT user_id FROM user_auth_group_members WHERE group_id = ?' => [['user_id' => 11]]];

		verdict(static function () : void {
			$cleared = [];

			foreach ($GLOBALS['fixture_calls'] as $call) {
				if ($call[0] === 'header') {
					break;
				}

				if ($call[0] === 'db_execute_prepared' && str_starts_with($call[1], 'DELETE FROM user_auth_cache')) {
					$cleared = array_merge($cleared, $call[2]);
				}
			}

			sort($cleared);
			check($cleared, [9, 11], 'the accounts whose cached permissions were cleared before the redirect');
		});

		region('user_group_admin.php', ASSOCIATIONS);

		break;
	case 'profile-get-clear':
	case 'profile-get-reset':
	case 'profile-post-clear':
		// clearing or resetting settings is refused unless it arrives by POST with
		// a valid token, and a refused request changes nothing
		$post = $scenario === 'profile-post-clear';

		$_SERVER['REQUEST_METHOD']     = $post ? 'POST' : 'GET';
		$GLOBALS['fixture_token_valid'] = $post;
		$GLOBALS['fixture_request']     = $scenario === 'profile-get-reset'
			? ['action' => 'reset_default', 'name' => 'default_view_mode']
			: ['action' => 'clear_user_settings'];

		verdict(static function () use ($post) : void {
			$changes = array_merge(calls('api_auth_clear_user_settings'), calls('api_auth_clear_user_setting'), calls('db_execute_prepared'));

			check(calls('http_response_code'), $post ? [] : [[405]], 'the response code');
			check(count($changes), $post ? 1 : 0, 'the settings changes');
		});

		region('auth_profile.php', "/^(if \\(in_array\\(grv\\('action'\\), \\['logout_everywhere'.*?\\n\\}\\n\\nswitch \\(grv\\('action'\\)\\) \\{\\n.*?\\n\\}\\n)/ms");

		break;
	case 'group-remove':
		// removing a group also removes its per-group settings
		slice('user_group_admin.php', 'user_group_remove');
		$GLOBALS['fixture_rows'] = ['SELECT user_id FROM user_auth_group_members WHERE group_id = ?' => [['user_id' => 9]]];
		user_group_remove(6);

		check(calls('db_execute_prepared')[0], ['DELETE FROM user_auth_cache WHERE user_id IN (?)', [9]], 'the members permissions reset before the group is removed');
		check(in_array(['DELETE FROM settings_user_group WHERE group_id = ?', [6]], calls('db_execute_prepared'), true), true, 'the group settings were left behind');

		break;
	case 'group-settings':
		// a group setting is marked as stored only when the group has it
		$GLOBALS['fixture_request'] = ['id' => 6];
		$GLOBALS['fixture_cell']    = static function (string $sql, array $params) : mixed {
			$stored = ['default_view_mode' => '2', 'timespan' => '7'];

			if (str_starts_with($sql, 'SELECT COUNT(*) FROM settings_user_group')) {
				check($params[1], 6, 'the group the settings are read for');

				return isset($stored[$params[0]]) ? 1 : 0;
			}

			return $stored[$params[0]] ?? '';
		};

		$vars = region('user_group_admin.php', "/^(\\t\\tforeach \\(\\\$tab_fields as \\\$field_name => \\\$field_array\\) \\{\\n.*?\\n\\t\\t\\}\\n)/ms", [
			'form_array' => [],
			'tab_fields' => [
				'default_view_mode' => ['method' => 'drop_array'],
				'page_refresh'      => ['method' => 'drop_array'],
				'timespans'         => ['method' => 'custom', 'items' => ['timespan' => [], 'timeshift' => []]],
			],
		]);

		check($vars['form_array']['default_view_mode'], ['method' => 'drop_array', 'form_id' => 1, 'value' => '2'], 'a stored group setting');
		check($vars['form_array']['page_refresh'], ['method' => 'drop_array', 'value' => ''], 'a group setting that is not stored');
		check($vars['form_array']['timespans']['items'], ['timespan' => ['form_id' => 1, 'value' => '7'], 'timeshift' => ['value' => '']], 'the stored group sub-settings');

		break;
	case 'group-edit':
		// a group that no longer exists is edited as a new one
		$header  = "/^(\\t\\\$group = \\[\\];\\n\\n\\tif \\(!ierv\\('id'\\)\\) \\{\\n.*?\\n\\t\\}\\n)/ms";
		$general = "/^\\t\\tcase 'general':\\n(\\t\\t\\tapi_plugin_hook_function\\('user_group_admin_edit'.*?<\\/script>\\n)/ms";

		$GLOBALS['fixture_request'] = ['id' => 6];
		$missing                    = region('user_group_admin.php', $header);
		check($missing['header_label'], 'User Group Management [new]', 'the header for a missing group');

		$GLOBALS['fixture_rows'] = ['SELECT * FROM user_auth_group WHERE id = ?' => ['id' => 6, 'name' => 'Ops & <b>']];
		$found                   = region('user_group_admin.php', $header);
		check($found['header_label'], 'User Group Management [edit: Ops &amp; &lt;b&gt;]', 'the header for a group');

		$GLOBALS['fixture_request'] = [];
		$new                        = region('user_group_admin.php', $header);

		foreach ([[$new['group'], 0], [$found['group'], 6]] as [$group, $id]) {
			$GLOBALS['fixture_request'] = $id ? ['id' => $id] : [];
			$GLOBALS['fixture_calls']   = [];
			ob_start();
			region('user_group_admin.php', $general, ['group' => $group, 'header_label' => '', 'fields_user_group_edit' => []]);
			ob_end_clean();
			check(calls('is_user_group_realm_allowed'), [[8, $id]], 'the console realm check');
			check(calls('api_plugin_hook_function')[0][1], $id, 'the group passed to the edit hook');
		}

		break;
}

if (!in_array($scenario, ['referer-ip', 'referer-ipv6', 'referer-aaaa', 'referer-ip-mismatch', 'referer-no-address',
	'user-permission-reset', 'group-permission-reset', 'group-member-removed',
	'user-reset-graph', 'user-reset-template', 'user-reset-groups', 'user-reset-tree', 'user-reset-policy', 'user-reset-perm-remove',
	'group-reset-graph', 'group-reset-template', 'group-reset-tree', 'group-reset-policy', 'group-reset-perm-remove', 'profile-get-clear', 'profile-get-reset', 'profile-post-clear'], true)) {
	print json_encode(['scenario' => $scenario, 'passed' => true], JSON_THROW_ON_ERROR) . "\n";
}
