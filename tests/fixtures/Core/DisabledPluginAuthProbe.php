<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = realpath(dirname(__DIR__, 3));

if ($root === false) {
	throw new RuntimeException('Unable to resolve repository root.');
}

require $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/FakeMySQLPDO.php';

$arg = $argv[1] ?? 'html';

$presets = [
	'html' => [
		'root'            => $root,
		'script_filename' => $root . '/plugins/monitor/monitor.php',
		'script_name'     => '/cacti/plugins/monitor/monitor.php',
		'monitor_status'  => 4,
	],
	'json' => [
		'root'            => $root,
		'script_filename' => $root . '/plugins/monitor/monitor.php',
		'script_name'     => '/cacti/plugins/monitor/monitor.php',
		'monitor_status'  => 4,
		'auth_json'       => true,
	],
	'text' => [
		'root'            => $root,
		'script_filename' => $root . '/plugins/monitor/monitor.php',
		'script_name'     => '/cacti/plugins/monitor/monitor.php',
		'monitor_status'  => 4,
		'auth_text'       => true,
	],
	'ajax' => [
		'root'            => $root,
		'script_filename' => $root . '/plugins/monitor/monitor.php',
		'script_name'     => '/cacti/plugins/monitor/monitor.php',
		'monitor_status'  => 4,
		'ajax'            => true,
	],
	'allowed' => [
		'root'            => $root,
		'script_filename' => $root . '/plugins/monitor/monitor.php',
		'script_name'     => '/cacti/plugins/monitor/monitor.php',
		'monitor_status'  => 1,
	],
	'denied' => [
		'root'            => $root,
		'script_filename' => $root . '/settings.php',
		'script_name'     => '/cacti/settings.php',
		'monitor_status'  => 4,
		'deny_user'       => true,
	],
	'plugins' => [
		'root'            => $root,
		'script_filename' => $root . '/plugins/monitor/monitor.php',
		'script_name'     => '/cacti/plugins/monitor/monitor.php',
		'monitor_status'  => 4,
		'mode'            => 'plugins',
	],
];

if (isset($presets[$arg])) {
	$scenario = $presets[$arg];
} else {
	$decoded = json_decode((string) base64_decode($arg, true), true);

	if (!is_array($decoded)) {
		throw new RuntimeException('Invalid probe argument.');
	}

	$scenario = $decoded;
	$root     = (string) ($scenario['root'] ?? $root);
}

class DisabledPluginAuthProbeStatement extends PDOStatement {
	/** @var array<int, array<string, mixed>>|null */
	private ?array $rows = null;
	private int $cursor  = 0;

	protected function __construct() {
	}

	public function execute(?array $params = null) : bool {
		$result       = parent::execute($params);
		$this->cursor = 0;
		$this->rows   = $this->columnCount() > 0 ? parent::fetchAll(PDO::FETCH_ASSOC) : null;

		return $result;
	}

	public function rowCount() : int {
		return $this->rows === null ? parent::rowCount() : count($this->rows);
	}

	public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0) : mixed {
		if ($this->rows === null) {
			return parent::fetch($mode, $cursorOrientation, $cursorOffset);
		}

		if (!isset($this->rows[$this->cursor])) {
			return false;
		}

		$row = $this->rows[$this->cursor++];

		if ($mode === PDO::FETCH_NUM) {
			return array_values($row);
		}

		return $row;
	}

	public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args) : array {
		return $this->rows ?? parent::fetchAll($mode, ...$args);
	}
}

$_SERVER['SCRIPT_FILENAME'] = $scenario['script_filename'];
$_SERVER['SCRIPT_NAME']     = $scenario['script_name'];
$_SERVER['PHP_SELF']        = $scenario['script_name'];
$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['HTTP_USER_AGENT'] = 'CactiTestAgent';
$_SERVER['REMOTE_ADDR']     = '127.0.0.1';

if (!empty($scenario['ajax'])) {
	$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
}

if (!empty($scenario['auth_json'])) {
	$auth_json = true;
}

if (!empty($scenario['auth_text'])) {
	$auth_text = true;
}

if (!defined('CACTI_WEB')) {
	define('CACTI_WEB', true);
}

if (!defined('CACTI_CLI')) {
	define('CACTI_CLI', false);
}

if (!defined('CACTI_SERVER_OS')) {
	define('CACTI_SERVER_OS', (str_starts_with(PHP_OS, 'WIN')) ? 'win32' : 'unix');
}

if (!defined('POLLER_ID')) {
	define('POLLER_ID', 1);
}

if (!defined('CACTI_CONNECTION')) {
	define('CACTI_CONNECTION', 'online');
}

if (!defined('CACTI_VERSION')) {
	define('CACTI_VERSION', '1.3.0');
}

if (!defined('CACTI_VERSION_FULL')) {
	define('CACTI_VERSION_FULL', '1.3.0');
}

if (!defined('CACTI_PHP_VERSION')) {
	define('CACTI_PHP_VERSION', PHP_VERSION);
}

