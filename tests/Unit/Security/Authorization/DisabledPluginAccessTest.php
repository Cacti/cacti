<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/**
 * Disabled plugin direct web access gate (Cacti #1406, ported to 1.2.x via #9017).
 */

function disabled_plugin_access_run_php(string $code) : array {
	$runner = sys_get_temp_dir() . '/cacti-disabled-plugin-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.php';
	file_put_contents($runner, "<?php\n" . $code);

	$output   = array();
	$exitCode = 0;
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner) . ' 2>&1', $output, $exitCode);
	@unlink($runner);

	$raw = implode("\n", $output);

	return array('exit_code' => $exitCode, 'raw' => $raw);
}

test('plugin path, realm, and user_realm_auth helpers block disabled plugins while preserving core and internal realms (#1406)', function () : void {
	$root        = var_export(dirname(__DIR__, 4), true);
	$pluginsFile = var_export(dirname(__DIR__, 4) . '/lib/plugins.php', true);

	$res = disabled_plugin_access_run_php(<<<PHP
\$config = array('base_path' => $root, 'url_path' => '/cacti/');
\$plugins_integrated = array('spikekill', 'clog', 'realtime');
\$user_auth_realm_filenames = array(
	'plugins.php'     => 101,
	'monitor.php'     => 105,
	'thold_graph.php' => 106,
	'settings.php'    => 15,
	'index.php'       => 8,
	'help.php'        => -1,
);
\$GLOBALS['plugin_status'] = array('monitor' => '4', 'thold' => '1');
\$GLOBALS['plugin_realms'] = array(1 => 'internal', 5 => 'monitor', 6 => 'thold');

function db_fetch_cell_prepared(\$sql, \$params = array(), \$col = '', \$log = true) {
	if (strpos(\$sql, 'FROM plugin_config') !== false) {
		return \$GLOBALS['plugin_status'][\$params[0]] ?? false;
	}
	if (strpos(\$sql, 'FROM plugin_realms') !== false) {
		return \$GLOBALS['plugin_realms'][\$params[0]] ?? false;
	}
	return false;
}
function db_fetch_assoc_prepared(\$sql, \$params = array()) { return array(); }
function db_fetch_assoc(\$sql) { return array(); }
function read_config_option(\$name, \$force = false) { return 300; }
function read_poller_interval(\$force = false) { return 300; }
function cacti_sizeof(\$v) { return is_array(\$v) ? count(\$v) : 0; }
function array_rekey(\$arr, \$k, \$v) { return array(); }
function db_execute_prepared(\$sql, \$params = array()) {
	if (strpos(\$sql, 'SET status = 4') !== false && strpos(\$sql, 'plugin_config') !== false) {
		\$GLOBALS['plugin_status'][\$params[0]] = '4';
	} elseif (strpos(\$sql, 'SET status = 1') !== false && strpos(\$sql, 'plugin_config') !== false) {
		\$GLOBALS['plugin_status'][\$params[0]] = '1';
	}
	return true;
}
function is_realm_allowed(\$realm) { return true; }

require_once $pluginsFile;

\$out = array(
	'path_std'       => api_plugin_get_script_plugin('/var/www/cacti/plugins/monitor/monitor.php', '/cacti/plugins/monitor/monitor.php', '/var/www/cacti/plugins', '/cacti/'),
	'path_nested'    => api_plugin_get_script_plugin('/var/www/cacti/plugins/monitor/ajax/status.php', '/cacti/plugins/monitor/ajax/status.php', '/var/www/cacti/plugins', '/cacti/'),
	'path_win'       => api_plugin_get_script_plugin('C:\\\\cacti\\\\plugins\\\\thold\\\\thold_graph.php', '/plugins/thold/thold_graph.php', 'C:\\\\cacti\\\\plugins', '/'),
	'path_url_fb'    => api_plugin_get_script_plugin('/opt/ext/monitor/monitor.php', '//cacti//plugins//monitor/monitor.php', '/var/www/cacti/plugins', '/cacti/'),
	'path_idx_root'  => api_plugin_get_script_plugin('/var/www/cacti/plugins/index.php', '/cacti/plugins/index.php', '/var/www/cacti/plugins', '/cacti/'),
	'path_sibling'   => api_plugin_get_script_plugin('/var/www/cacti/plugins_extra/monitor/monitor.php', '/cacti/plugins_extra/monitor/monitor.php', '/var/www/cacti/plugins', '/cacti/'),
	'path_core'      => api_plugin_get_script_plugin('/var/www/cacti/settings.php', '/cacti/settings.php', '/var/www/cacti/plugins', '/cacti/'),
	'realm_disabled' => api_plugin_realm_is_disabled(105, true),
	'realm_enabled'  => api_plugin_realm_is_disabled(106, true),
	'realm_internal' => api_plugin_realm_is_disabled(101, true),
	'realm_core'     => api_plugin_realm_is_disabled(15, true),
	'realm_spike'    => api_plugin_realm_is_disabled(1043, true),
	'realm_extlink'  => api_plugin_realm_is_disabled(10001, true),
	'req_collision'  => api_plugin_request_is_disabled(8, $root . '/plugins/monitor/index.php', '/cacti/plugins/monitor/index.php', true),
	'req_unrestr'    => api_plugin_request_is_disabled(-1, $root . '/plugins/monitor/help.php', '/cacti/plugins/monitor/help.php', true),
	'req_uninst'     => api_plugin_request_is_disabled(0, $root . '/plugins/rogue/admin.php', '/cacti/plugins/rogue/admin.php', true),
	'req_enabled'    => api_plugin_request_is_disabled(106, $root . '/plugins/thold/thold_graph.php', '/cacti/plugins/thold/thold_graph.php', true),
	'req_plugins'    => api_plugin_request_is_disabled(101, $root . '/plugins.php', '/cacti/plugins.php', true),
	'auth_disabled'  => api_plugin_user_realm_auth('monitor.php'),
	'auth_enabled'   => api_plugin_user_realm_auth('thold_graph.php'),
	'auth_internal'  => api_plugin_user_realm_auth('plugins.php'),
);

api_plugin_disable('thold');
\$out['auth_after_disable'] = api_plugin_user_realm_auth('thold_graph.php');

print json_encode(\$out);
PHP);

	expect($res['exit_code'])->toBe(0, $res['raw']);
	$data = json_decode($res['raw'], true);
	expect($data)->toBeArray($res['raw'])
		->and($data['path_std'])->toBe('monitor')
		->and($data['path_nested'])->toBe('monitor')
		->and($data['path_win'])->toBe('thold')
		->and($data['path_url_fb'])->toBe('monitor')
		->and($data['path_idx_root'])->toBe('')
		->and($data['path_sibling'])->toBe('')
		->and($data['path_core'])->toBe('')
		->and($data['realm_disabled'])->toBeTrue()
		->and($data['realm_enabled'])->toBeFalse()
		->and($data['realm_internal'])->toBeFalse()
		->and($data['realm_core'])->toBeFalse()
		->and($data['realm_spike'])->toBeFalse()
		->and($data['realm_extlink'])->toBeFalse()
		->and($data['req_collision'])->toBeTrue()
		->and($data['req_unrestr'])->toBeTrue()
		->and($data['req_uninst'])->toBeTrue()
		->and($data['req_enabled'])->toBeFalse()
		->and($data['req_plugins'])->toBeFalse()
		->and($data['auth_disabled'])->toBeFalse()
		->and($data['auth_enabled'])->toBeTrue()
		->and($data['auth_internal'])->toBeTrue()
		->and($data['auth_after_disable'])->toBeFalse();
});

