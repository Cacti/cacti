<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the plugin-service lines of the entry points that Pest cannot load:
 * the Plugins page actions, the Available list filter and status row,
 * cli/plugin_manage.php's install step, the HTTP repository setting and the
 * 1.3.0 upgrade of plugin_available. Each fragment runs from the unchanged
 * file against stubs, and the checks confirm what each one did.
 */

if (php_sapi_name() !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';

define('POLLER_ID', 2);
define('CACTI_PATH_URL', '/cacti/');

$GLOBALS['fixture_calls']  = [];
$GLOBALS['fixture_option'] = [];
$GLOBALS['fixture_vars']   = [];

/**
 * Stops the fixture when a check fails.
 *
 * @param bool   $passed  Whether the check held.
 * @param string $message What failed.
 */
function check(bool $passed, string $message) : void {
	if (!$passed) {
		fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);

		exit(1);
	}
}

/**
 * Returns the first line of a file that contains a marker.
 *
 * @param string $file   The file.
 * @param string $marker The text to find.
 *
 * @return int The line number.
 */
function line_of(string $file, string $marker) : int {
	foreach (file($file) ?: [] as $index => $line) {
		if (str_contains($line, $marker)) {
			return $index + 1;
		}
	}

	throw new RuntimeException('Marker not found: ' . $marker);
}

/**
 * The outcome the stub service reports.
 */
final class FixtureResult {
	/**
	 * @param bool   $ok      Whether the operation succeeded.
	 * @param string $message The message.
	 */
	public function __construct(public bool $ok, public string $message) {
	}
}

/**
 * Records the plugin service calls the entry points make.
 */
final class FixtureInstaller {
	/**
	 * Records a call.
	 *
	 * @param string       $method    The method.
	 * @param array<mixed> $arguments The arguments.
	 *
	 * @return FixtureResult The configured outcome.
	 */
	public function __call(string $method, array $arguments) : FixtureResult {
		$GLOBALS['fixture_calls'][] = [$method, ...$arguments];

		return new FixtureResult($GLOBALS['fixture_ok'] ?? true, 'outcome of ' . $method);
	}
}

/**
 * Stub for plugin_installer().
 *
 * @return FixtureInstaller The recorder.
 */
function plugin_installer() : FixtureInstaller {
	return new FixtureInstaller();
}

/**
 * Stub for plugin_raise_result().
 *
 * @param FixtureResult $result The outcome.
 * @param string        $id     The message id.
 */
function plugin_raise_result(FixtureResult $result, string $id) : void {
	$GLOBALS['fixture_calls'][] = ['raise', $id, $result->message];
}

/**
 * Stub for gnrv().
 *
 * @param string $name The variable.
 *
 * @return mixed The value.
 */
function gnrv(string $name) : mixed {
	return $GLOBALS['fixture_vars'][$name] ?? '';
}

/**
 * Stub for gfrv().
 *
 * @param string $name The variable.
 *
 * @return mixed The value.
 */
function gfrv(string $name) : mixed {
	return $GLOBALS['fixture_vars'][$name] ?? '';
}

/**
 * Stub for grv().
 *
 * @param string $name The variable.
 *
 * @return mixed The value.
 */
function grv(string $name) : mixed {
	return $GLOBALS['fixture_vars'][$name] ?? '';
}

/**
 * Stub for read_config_option().
 *
 * @param string $name The option.
 *
 * @return mixed The value.
 */
function read_config_option(string $name) : mixed {
	return $GLOBALS['fixture_option'][$name] ?? '';
}

/**
 * Stub for db_fetch_cell_prepared(); records the SQL.
 *
 * @param string       $sql    The SQL.
 * @param array<mixed> $params The parameters.
 *
 * @return int The count.
 */
function db_fetch_cell_prepared(string $sql, array $params = []) : int {
	if (!str_contains($sql, 'FROM plugin_available')) {
		return 0;
	}

	$GLOBALS['fixture_calls'][] = ['sql', preg_replace('/\s+/', ' ', $sql), $params];

	return $GLOBALS['fixture_updates'] ?? 0;
}

/**
 * Stub for plugin_is_compatible().
 *
 * @param string $plugin The plugin.
 *
 * @return array{compat: bool, requires: string} A range with markup in it.
 */
function plugin_is_compatible(string $plugin) : array {
	return ['compat' => false, 'requires' => 'Requires: Cacti <b>9</b>'];
}