$no_http_headers = true;
$config          = [
	'is_web'           => true,
	'cacti_db_version' => '1.3.0',
];

$db = new FakeMySQLPDO();
$db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [DisabledPluginAuthProbeStatement::class, []]);
$db->exec('CREATE TABLE version (cacti TEXT)');
$db->exec("INSERT INTO version VALUES ('1.3.0')");
$db->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
$db->exec("INSERT INTO settings VALUES ('auth_method', '1'), ('secpass_2fa_enabled', ''), ('cacti_lockout_status', ''), ('guest_user', '0')");
$db->exec('CREATE TABLE plugin_config (id INTEGER PRIMARY KEY, directory TEXT, name TEXT, status INTEGER, author TEXT, webpage TEXT, version TEXT, last_updated TEXT)');
$db->exec('CREATE TABLE plugin_realms (id INTEGER PRIMARY KEY, plugin TEXT, file TEXT, display TEXT)');
$db->exec('CREATE TABLE plugin_hooks (id INTEGER PRIMARY KEY, name TEXT, hook TEXT, file TEXT, function TEXT, status INTEGER)');
$db->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, enabled TEXT, realm INTEGER, reset_perms INTEGER, tfa_enabled TEXT, graph_settings TEXT, show_tree TEXT, show_list TEXT, show_preview TEXT, must_change_password TEXT, password_change TEXT)');
$db->exec('CREATE TABLE user_auth_realm (realm_id INTEGER, user_id INTEGER)');
$db->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT, graph_settings TEXT, show_tree TEXT, show_list TEXT, show_preview TEXT)');
$db->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
$db->exec('CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER)');
$db->exec('CREATE TABLE external_links (id INTEGER PRIMARY KEY, enabled TEXT, title TEXT, contentfile TEXT, style TEXT, extendedstyle TEXT, refresh INTEGER, sortorder INTEGER)');
$db->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');
$db->exec('CREATE TABLE user_domains (domain_id INTEGER PRIMARY KEY, domain_name TEXT, type INTEGER, enabled TEXT, defdomain INTEGER)');
$db->exec('CREATE TABLE poller (id INTEGER, last_status TEXT, disabled TEXT)');

$db->exec("INSERT INTO plugin_realms VALUES (1, 'internal', 'plugins.php', 'Plugin Management')");
$db->exec("INSERT INTO plugin_realms VALUES (5, 'monitor', 'monitor.php', 'View Monitoring')");
$db->exec("INSERT INTO plugin_realms VALUES (6, 'thold', 'thold_graph.php', 'View Thresholds')");
$db->exec("INSERT INTO plugin_realms VALUES (7, 'spikekill', 'spikekill.php', 'SpikeKill')");
$db->prepare("INSERT INTO plugin_config VALUES (1, 'monitor', 'Monitor', ?, 'Cacti', '', '2.6', '')")->execute([$scenario['monitor_status']]);
$db->exec("INSERT INTO plugin_config VALUES (2, 'thold', 'Thresholds', 1, 'Cacti', '', '1.8', '')");
$db->exec("INSERT INTO user_auth VALUES (1, 'admin', 'on', 0, 0, '', 'on', 'on', 'on', 'on', '', 'on')");

if (!empty($scenario['deny_user'])) {
	$db->exec('INSERT INTO user_auth_realm VALUES (101, 1), (105, 1), (106, 1), (8, 1)');
} else {
	$db->exec('INSERT INTO user_auth_realm VALUES (101, 1), (105, 1), (106, 1), (8, 1), (15, 1)');
}

$tmp_plugins = null;

if (($scenario['mode'] ?? '') === 'plugins') {
	$tmp_plugins = sys_get_temp_dir() . '/cacti_disabled_plugin_probe_' . getmypid() . '_' . bin2hex(random_bytes(4));
	mkdir($tmp_plugins . '/monitor', 0700, true);
	file_put_contents($tmp_plugins . '/monitor/setup.php', "<?php\n");
	$plugins_path = $tmp_plugins;
	register_shutdown_function(static function () use ($tmp_plugins) : void {
		@unlink($tmp_plugins . '/monitor/setup.php');
		@rmdir($tmp_plugins . '/monitor');
		@rmdir($tmp_plugins);
	});
}

require_once $root . '/include/vendor/autoload.php';
require_once $root . '/include/global_path.php';
require_once $root . '/lib/database.php';

$database_type          = 'mysql';
$database_default       = 'auth_probe_db';
$database_hostname      = 'auth_probe_host';
$database_username      = 'cacti';
$database_password      = '';
$database_port          = '3306';
$database_ssl           = false;
$database_sessions      = ['auth_probe_host:3306:auth_probe_db' => $db];
$database_total_queries = 0;

