<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\UsersGroupsPages;

use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

/*
 * Runs checked-in regions of the user, group, domain, profile and
 * password-change pages with a fixture request and records what they render,
 * store or redirect to. Each scenario owns its process, because some regions
 * exit. The probe prints a JSON verdict and exits non-zero on a failed check.
 *
 *   php UsersGroupsPageProbe.php SCENARIO
 */

$root = realpath(dirname(__DIR__, 2));

require_once $root . '/tests/Helpers/SourceSlice.php';
require_once $root . '/include/global_constants.php';

$scenarios = array(
	'domain-sort-request', 'domain-sort-session', 'domain-sort-allowed', 'domain-nav-filter', 'domain-header',
	'profile-graph-views', 'password-history', 'password-prompt',
	'referer-ip', 'referer-ipv6', 'referer-aaaa', 'referer-ip-mismatch', 'referer-no-address',
	'user-group-form', 'user-legacy-realms', 'group-legacy-realms',
	'group-remove', 'group-settings', 'group-header', 'group-edit-hook',
	'group-policy-get', 'group-policy-post', 'group-member-removed',
	'group-reset-host', 'group-reset-graph', 'group-reset-template', 'group-reset-tree', 'group-reset-perm-remove',
);

$scenario = $argv[1] ?? '';

if (!in_array($scenario, $scenarios, true)) {
	fwrite(STDERR, 'Usage: UsersGroupsPageProbe.php ' . implode('|', $scenarios) . "\n");

	exit(2);
}

$GLOBALS['fixture_request'] = array();
$GLOBALS['fixture_calls']   = array();
$GLOBALS['fixture_rows']    = array();
$GLOBALS['fixture_config']  = array();
$GLOBALS['fixture_cell']    = function ($sql, $params) {
	return '';
};

// Any notice, warning or deprecation in a region under test fails the scenario.
set_error_handler(function ($level, $message, $file, $line) {
	throw new RuntimeException($message . ' at ' . basename($file) . ':' . $line);
});

function check($actual, $expected, $message) {
	if ($actual !== $expected) {
		throw new RuntimeException($message . ': got ' . json_encode($actual) . ', expected ' . json_encode($expected));
	}
}

function call($name, ...$args) {
	$GLOBALS['fixture_calls'][] = array_merge(array($name), $args);
}

function calls($name) {
	$found = array();

	foreach ($GLOBALS['fixture_calls'] as $call) {
		if ($call[0] === $name) {
			$found[] = array_slice($call, 1);
		}
	}

	return $found;
}

// Run a checked-in region of a page file in this namespace.
function region($file, $pattern, $locals = array()) {
	return \cacti_fixture_source_block($GLOBALS['root'] . '/' . $file, __NAMESPACE__, $pattern, $locals);
}

function slice($file, $function) {
	\cacti_fixture_source_function($GLOBALS['root'] . '/' . $file, $function, __NAMESPACE__);
}

// Report the verdict even when the region under test exits.
function verdict(callable $assert) {
	register_shutdown_function(function () use ($assert) {
		$assert();
		print json_encode(array('scenario' => $GLOBALS['scenario'], 'calls' => $GLOBALS['fixture_calls'])) . "\n";
	});
}

// Request boundary, backed by the fixture request.
function get_nfilter_request_var($name, $default = '') {
	return array_key_exists($name, $GLOBALS['fixture_request']) ? $GLOBALS['fixture_request'][$name] : $default;
}

function get_request_var($name, $default = '') {
	return get_nfilter_request_var($name, $default);
}

function get_filter_request_var($name, $filter = 0, $options = array()) {
	return get_nfilter_request_var($name, 0);
}

function isset_request_var($name) {
	return isset($GLOBALS['fixture_request'][$name]);
}

function isempty_request_var($name) {
	return empty($GLOBALS['fixture_request'][$name]);
}

function set_request_var($name, $value) {
	$GLOBALS['fixture_request'][$name] = $value;
}

// Store and restore the page filters as validate_store_request_vars() does: a
// value missing from the request is taken from the session, then saved back.
function validate_store_request_vars($filters, $session_prefix) {
	foreach ($filters as $name => $filter) {
		$key = $session_prefix . '_' . $name;

		if (!isset($GLOBALS['fixture_request'][$name])) {
			$GLOBALS['fixture_request'][$name] = isset($_SESSION[$key]) ? $_SESSION[$key] : $filter['default'];
		}

		$_SESSION[$key] = $GLOBALS['fixture_request'][$name];
	}
}