/**
 * Stub for __().
 *
 * @param string $format  The text.
 * @param mixed  ...$args The arguments.
 *
 * @return string The text.
 */
function __(string $format, mixed ...$args) : string {
	return vsprintf($format, $args);
}

/**
 * Stub for __esc().
 *
 * @param string $format  The text.
 * @param mixed  ...$args The arguments.
 *
 * @return string The escaped text.
 */
function __esc(string $format, mixed ...$args) : string {
	return htmlspecialchars(vsprintf($format, $args), ENT_QUOTES);
}

/**
 * Stub for debug() as cli/fetch_plugins.php defines it.
 *
 * @param string $message The message.
 */
function debug(string $message) : void {
	$GLOBALS['fixture_calls'][] = ['debug', $message];
}

/**
 * Stub for db_column_exists().
 *
 * @param string $table  The table.
 * @param string $column The column.
 *
 * @return bool Whether it exists.
 */
function db_column_exists(string $table, string $column) : bool {
	return $GLOBALS['fixture_has_column'];
}

/**
 * Stub for csrf_require_post().
 */
function csrf_require_post() : void {
	$GLOBALS['fixture_posted'] = true;
}

/**
 * Stub for htmle().
 *
 * @param string $value The value.
 *
 * @return string The escaped value.
 */
function htmle(string $value) : string {
	return htmlspecialchars($value, ENT_QUOTES);
}

/**
 * Stub for api_plugin_enable().
 *
 * @param string $plugin The plugin.
 *
 * @return bool The configured outcome.
 */
function api_plugin_enable(string $plugin) : bool {
	return $GLOBALS['fixture_ok'] ?? true;
}

/**
 * Stub for api_plugin_disable().
 *
 * @param string $plugin The plugin.
 *
 * @return bool The configured outcome.
 */
function api_plugin_disable(string $plugin) : bool {
	return $GLOBALS['fixture_ok'] ?? true;
}

/**
 * Stub for plugin_check_configuration().
 *
 * @param string $plugin The plugin.
 *
 * @return bool True.
 */
function plugin_check_configuration(string $plugin) : bool {
	$GLOBALS['fixture_calls'][] = ['check', $plugin];

	return true;
}

/**
 * Stub for plugin_awaiting_upgrade().
 *
 * @param string $plugin The plugin.
 *
 * @return bool True, as for a plugin awaiting upgrade.
 */
function plugin_awaiting_upgrade(string $plugin) : bool {
	return true;
}

/**
 * Stub for db_execute().
 *
 * @param string $sql The SQL.
 */
function db_execute(string $sql) : void {
	$GLOBALS['fixture_calls'][] = ['execute', $sql];
}

/**
 * Stub for db_install_update_table().
 *
 * @param string       $table The table.
 * @param array<mixed> $data  The definition.
 */
function db_install_update_table(string $table, array $data) : void {
	$GLOBALS['fixture_calls'][] = ['update_table', $table, array_column($data['columns'], 'name')];
}

/**
 * Stub for db_install_execute().
 *
 * @param string $sql The SQL.
 */
function db_install_execute(string $sql) : void {
	$GLOBALS['fixture_calls'][] = ['install_sql', $sql];
}

$page = $root . '/plugins.php';

// The Plugins page actions call the plugin service.
$GLOBALS['fixture_vars'] = ['tag' => 'v1.0', 'id' => '7', 'archive_note' => 'note'];

$GLOBALS['fixture_calls'] = [];
$line                     = line_of($page, 'plugin_check_configuration($plugin);');
cacti_fixture_map_fragment($page, $line, $line, '$plugin = "thold";');
check($GLOBALS['fixture_calls'] === [['check', 'thold']], 'plugins.php did not run the locked configuration check');

foreach (['->upgrade(' => ['upgrade', 'thold'], '->load(' => ['load', 'thold', 'v1.0', false], '->install(' => ['install', 'thold'], '->restore(' => ['restore', 'thold', 7], '->archive(' => ['archive', 'thold', 'note'], '->uninstall($plugin)' => ['uninstall', 'thold'], '->uninstall($plugin, true)' => ['uninstall', 'thold', true]] as $marker => $expected) {
	$GLOBALS['fixture_calls'] = [];
	$line                     = line_of($page, 'plugin_installer()' . $marker);

	cacti_fixture_map_fragment($page, $line, $line, '$plugin = "thold";');
	check($GLOBALS['fixture_calls'][0] === $expected, 'plugins.php did not call the service for ' . $expected[0]);
	check($GLOBALS['fixture_calls'][1][0] === 'raise', 'plugins.php did not report ' . $expected[0]);
}