require_once $root . '/lib/functions.php';
require_once $root . '/lib/headers_secure.php';
require_once $root . '/include/global_constants.php';
require_once $root . '/lib/htmx.php';
require_once $root . '/lib/html.php';
require_once $root . '/lib/html_utility.php';
require_once $root . '/include/global_languages.php';
require_once $root . '/lib/auth.php';
require_once $root . '/lib/plugins.php';
require_once $root . '/include/plugins.php';
require_once $root . '/include/global_arrays.php';
require_once $root . '/include/global_settings.php';

api_plugin_load_realms();

$_SESSION[SESS_USER_ID]  = 1;
$_SESSION[SESS_USER_2FA] = time();

if (!empty($scenario['signed_out'])) {
	$_SESSION = [];
}

if (($scenario['mode'] ?? '') === 'plugins') {
	$plugins_integrated = ['spikekill', 'clog', 'realtime'];
	$assert             = static function (bool $condition, string $message) : void {
		if (!$condition) {
			throw new RuntimeException($message);
		}
	};

	$assert(api_plugin_get_script_plugin($tmp_plugins . '/monitor/setup.php', '/plugins/monitor/setup.php', $tmp_plugins, '/') === 'monitor', 'realpath plugin match');
	$assert(api_plugin_get_script_plugin('C:\\cacti\\plugins\\thold\\thold_graph.php', '/plugins/thold/thold_graph.php', 'C:\\cacti\\plugins', '/') === 'thold', 'windows plugin match');
	$assert(api_plugin_get_script_plugin('/opt/external-plugins/monitor/monitor.php', '/cacti/plugins/monitor/monitor.php', '/var/www/cacti/plugins', '/cacti/') === 'monitor', 'url fallback match');
	$assert(api_plugin_get_script_plugin('/var/www/cacti/settings.php', '/settings.php', '/var/www/cacti/plugins', '/') === '', 'core script empty');

	$assert(api_plugin_realm_is_disabled(15, true) === false, 'core realm allowed');
	$assert(api_plugin_realm_is_disabled(10001, true) === false, 'external link realm allowed');
	$assert(api_plugin_realm_is_disabled(101, true) === false, 'internal realm allowed');
	$assert(api_plugin_realm_is_disabled(999, true) === false, 'unknown realm allowed');
	$assert(api_plugin_realm_is_disabled(107, true) === false, 'integrated plugin realm allowed');
	$assert(api_plugin_realm_is_disabled(105, true) === true, 'disabled plugin realm blocked');
	$assert(api_plugin_realm_is_disabled(106, true) === false, 'enabled plugin realm allowed');

	$assert(api_plugin_request_is_disabled(8, $tmp_plugins . '/monitor/setup.php', '/plugins/monitor/setup.php', true) === true, 'disabled plugin script blocked');
	$assert(api_plugin_request_is_disabled(106, $tmp_plugins . '/thold/thold_graph.php', '/plugins/thold/thold_graph.php', true) === false, 'enabled plugin script allowed');

	$_SESSION[SESS_USER_REALMS] = [101 => true, 105 => true, 106 => true];
	api_plugin_is_enabled('monitor', true);
	api_plugin_is_enabled('thold', true);
	$assert(api_plugin_is_enabled('monitor') === false, 'cached disabled status');
	$assert(api_plugin_user_realm_auth('monitor.php') === false, 'disabled plugin realm auth denied');
	$assert(api_plugin_user_realm_auth('thold_graph.php') === true, 'enabled plugin realm auth allowed');

	api_plugin_enable('monitor');
	$assert(api_plugin_is_enabled('monitor') === true, 'enable refreshes plugin cache');

	api_plugin_disable('thold');
	$assert(api_plugin_is_enabled('thold') === false, 'disable refreshes plugin cache');

	print json_encode(['passed' => 'plugins'], JSON_THROW_ON_ERROR) . "\n";

	exit(0);
}

// Pre-mark include/global.php as already loaded while keeping original line numbers
// so RequestCoverage attributes executed lines directly to include/auth.php.
$auth_path   = realpath($root . '/include/auth.php');
$auth_source = (string) file_get_contents((string) $auth_path);
$auth_source = str_replace("require_once('global.php');", '// global preloaded by probe', $auth_source);
$auth_source = str_replace("include_once('global_session.php');", '// session js skipped by probe', $auth_source);
$auth_source = str_replace('filter_layouts_handle_request();', '// filter layouts skipped by probe', $auth_source);

$tmp = tempnam(sys_get_temp_dir(), 'cacti_auth_probe_');

if ($tmp === false) {
	throw new RuntimeException('Unable to create temporary auth probe file.');
}

file_put_contents($tmp, $auth_source);
$GLOBALS['cacti_fixture_source_map'][realpath($tmp) ?: $tmp] = $auth_path;

register_shutdown_function(static function () use ($tmp) : void {
	@unlink($tmp);
	$code = http_response_code();
	fwrite(STDERR, 'HTTP_STATUS=' . ($code === false ? 200 : $code) . "\n");
});

require $tmp;
print 'PROBE_ALLOWED_REACHED';