function __($text, ...$args) {
	return vsprintf($text, $args);
}

function __esc($text, ...$args) {
	return html_escape(vsprintf($text, $args));
}

function read_config_option($name, $force = false) {
	return isset($GLOBALS['fixture_config'][$name]) ? $GLOBALS['fixture_config'][$name] : '';
}

function cacti_sizeof($value) {
	return is_array($value) || $value instanceof \Countable ? count($value) : 0;
}

function cacti_count($value) {
	return cacti_sizeof($value);
}

function cacti_log($message, ...$args) {
	call('cacti_log', $message);
}

function raise_message($id, ...$args) {
	call('raise_message', $id);
}

function header($value) {
	call('header', $value);
}

function http_response_code($code) {
	call('http_response_code', $code);
}

// Database boundary: rows keyed by the query, writes recorded.
function db_fetch_row_prepared($sql, $params = array()) {
	call('db_fetch_row_prepared', $sql, $params);

	return isset($GLOBALS['fixture_rows'][$sql]) ? $GLOBALS['fixture_rows'][$sql] : array();
}

function db_fetch_cell_prepared($sql, $params = array()) {
	return call_user_func($GLOBALS['fixture_cell'], $sql, $params);
}

function db_execute_prepared($sql, $params = array()) {
	call('db_execute_prepared', preg_replace('/\s+/', ' ', $sql), $params);

	return true;
}

// Page helpers, recorded in call order.
function form_start(...$args) {
	call('form_start', ...$args);
}

function form_checkbox(...$args) {
	call('form_checkbox', $args[0], $args[7]);
}

function html_nav_bar(...$args) {
	call('html_nav_bar', $args[0]);

	return '<nav>';
}

function api_plugin_hook_function($hook, $data) {
	call('api_plugin_hook_function', $hook, $data);

	return $data;
}

function input_validate_input_number($value, $variable = '') {
}

function kill_session_var($name) {
	unset($_SESSION[$name]);
}

function update_policies() {
	call('update_policies');
}

function top_header() {
	call('top_header');
}

function user_group() {
	call('user_group');
}

function bottom_footer() {
}

function reset_group_perms($id) {
	call('reset_group_perms', $id);
}

function is_view_allowed($view) {
	return true;
}

function get_client_addr() {
	return '192.0.2.1';
}

// DNS answers for the fixture host names; no lookup leaves the process.
function dns_get_record($name, $type) {
	return isset($GLOBALS['fixture_dns'][$name]) ? $GLOBALS['fixture_dns'][$name] : array();
}

function gethostbyname($name) {
	return isset($GLOBALS['fixture_hosts'][$name]) ? $GLOBALS['fixture_hosts'][$name] : $name;
}

slice('lib/html.php', 'html_escape');
// the real user reset, so a test sees which cache rows it clears
slice('lib/auth.php', 'reset_user_perms');

$domainFilters = "/^(\\tvalidate_store_request_vars\\(\\\$filters, 'sess_domains'\\);\\n.*?)\\t\\/\\* ================= input validation ================= \\*\\/\\n/ms";
$domainFilterArray = array('sort_column' => array('default' => 'domain_name'), 'sort_direction' => array('default' => 'ASC'));