// An install that reached 1.3.0 without is_branch gets it, and its unflagged cache is dropped.
$from = line_of($page, "if (!db_column_exists('plugin_available', 'is_branch')) {");

foreach ([false, true] as $has) {
	$GLOBALS['fixture_has_column'] = $has;
	$GLOBALS['fixture_calls']      = [];

	cacti_fixture_map_fragment($page, $from, $from + 3, '');
	check(count($GLOBALS['fixture_calls']) === ($has ? 0 : 2), 'The is_branch column check ran ' . count($GLOBALS['fixture_calls']) . ' statements');
}

// The page knows the upgrade action and requires POST for it.
$from = line_of($page, '$actions = [');
cacti_fixture_map_fragment($page, $from, line_of($page, "'ajax_dnd'       => __('Drag and Drop'),") + 1, '', [line_of($page, "'ajax_dnd'       => __('Drag and Drop'),") + 1 => "];\n\$GLOBALS['fixture_actions'] = \$actions;\n"]);
check(($GLOBALS['fixture_actions']['upgrade'] ?? '') === 'Upgrade', 'The upgrade action is not listed');

$from                              = line_of($page, "if (in_array(grv('action'), [");
$GLOBALS['fixture_vars']['action'] = 'upgrade';
$GLOBALS['fixture_posted']         = false;
cacti_fixture_map_fragment($page, $from, line_of($page, 'csrf_require_post();') + 1, '');
check($GLOBALS['fixture_posted'], 'The upgrade action does not require POST');

// An installed plugin awaiting upgrade offers the Upgrade action.
$from = line_of($page, "case '3':");
cacti_fixture_map_fragment($page, $from + 1, $from + 5, '$link = ""; $plugin = ["plugin" => "thold"];', [$from + 5 => "\$link .= \"<a href='#' title='\" . __esc('Plugin can not be archived while its Upgrade is pending') . \"' class='piarchive linkEditMain'><i class='ti ti-package-export deviceDisabled'></i></a>\";\n\$GLOBALS['fixture_link'] = \$link;\n"]);
check(str_contains($GLOBALS['fixture_link'], 'action=upgrade&amp;plugin=thold'), 'The awaiting-upgrade row has no Upgrade action');

// The Available list filters branches by the stored flag.
$from = line_of($page, "if (read_config_option('github_allow_unsafe') == '') {");

foreach ([['', '', 'WHERE  pa.is_branch = 0'], ['on', '1', 'WHERE  pa.is_branch = 0'], ['on', '2', 'WHERE  pa.is_branch = 1']] as [$unsafe, $type, $where]) {
	$GLOBALS['fixture_option']['github_allow_unsafe'] = $unsafe;
	$GLOBALS['fixture_vars']['type']                  = $type;
	$GLOBALS['fixture_where']                         = '';

	cacti_fixture_map_fragment($page, $from, $from + 10, '$sql_where = "";', [$from + 10 => "}\n\$GLOBALS['fixture_where'] = \$sql_where;\n"]);
	check($GLOBALS['fixture_where'] === $where, 'Available list filter ' . $unsafe . '/' . $type . ' produced ' . $GLOBALS['fixture_where']);
}

// The status column escapes the compatibility text and checks for newer releases.
require_once $root . '/lib/html_plugins.php';

$GLOBALS['fixture_option']['github_allow_unsafe'] = '';
$GLOBALS['fixture_calls']                         = [];

$plugin = [
	'plugin'        => 'thold',
	'status'        => '-1',
	'remote_status' => '-1',
	'capabilities'  => 'remote_collect:1',
	'last_updated'  => '2026-01-01 00:00:00',
];
$row = plugin_status_cell($plugin, []);
check(substr_count($row, 'Requires: Cacti &lt;b&gt;9&lt;/b&gt;') === 2, 'Both compatibility messages must escape the requirement');
check(str_contains($GLOBALS['fixture_calls'][0][1], 'AND is_branch = 0'), 'The newer-release check did not exclude branches');
check(!str_contains($row, 'New Version'), 'No update link should appear without a newer release');