test('include/auth.php blocks disabled plugin requests across HTML, collision, JSON, text, and AJAX while allowing enabled plugins and core pages (#1406)', function () : void {
	$root        = dirname(__DIR__, 4);
	$authFile    = var_export($root . '/include/auth.php', true);
	$pluginsFile = var_export($root . '/lib/plugins.php', true);

	$run = function (array $scenario) use ($authFile, $pluginsFile) : array {
		$json = var_export(json_encode($scenario), true);

		return disabled_plugin_access_run_php(<<<PHP
\$scenario = json_decode($json, true);
define('OPER_MODE_NATIVE', 0);
define('OPER_MODE_RESKIN', 1);
define('CACTI_VERSION', '1.2.31');
define('COPYRIGHT_YEARS_SHORT', '2004-2026');
define('CACTI_LOCALE', 'en-US');

\$config = array(
	'base_path'        => '/var/www/cacti',
	'url_path'         => '/',
	'is_web'           => true,
	'cacti_db_version' => '1.2.31',
);
\$plugins_integrated = array('spikekill');
\$user_auth_realm_filenames = array(
	'plugins.php'  => 101,
	'monitor.php'  => 105,
	'settings.php' => 15,
	'index.php'    => 8,
	'help.php'     => -1,
);
\$_SERVER['SCRIPT_FILENAME'] = \$scenario['script_filename'];
\$_SERVER['SCRIPT_NAME']     = \$scenario['script_name'];
\$_SERVER['HTTP_USER_AGENT'] = 'Test';
\$_SESSION['sess_user_id']   = 1;

if (!empty(\$scenario['auth_json'])) { \$auth_json = true; }
if (!empty(\$scenario['auth_text'])) { \$auth_text = true; }
if (!empty(\$scenario['ajax'])) { \$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest'; }

\$GLOBALS['monitor_status'] = (string) \$scenario['monitor_status'];

function __(\$t, ...\$a) { return \$t; }
function check_reset_no_authentication(&\$m) {}
function read_config_option(\$name, \$force = false) { return \$name === 'auth_method' ? 1 : ''; }
function get_current_page() { return basename(\$_SERVER['SCRIPT_NAME']); }
function get_executed_script() { return \$_SERVER['SCRIPT_FILENAME']; }
function is_install_needed() { return false; }
function get_guest_account() { return 0; }
function auth_password_change_pending(\$user_id) { return false; }
function auth_session_revoked(\$user_id) { return false; }
function db_table_exists(\$t) { return false; }
function cacti_sizeof(\$v) { return is_array(\$v) ? count(\$v) : 0; }
function db_fetch_assoc_prepared(\$sql, \$params = array()) { return array(); }
function db_fetch_cell_prepared(\$sql, \$params = array(), \$col = '', \$log = true) {
	if (strpos(\$sql, 'FROM plugin_config') !== false) {
		return \$params[0] === 'monitor' ? \$GLOBALS['monitor_status'] : false;
	}
	if (strpos(\$sql, 'FROM plugin_realms') !== false) {
		if (\$params[0] == 1) return 'internal';
		if (\$params[0] == 5) return 'monitor';
		return false;
	}
	if (strpos(\$sql, 'FROM user_auth_realm') !== false) {
		return 1;
	}
	return false;
}
function db_fetch_row_prepared(\$sql, \$params = array()) {
	return array('id' => 1, 'username' => 'admin', 'enabled' => 'on');
}
function is_page_ajax() { return !empty(\$_SERVER['HTTP_X_REQUESTED_WITH']); }
function raise_ajax_permission_denied() {}
function validate_redirect_url(\$u, \$f) { return \$f; }
function html_common_header(\$t) { print '<title>' . \$t . '</title>'; }
function get_locale_direction() { return 'ltr'; }
class CactiSecureHeaders { public static function getNonceAttribute() { return ''; } }

require_once $pluginsFile;

\$src = file_get_contents($authFile);
\$src = str_replace("include('./include/global.php');", '// global stubbed', \$src);
\$src = str_replace("include_once('global_session.php');", '// session js stubbed', \$src);
\$src = str_replace("require_once('global.php');", '// global stubbed', \$src);

\$tmp = tempnam(sys_get_temp_dir(), 'cacti_auth_disabled_plugin_');
file_put_contents(\$tmp, \$src);
register_shutdown_function(function () use (\$tmp) {
	@unlink(\$tmp);
	\$code = http_response_code();
	print "\n__HTTP_CODE__=" . (\$code === false ? 200 : \$code);
});

require \$tmp;
print '__REACHED_BODY__';
PHP);
	};

	$disabledHtml = $run(array('script_filename' => '/var/www/cacti/plugins/monitor/monitor.php', 'script_name' => '/plugins/monitor/monitor.php', 'monitor_status' => 4));
	expect($disabledHtml['exit_code'])->toBe(0, $disabledHtml['raw'])
		->and($disabledHtml['raw'])->toContain('Plugin Disabled')
		->and($disabledHtml['raw'])->toContain('This plugin is currently disabled.')
		->and($disabledHtml['raw'])->toContain('__HTTP_CODE__=403')
		->and($disabledHtml['raw'])->not->toContain('__REACHED_BODY__');

	$collision = $run(array('script_filename' => '/var/www/cacti/plugins/monitor/index.php', 'script_name' => '/plugins/monitor/index.php', 'monitor_status' => 4));
	expect($collision['raw'])->toContain('Plugin Disabled')
		->and($collision['raw'])->toContain('__HTTP_CODE__=403')
		->and($collision['raw'])->not->toContain('__REACHED_BODY__');

	$unrestricted = $run(array('script_filename' => '/var/www/cacti/plugins/monitor/help.php', 'script_name' => '/plugins/monitor/help.php', 'monitor_status' => 4));
	expect($unrestricted['raw'])->toContain('Plugin Disabled')
		->and($unrestricted['raw'])->not->toContain('__REACHED_BODY__');

	$disabledJson = $run(array('script_filename' => '/var/www/cacti/plugins/monitor/monitor.php', 'script_name' => '/plugins/monitor/monitor.php', 'monitor_status' => 4, 'auth_json' => true));
	expect($disabledJson['raw'])->toContain('"status":"403"')
		->and($disabledJson['raw'])->toContain('"statusText":"Plugin Disabled"')
		->and($disabledJson['raw'])->not->toContain('__REACHED_BODY__');

	$disabledText = $run(array('script_filename' => '/var/www/cacti/plugins/monitor/monitor.php', 'script_name' => '/plugins/monitor/monitor.php', 'monitor_status' => 4, 'auth_text' => true));
	expect($disabledText['raw'])->toContain('FATAL: This plugin is currently disabled.')
		->and($disabledText['raw'])->not->toContain('__REACHED_BODY__');

	$disabledAjax = $run(array('script_filename' => '/var/www/cacti/plugins/monitor/monitor.php', 'script_name' => '/plugins/monitor/monitor.php', 'monitor_status' => 4, 'ajax' => true));
	expect($disabledAjax['raw'])->toContain('This plugin is currently disabled.')
		->and($disabledAjax['raw'])->not->toContain('__REACHED_BODY__');

	$enabled = $run(array('script_filename' => '/var/www/cacti/plugins/monitor/monitor.php', 'script_name' => '/plugins/monitor/monitor.php', 'monitor_status' => 1));
	expect($enabled['raw'])->toContain('__REACHED_BODY__');

	$corePlugins = $run(array('script_filename' => '/var/www/cacti/plugins.php', 'script_name' => '/plugins.php', 'monitor_status' => 4));
	$coreSettings = $run(array('script_filename' => '/var/www/cacti/settings.php', 'script_name' => '/settings.php', 'monitor_status' => 4));
	expect($corePlugins['raw'])->toContain('__REACHED_BODY__')
		->and($coreSettings['raw'])->toContain('__REACHED_BODY__');
});

test('a plugin whose directory is a symlink is recognised by the file that runs', function () : void {
	$root = sys_get_temp_dir() . '/cacti-linked-plugin-' . bin2hex(random_bytes(6));

	mkdir($root . '/cacti/plugins/inside', 0700, true);
	mkdir($root . '/elsewhere/monitor-1.0', 0700, true);
	mkdir($root . '/elsewhere/monitor-1.0-old', 0700, true);
	mkdir($root . '/cacti/install', 0700, true);
	symlink($root . '/elsewhere/monitor-1.0', $root . '/cacti/plugins/monitor');

	$scripts = [
		'/elsewhere/monitor-1.0/index.php'     => 'monitor',
		'/elsewhere/monitor-1.0-old/index.php' => '',
		'/cacti/plugins/monitor/index.php'     => 'monitor',
		'/cacti/plugins/inside/index.php'      => 'inside',
		'/cacti/plugins/index.php'             => '',
		'/cacti/install/index.php'             => '',
		'/cacti/index.php'                     => '',
	];

	try {
		foreach (array_keys($scripts) as $script) {
			touch($root . $script);
		}

		$pluginsFile = var_export(dirname(__DIR__, 4) . '/lib/plugins.php', true);
		$rootPath    = var_export($root, true);
		$scriptList  = var_export(array_keys($scripts), true);
		$result      = disabled_plugin_access_run_php(<<<PHP
require_once $pluginsFile;
foreach ($scriptList as \$script) {
	\$found[\$script] = api_plugin_get_script_plugin($rootPath . \$script, '/index.php', $rootPath . '/cacti/plugins', '/');
}
print json_encode(\$found);
PHP);

		expect($result['exit_code'])->toBe(0, $result['raw'])
			->and(json_decode($result['raw'], true))->toBe($scripts);
	} finally {
		foreach (array_keys($scripts) as $script) {
			if (is_file($root . $script)) {
				unlink($root . $script);
			}
		}

		unlink($root . '/cacti/plugins/monitor');
		array_map('rmdir', [$root . '/cacti/plugins/inside', $root . '/cacti/plugins', $root . '/cacti/install', $root . '/cacti',
			$root . '/elsewhere/monitor-1.0', $root . '/elsewhere/monitor-1.0-old', $root . '/elsewhere', $root]);
	}
});