switch ($scenario) {
	case 'domain-sort-request':
	case 'domain-sort-session':
	case 'domain-sort-allowed':
		// the domain list sorts only by a user_domains column, from the request or the session
		$_SESSION = array();

		if ($scenario === 'domain-sort-request') {
			$GLOBALS['fixture_request'] = array('sort_column' => 'cn_full_name', 'sort_direction' => 'DESC');
			$expected                   = 'domain_name';
		} elseif ($scenario === 'domain-sort-session') {
			$_SESSION = array('sess_domains_sort_column' => 'cn_email');
			$expected = 'domain_name';
		} else {
			$GLOBALS['fixture_request'] = array('sort_column' => 'defdomain');
			$expected                   = 'defdomain';
		}

		region('user_domains.php', $domainFilters, array('filters' => $domainFilterArray));

		check(get_request_var('sort_column'), $expected, 'the domain sort column');
		check($_SESSION['sess_domains_sort_column'], $expected, 'the stored domain sort column');

		break;
	case 'domain-nav-filter':
		// the filter is carried into the page links as one encoded value
		$GLOBALS['fixture_request'] = array('filter' => "a&page=9 <b>'", 'page' => 1);
		region('user_domains.php', "/^(\\t\\\$nav = html_nav_bar\\('user_domains\\.php\\?filter='.*?\\n)/m", array('rows' => 30, 'total_rows' => 1));

		check(calls('html_nav_bar'), array(array('user_domains.php?filter=a%26page%3D9+%3Cb%3E%27')), 'the domain page link');

		break;
	case 'domain-header':
		// a domain that no longer exists is edited as a new one
		$pattern = "/^(\\tif \\(!isempty_request_var\\('domain_id'\\)\\) \\{\\n.*?\\n\\t\\}\\n)/ms";

		$GLOBALS['fixture_request'] = array('domain_id' => 3);
		check(region('user_domains.php', $pattern)['header_label'], 'User Domain [new]', 'the header for a missing domain');

		$GLOBALS['fixture_rows'] = array('SELECT * FROM user_domains WHERE domain_id = ?' => array('domain_id' => 3, 'domain_name' => 'Corp <AD>'));
		check(region('user_domains.php', $pattern)['header_label'], 'User Domain [edit: Corp &lt;AD&gt;]', 'the header for a domain');

		break;
	case 'profile-graph-views':
		// every allowed view keeps its own entry in the default view choices
		$vars = region('auth_profile.php', "/^(\\tunset\\(\\\$graph_views\\);\\n.*?\\tunset\\(\\\$settings_user\\['general'\\]\\['default_view_mode'\\]\\);\\n\\t\\}\\n)/ms", array('settings_user' => array('general' => array('default_view_mode' => array()))));
		check($vars['settings_user']['general']['default_view_mode']['array'], array(1 => 'Tree View', 2 => 'List View', 3 => 'Preview View'), 'the default view choices');

		break;
	case 'password-history':
		// an account without a password history still records the old password
		$GLOBALS['fixture_config'] = array('secpass_history' => 3);
		$GLOBALS['fixture_rows']   = array(
			"SELECT password, password_history\n\t\t\t\tFROM user_auth\n\t\t\t\tWHERE id = ?\n\t\t\t\tAND realm = 0\n\t\t\t\tAND enabled = 'on'" => array('password' => 'old-hash', 'password_history' => null),
		);

		region('auth_changepassword.php', "/^(\\t\\tif \\(\\\$history > 0\\) \\{\\n.*?\\n\\t\\t\\}\\n)/ms", array('user_id' => 7, 'history' => 3));

		check(calls('db_execute_prepared'), array(array("UPDATE user_auth SET password_history = ? WHERE id = ? AND realm = 0 AND enabled = 'on'", array('|old-hash', 7))), 'the stored password history');

		break;
	case 'password-prompt':
		// an account without a password is not asked for its current one
		$prompt = "/^(if \\(\\\$skip_current\\) \\{\\n\\t\\\$title_message.*?\\n\\}\\n)/ms";

		check(region('auth_changepassword.php', $prompt, array('skip_current' => true))['title_message'], 'Please enter your new Cacti password.', 'the prompt without a password');
		check(region('auth_changepassword.php', $prompt, array('skip_current' => false))['title_message'], 'Please enter your current password and your new<br>Cacti password.', 'the prompt with a password');

		break;
	case 'referer-ip':
	case 'referer-ipv6':
	case 'referer-aaaa':
	case 'referer-ip-mismatch':
	case 'referer-no-address':
		// an absolute return address must name this server
		$cases = array(
			'referer-ip'          => array('192.0.2.10', '192.0.2.10', 'https://192.0.2.10/cacti/index.php', true),
			'referer-ipv6'        => array('[2001:db8::1]', '2001:db8::1', 'https://[2001:db8:0::1]/cacti/index.php', true),
			'referer-aaaa'        => array('cacti.example', '2001:db8::5', 'https://cacti.example/cacti/index.php', true),
			'referer-ip-mismatch' => array('192.0.2.10', '192.0.2.10', 'https://198.51.100.7/cacti/index.php', false),
			'referer-no-address'  => array('cacti.example', null, 'https://cacti.example/cacti/index.php', false),
		);

		list($server, $address, $ref, $valid) = $cases[$scenario];

		$_SERVER['SERVER_NAME']     = $server;
		$_SERVER['SERVER_ADDR']     = $address;
		$GLOBALS['fixture_request'] = array('ref' => $ref);
		// cacti.example resolves to IPv4 but the client reached the server over IPv6
		$GLOBALS['fixture_hosts'] = array('cacti.example' => '192.0.2.10');
		$GLOBALS['fixture_dns']   = array('cacti.example' => array(
			array('host' => 'cacti.example', 'type' => 'A', 'ip' => '192.0.2.10'),
			array('host' => 'cacti.example', 'type' => 'AAAA', 'ipv6' => '2001:db8:0:0::5'),
		));

		if ($address === null) {
			unset($_SERVER['SERVER_ADDR']);
		}

		verdict(function () use ($valid) {
			check(calls('header'), $valid ? array() : array(array('Location:index.php')), 'the return address check');
		});

		region('auth_changepassword.php', "/^(if \\(isset_request_var\\('ref'\\)\\) \\{\\n.*?\\n\\}\\n)/ms");

		break;
	case 'user-group-form':
		// the group membership form posts back to the group membership tab
		$GLOBALS['fixture_request'] = array('id' => 4);
		region('user_admin.php', "/__\\('Groups'\\), 'page', 'main'\\);\\n\\n(\\t\\tform_start\\(.*?\\n)/s");

		check(calls('form_start'), array(array('user_admin.php?tab=permsgr&id=4', 'chk')), 'the group membership form');

		break;
	case 'user-legacy-realms':
	case 'group-legacy-realms':
		// a legacy realm is drawn without an undefined description
		$file = $scenario === 'user-legacy-realms' ? 'user_admin.php' : 'user_group_admin.php';
		$GLOBALS['fixture_request'] = array('id' => 4);

		ob_start();
		region($file, "/Legacy Permissions.*?\\n(\\t\\tforeach\\(\\\$all_realms as \\\$realm => \\\$name\\) \\{\\n.*?\\n\\t\\t\\}\\n)/s", array(
			'all_realms'       => array(19 => 'Legacy'),
			'user_auth_realms' => array(19 => 'Plugin -> Legacy Realm'),
		));
		ob_end_clean();

		check(calls('form_checkbox'), array(array('section19', '')), 'the legacy realm checkbox');

		break;
	case 'group-remove':
		// removing a group also removes its per-group settings
		slice('user_group_admin.php', 'user_group_remove');
		user_group_remove(6);

		check(in_array(array('DELETE FROM settings_user_group WHERE group_id = ?', array(6)), calls('db_execute_prepared'), true), true, 'the group settings were left behind');

		break;
	case 'group-settings':
		// a group setting is marked as stored only when the group has it
		$GLOBALS['fixture_request'] = array('id' => 6);
		$GLOBALS['fixture_cell']    = function ($sql, $params) {
			$stored = array('default_view_mode' => '2', 'timespan' => '7');

			if (strpos($sql, 'SELECT COUNT(*) FROM settings_user_group') === 0) {
				check($params[1], 6, 'the group the settings are read for');

				return isset($stored[$params[0]]) ? 1 : 0;
			}

			return isset($stored[$params[0]]) ? $stored[$params[0]] : '';
		};

		$vars = region('user_group_admin.php', "/^(\\t\\tforeach \\(\\\$tab_fields as \\\$field_name => \\\$field_array\\) \\{\\n.*?\\n\\t\\t\\}\\n)/ms", array(
			'form_array' => array(),
			'tab_fields' => array(
				'default_view_mode' => array('method' => 'drop_array'),
				'page_refresh'      => array('method' => 'drop_array'),
				'timespans'         => array('method' => 'custom', 'items' => array('timespan' => array(), 'timeshift' => array())),
			),
		));

		check($vars['form_array']['default_view_mode'], array('method' => 'drop_array', 'form_id' => 1, 'value' => '2'), 'a stored group setting');
		check($vars['form_array']['page_refresh'], array('method' => 'drop_array', 'value' => ''), 'a group setting that is not stored');
		check($vars['form_array']['timespans']['items'], array('timespan' => array('form_id' => 1, 'value' => '7'), 'timeshift' => array('value' => '')), 'the stored group sub-settings');

		break;
	case 'group-edit-hook':
		// plugins are told about an existing group only when it was found
		$GLOBALS['fixture_request'] = array('id' => 6);
		$hook = "/^(\\t\\tapi_plugin_hook_function\\('user_group_admin_edit'.*?\\n)/m";

		region('user_group_admin.php', $hook, array('group' => array()));
		region('user_group_admin.php', $hook, array('group' => array('id' => 6, 'name' => 'Ops')));

		check(calls('api_plugin_hook_function'), array(array('user_group_admin_edit', 0), array('user_group_admin_edit', 6)), 'the group edit hook');

		break;
	case 'group-policy-get':
	case 'group-policy-post':
		// a group's permission policy changes only on a POST
		$post = $scenario === 'group-policy-post';

		$_SERVER['REQUEST_METHOD']  = $post ? 'POST' : 'GET';
		$GLOBALS['fixture_request'] = array('update_policy' => '1', 'id' => 6);

		// a GET is refused with 405 before the dispatcher runs
		verdict(function () use ($post) {
			check(count(calls('update_policies')), $post ? 1 : 0, 'the policy updates');
			check(calls('http_response_code'), $post ? array() : array(array(405)), 'the refused method');
		});

		region('user_group_admin.php', "/^(if \\(isset_request_var\\('update_policy'\\) && .*?\\n\\}\\n\\nif \\(isset_request_var\\('update_policy'\\)\\) \\{.*?\\n\\}\\n)/ms");

		break;
	case 'group-reset-host':
	case 'group-reset-graph':
	case 'group-reset-template':
	case 'group-reset-tree':
	case 'group-reset-perm-remove':
		// a group permission change resets the members' cached permissions
		// before the page redirects, so it applies at once
		$_POST = array('chk_12' => 'on');

		verdict(function () {
			$order = array();

			foreach ($GLOBALS['fixture_calls'] as $call) {
				if ($call[0] === 'header') {
					$order[] = 'redirect';
				} elseif ($call[0] === 'reset_group_perms') {
					$order[] = (int) $call[1];
				}
			}

			check($order, array(4, 'redirect'), 'the group reset before the redirect');
		});

		if ($scenario === 'group-reset-perm-remove') {
			$GLOBALS['fixture_request'] = array('group_id' => 4, 'id' => 12, 'type' => 'graph');
			slice('user_group_admin.php', 'perm_remove');
			perm_remove();
		} else {
			$key = 'associate_' . substr($scenario, strlen('group-reset-'));

			$GLOBALS['fixture_request'] = array($key => '1', 'drp_action' => '1', 'id' => 4);
			region('user_group_admin.php', "/isset_request_var\\('" . $key . "'\\)\\) \\{\\n(\\t\\tforeach .*?\\n\\t\\texit;\\n)/s");
		}

		break;
	case 'group-member-removed':
		// a user added to or removed from a group has the group's cached
		// permissions cleared at once
		$_POST = array('chk_9' => 'on');

		$GLOBALS['fixture_request'] = array('associate_member' => '1', 'drp_action' => '2', 'id' => 4);

		verdict(function () {
			$cleared = array();

			foreach ($GLOBALS['fixture_calls'] as $call) {
				if ($call[0] === 'header') {
					break;
				}

				if ($call[0] === 'db_execute_prepared' && strpos($call[1], 'DELETE FROM user_auth_cache') === 0) {
					$cleared = array_merge($cleared, $call[2]);
				}
			}

			check($cleared, array(9), 'the accounts whose cached permissions were cleared before the redirect');
		});

		region('user_group_admin.php', "/isset_request_var\\('associate_member'\\)\\) \\{\\n(\\t\\tforeach .*?\\n\\t\\texit;\\n)/s");

		break;
	case 'group-header':
		// a group that no longer exists is edited as a new one
		$pattern = "/^(\\tif \\(!isempty_request_var\\('id'\\)\\) \\{\\n\\t\\t\\\$group = db_fetch_row_prepared.*?\\n\\t\\}\\n)/ms";

		$GLOBALS['fixture_request'] = array('id' => 6);
		check(region('user_group_admin.php', $pattern)['header_label'], 'User Group Management [new]', 'the header for a missing group');

		$GLOBALS['fixture_rows'] = array('SELECT * FROM user_auth_group WHERE id = ?' => array('id' => 6, 'name' => 'Ops & <b>'));
		check(region('user_group_admin.php', $pattern)['header_label'], 'User Group Management [edit: Ops &amp; &lt;b&gt;]', 'the header for a group');

		break;
}

// a verdict scenario prints its own result
if (strpos($scenario, 'referer-') !== 0 && strpos($scenario, 'group-policy-') !== 0 && $scenario !== 'group-reset-perm-remove') {
	print json_encode(array('scenario' => $scenario, 'passed' => true)) . "\n";
}