// When branch updates are allowed, the installed row links to newer publications.
foreach (['cacti_strtoupper', 'filter_value'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}

foreach (['plugin_actions', 'plugin_display_compat', 'format_plugin_row'] as $function) {
	cacti_fixture_source_function($page, $function, '');
}

$GLOBALS['fixture_option']['github_allow_unsafe'] = 'on';
$GLOBALS['fixture_updates']                       = 1;
$GLOBALS['fixture_calls']                         = [];

$status_names = [2 => 'Configuration Issues'];
$row          = format_plugin_row([
	'status'      => '2',
	'dir_md5sum'  => '',
	'webpage'     => '',
	'description' => 'Thresholds',
	'requires'    => '',
	'author'      => 'Cacti',
	'compat'      => '1.2',
	'version'     => '1.0',
] + $plugin, true, false, 'plugin_config');
[, $query, $params] = $GLOBALS['fixture_calls'][0];
check(str_contains($query, 'published_at > ?') && !str_contains($query, 'is_branch'), 'Branch updates compare publication dates');
check($params === ['thold', $plugin['last_updated']], 'The update query uses the installed plugin and date');
check(str_contains($row, "href='plugins.php?action=list&amp;state=6&amp;type=3&amp;filter=thold'>New Version</a>"), 'An available update must link to the plugin');

$plugin['last_updated']  = '0000-00-00 00:00:00';
$plugin['status']        = '1';
$plugin['remote_status'] = '0';
check(plugin_status_cell($plugin, ['Disabled', 'Enabled']) === "<td class='nowrap'>Enabled / Disabled</td>", 'The remote status uses its own label');
$plugin['status'] = '-2';
unset($plugin['capabilities']);
check(plugin_status_cell($plugin, []) === "<td class='nowrap'>Plugin Error / N/A</td>", 'Unavailable remote plugins have no status');

// cli/plugin_manage.php reports a failed install.
$cli  = $root . '/cli/plugin_manage.php';
$from = line_of($cli, '$outcome = plugin_installer()->install($plugin);');

foreach ([true, false] as $ok) {
	$GLOBALS['fixture_ok'] = $ok;
	ob_start();
	cacti_fixture_map_fragment($cli, $from, $from + 5, '$plugin = "thold";');
	$printed = (string) ob_get_clean();
	check($ok ? $printed === '' : $printed === 'ERROR: outcome of install' . PHP_EOL, 'cli/plugin_manage.php printed ' . $printed);
}

// cli/plugin_manage.php uninstalls through the service and reports a failure.
$from = line_of($cli, '$outcome = plugin_installer()->uninstall($plugin);');

foreach ([true, false] as $ok) {
	$GLOBALS['fixture_ok'] = $ok;
	ob_start();
	cacti_fixture_map_fragment($cli, $from, $from + 5, '$plugin = "thold"; $success = true;', [$from + 5 => "}\n\$GLOBALS['fixture_success'] = \$success;\n"]);
	$printed = (string) ob_get_clean();
	check($GLOBALS['fixture_success'] === $ok && ($ok ? $printed === '' : $printed === 'ERROR: outcome of uninstall' . PHP_EOL), 'cli/plugin_manage.php uninstall printed ' . $printed);
}

// cli/plugin_manage.php parses --upgrade, refuses it with --install, and runs it.
$from = line_of($cli, '$upgrade   = false;');
cacti_fixture_map_fragment($cli, $from, $from, '');

$from = line_of($cli, '$longopts = [');
cacti_fixture_map_fragment($cli, $from, line_of($cli, "'help'") + 1, '', [line_of($cli, "'help'") + 1 => "];\n\$GLOBALS['fixture_longopts'] = \$longopts;\n"]);
check(in_array('upgrade', $GLOBALS['fixture_longopts'], true), 'cli/plugin_manage.php does not accept --upgrade');

$from = line_of($cli, '$upgrade = true;');
cacti_fixture_map_fragment($cli, $from, $from, '');

$from = line_of($cli, 'if ($upgrade && ($install || $uninstall || $enable || $disable)) {');
ob_start();
cacti_fixture_map_fragment($cli, $from, $from + 4, '$upgrade = true; $install = false; $uninstall = false; $enable = false; $disable = true;', [$from + 3 => "\$GLOBALS['fixture_exit'] = 1;\n"]);
check(str_contains((string) ob_get_clean(), '--upgrade can not be combined') && ($GLOBALS['fixture_exit'] ?? 0) === 1, 'cli/plugin_manage.php allowed --upgrade with --install');

$from = line_of($cli, '$outcome = plugin_installer()->upgrade($plugin);');

foreach ([true, false] as $ok) {
	$GLOBALS['fixture_ok'] = $ok;
	ob_start();
	cacti_fixture_map_fragment($cli, $from, $from + 6, '$plugin = "thold"; $success = true;', [$from + 6 => "}\n\$GLOBALS['fixture_success'] = \$success;\n"]);
	$printed = (string) ob_get_clean();
	check($GLOBALS['fixture_success'] === $ok && $printed === ($ok ? 'NOTE: ' : 'ERROR: ') . 'outcome of upgrade' . PHP_EOL, 'cli/plugin_manage.php upgrade printed ' . $printed);
}

cacti_fixture_source_function($cli, 'display_help', '');
ob_start();
display_help();
check(str_contains((string) ob_get_clean(), '--upgrade    - Finish the upgrade'), 'The CLI help does not describe --upgrade');

// cli/plugin_manage.php reports an Enable or Disable the plugin lock refused.
foreach (['api_plugin_disable($plugin)', 'api_plugin_enable($plugin)'] as $call) {
	$from = line_of($cli, 'if (!' . $call . ') {');

	foreach ([true, false] as $ok) {
		$GLOBALS['fixture_ok'] = $ok;
		ob_start();
		cacti_fixture_map_fragment($cli, $from, $from + 3, '$plugin = "thold"; $success = true;', [$from + 3 => "}\n\$GLOBALS['fixture_success'] = \$success;\n"]);
		$printed = (string) ob_get_clean();
		check($GLOBALS['fixture_success'] === $ok && ($ok ? $printed === '' : str_starts_with($printed, 'ERROR:')), 'cli/plugin_manage.php reported ' . $call . ' as ' . $printed);
	}
}

// cli/plugin_manage.php refuses --enable and --disable while an upgrade is pending.
$from = line_of($cli, 'if (($disable || $enable) && plugin_awaiting_upgrade($plugin)) {');
ob_start();

// The fragment's continue needs a loop around it.
cacti_fixture_map_fragment($cli, $from, $from + 5, '$plugin = "thold"; $success = true; $disable = true; $enable = false;', [
	$from     => "foreach ([0] as \$unused) { if ((\$disable || \$enable) && plugin_awaiting_upgrade(\$plugin)) {\n",
	$from + 5 => "} }\n\$GLOBALS['fixture_success'] = \$success;\n",
]);
check(str_contains((string) ob_get_clean(), 'Awaiting Upgrade') && $GLOBALS['fixture_success'] === false, 'cli/plugin_manage.php enabled or disabled a plugin awaiting upgrade');

// The HTTP repository opt-in is a checkbox that is off by default.
$settings = $root . '/include/global_settings.php';
$from     = line_of($settings, "'github_allow_http' => [");

cacti_fixture_map_fragment($settings, $from, $from + 5, '', [$from => "\$GLOBALS['fixture_setting'] = ['github_allow_http' => [\n", $from + 5 => "]];\n"]);
check($GLOBALS['fixture_setting']['github_allow_http']['method'] === 'checkbox' && $GLOBALS['fixture_setting']['github_allow_http']['default'] === '', 'The HTTP repository setting is not an off-by-default checkbox');

// The 1.3.0 upgrade adds is_branch and drops the unflagged cache only once.
$upgrade = $root . '/install/upgrades/1_3_0.php';
$from    = line_of($upgrade, "\$data['columns'][]  = ['name' => 'plugin', 'type' => 'varchar(32)'") - 1;
$to      = line_of($upgrade, "db_install_execute('DELETE FROM plugin_available');") + 1;

foreach ([false, true] as $has) {
	$GLOBALS['fixture_has_column'] = $has;
	$GLOBALS['fixture_calls']      = [];

	cacti_fixture_map_fragment($upgrade, $from, $to, '');
	check(in_array('is_branch', $GLOBALS['fixture_calls'][0][2], true), 'The upgrade does not define is_branch');
	check(in_array(['install_sql', 'DELETE FROM plugin_available'], $GLOBALS['fixture_calls'], true) === !$has, 'The upgrade cache reset ran ' . ($has ? 'again' : 'never'));
}

// plugin_fetch_latest_plugins() prints progress through the command's debug().
cacti_fixture_source_function($root . '/lib/plugins.php', 'plugin_fetch_debug', '');
$GLOBALS['fixture_calls'] = [];
plugin_fetch_debug('progress');
check($GLOBALS['fixture_calls'] === [['debug', 'progress']], 'plugin_fetch_debug() did not use debug()');

print json_encode(['passed' => 'plugin-service-entry-points'], JSON_THROW_ON_ERROR) . PHP_EOL;
