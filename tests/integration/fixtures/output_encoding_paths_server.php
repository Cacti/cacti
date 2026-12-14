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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

namespace Cacti\Test\OutputEncodingPathsE2e;

use function html_escape;
use function json_encode;

/*
 * Stand-alone HTTP server router (`php -S 127.0.0.1:<port> ...`) for the
 * OutputEncodingPathsE2eTest suite. Each route executes the real production
 * code blocks and functions modified in Cacti/cacti#8890 over live HTTP so
 * wire status codes, headers, HTML/DOM escaping, SQL quoting, and RRA path
 * containment are verified end-to-end without a database server.
 */

if (PHP_SAPI !== 'cli-server') {
	\http_response_code(404);

	exit;
}

$root  = \dirname(__DIR__, 3);
$route = (string) \parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

if ($route === '/html-filter') {
	\chdir($root);

	require $root . '/tests/bootstrap-unit.php';
	require_once $root . '/lib/html_filter.php';

	$filter = new \CactiTableFilter('Log Filters', 'clog.php?page=1', 'logfile', 'sess_clog', '', false, false);
	$filter->set_filter_array([
		'rows' => [
			[
				'filename' => ['method' => 'drop_array', 'array' => [], 'value' => 'cacti.log'],
				'rfilter'  => ['method' => 'textbox', 'filter' => FILTER_UNSAFE_RAW, 'value' => ''],
				'filter'   => ['method' => 'textbox', 'value' => ''],
			],
			[
				'rfilter' => ['method' => 'textbox', 'value' => ''],
			],
		],
	]);

	$script = (new \ReflectionMethod($filter, 'create_javascript'))->invoke($filter);

	\header('Content-Type: text/html; charset=UTF-8');
	print "<!doctype html>\n<html><head><meta charset='utf-8'></head><body>\n";
	print "<form id='logfile'><select id='filename'></select><input id='rfilter'><input id='filter'></form>\n";
	print $script;
	print "</body></html>\n";

	return;
}

require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';
require $root . '/lib/html.php';

if (!\defined('CACTI_VERSION')) {
	\define('CACTI_VERSION', '1.3.0');
}

if (!\defined('CACTI_SERVER_OS')) {
	\define('CACTI_SERVER_OS', 'unix');
}

$rra_dir = \getenv('CACTI_E2E_RRA_DIR');

if (!\defined('CACTI_PATH_RRA')) {
	\define('CACTI_PATH_RRA', \is_string($rra_dir) && $rra_dir !== '' ? $rra_dir : \sys_get_temp_dir());
}

$GLOBALS['e2e'] = [
	'request'       => \array_merge($_GET, $_POST),
	'options'       => [
		'path_cactilog'    => (string) ($_REQUEST['configured_log'] ?? "/var/log/cacti/cacti & core's.log"),
		'path_stderrlog'   => '/var/log/cacti/error.log',
		'log_action'       => (string) LOG_ACTION_PURGE,
		'max_display_rows' => '500',
	],
	'messages'      => [],
	'cells'         => [],
	'security_logs' => [],
	'network_row'   => [
		'id'           => 7,
		'name'         => 'Lab',
		'subnet_range' => '192.0.2.0/24',
		'last_started' => '2026-01-01 00:00:00',
		'last_runtime' => '4.5',
	],
	'ds_paths'      => [],
];

function grv(string $name) : mixed {
	return $GLOBALS['e2e']['request'][$name] ?? '';
}

function gnrv(string $name) : mixed {
	return grv($name);
}

function isrv(string $name) : bool {
	return \array_key_exists($name, $GLOBALS['e2e']['request']);
}

function srv(string $name, mixed $value) : void {
	$GLOBALS['e2e']['request'][$name] = $value;
}

function __(string $text, mixed ...$args) : string {
	$scalars = \array_values(\array_filter($args, 'is_scalar'));

	if ($scalars === []) {
		return $text;
	}

	return \vsprintf($text, $scalars);
}

function __esc(string $text, mixed ...$args) : string {
	return html_escape(__($text, ...$args));
}

function cacti_sizeof(mixed $data) : int {
	return \is_countable($data) ? \count($data) : 0;
}

function db_qstr(string $value) : string {
	return "'" . \addslashes($value) . "'";
}

function db_fetch_row_prepared(string $sql, array $params) : array {
	if (\str_contains($sql, 'data_template_data')) {
		$id = (int) ($params[0] ?? 0);

		return [
			'name'             => 'e2e_ds_' . $id,
			'data_source_path' => $GLOBALS['e2e']['ds_paths'][$id] ?? '',
		];
	}

	return $GLOBALS['e2e']['network_row'];
}

function generate_data_source_path(int $local_data_id) : string {
	return '<path_rra>/fallback_' . $local_data_id . '.rrd';
}

function cacti_log(string $string, bool $output = false, string $environ = 'POLLER', int $level = 0) : void {
	$GLOBALS['e2e']['security_logs'][] = [
		'message' => $string,
		'environ' => $environ,
	];
}

function cacti_normalize_windows_path(string $path) : string {
	return \str_replace('\\', '/', $path);
}

function raise_message(mixed $id, string $message = '', int $level = 0) : void {
	$GLOBALS['e2e']['messages'][] = [
		'id'      => $id,
		'message' => $message,
		'level'   => $level,
	];
}

function is_valid_pathname(string $path) : bool {
	return !\str_contains($path, '*');
}

function form_selectable_cell(mixed $contents, mixed $id, mixed $width = '', string $styleclass = '', string $title = '') : bool {
	$GLOBALS['e2e']['cells'][] = (string) $contents;

	return true;
}

function is_resource_writable(string $path) : bool {
	return \is_writable($path);
}

function read_config_option(string $name, bool $force = false) : string {
	return (string) ($GLOBALS['e2e']['options'][$name] ?? '');
}

function csrf_check(bool $fatal = true) : bool {
	$expected = \getenv('CACTI_E2E_CSRF_TOKEN');

	if (!\is_string($expected) || $expected === '') {
		$expected = 'e2e-valid-token';
	}

	return ($_POST['__csrf_magic'] ?? '') === $expected;
}

function clog_admin() : bool {
	return true;
}

function clog_validate_filename(string &$file, string &$path, string &$name, bool $rotated = false) : bool {
	$path = '/var/log/cacti';
	$name = $file;

	return true;
}

function clog_purge_logfile(string $action) : void {
	\header('X-Cacti-E2e-Log-Action: ' . $action);
}

function clog_get_logfiles() : array {
	return [];
}

function api_plugin_is_enabled(string $plugin) : bool {
	return false;
}

function get_current_page() : string {
	return 'clog.php';
}

function kill_session_var(string $name) : void {
}

function general_header() : void {
	\header('Content-Type: text/html; charset=UTF-8');
	print "<!doctype html>\n<html><head><meta charset='utf-8'></head><body>\n";
}

function form_start(string $action) : void {
	print "<form action='" . html_escape($action) . "' method='post'>\n";
}

function html_start_box(mixed ...$arguments) : void {
	print "<table>\n";
}

function html_end_box() : void {
	print "</table>\n</form>\n</body></html>\n";
}

function send_json(array $payload, int $status = 200) : void {
	\http_response_code($status);
	\header('Content-Type: application/json; charset=UTF-8');
	print json_encode($payload, JSON_THROW_ON_ERROR);
}

\cacti_fixture_source_function($root . '/include/csrf.php', 'csrf_require_post', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/clog_webapi.php', 'clog_view_logfile', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/clog_webapi.php', 'create_clog_filter', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/functions.php', 'data_source_path_is_clean', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/functions.php', 'get_data_source_path', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/functions.php', 'data_source_path_within_rra', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/functions.php', 'rrd_listed_folders', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/functions.php', 'rrd_additional_folders', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/functions.php', 'data_source_path_is_plain', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/functions.php', 'data_source_path_in_additional_folder', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/functions.php', 'data_source_path_link_names', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/functions.php', 'data_source_path_in_unavailable_folder', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/functions.php', 'data_source_path_is_allowed', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_path_is_within', __NAMESPACE__);

$GLOBALS['logfile_actions']       = [LOG_ACTION_PURGE => 'Purge', LOG_ACTION_ROTATE => 'Rotate'];
$GLOBALS['log_tail_lines']        = [];
$GLOBALS['page_refresh_interval'] = [];

switch ($route) {
	case '/clog':
		clog_view_logfile();

		return;
	case '/clog-filter':
		$mode                                       = (string) ($_GET['log_action'] ?? 'purge');
		$GLOBALS['e2e']['options']['log_action']    = $mode === 'rotate' ? (string) LOG_ACTION_ROTATE : (string) LOG_ACTION_PURGE;
		$logfile                                    = (string) ($_GET['filename'] ?? $GLOBALS['e2e']['options']['path_cactilog']);
		$GLOBALS['e2e']['options']['path_cactilog'] = $logfile;
		$filter                                     = create_clog_filter($logfile, true);
		$buttons                                    = $filter['buttons'] ?? [];

		\header('Content-Type: text/html; charset=UTF-8');
		print "<!doctype html>\n<html><head><meta charset='utf-8'></head><body>\n";

		foreach ($buttons as $key => $button) {
			if (isset($button['url'])) {
				print "<a id='btn-" . html_escape((string) $key) . "' href='" . html_escape((string) $button['url']) . "'>" . html_escape((string) ($button['display'] ?? $key)) . "</a>\n";
			}
		}

		print "<script type='application/json' id='buttons-json'>" . json_encode($buttons, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) . "</script>\n";
		print "</body></html>\n";

		return;
	case '/graphs-new':
		$field_name  = (string) ($_POST['field_name'] ?? 'ifDescr');
		$field_label = (string) ($_POST['field_label'] ?? 'Description');
		$field_names = [['field_name' => 'ifDescr'], ['field_name' => $field_name]];

		$query_state = \cacti_fixture_source_block(
			$root . '/graphs_new.php',
			__NAMESPACE__,
			'/^\t{6}(if \(cacti_sizeof\(\$field_names\)\) \{\s*foreach \(\$field_names as \$column\).*?^\t{6}\})/ms',
			['field_names' => $field_names, 'sql_query' => 'SELECT snmp_index', 'i' => 0]
		);

		$header_state = \cacti_fixture_source_block(
			$root . '/graphs_new.php',
			__NAMESPACE__,
			'/^\t{6}(foreach \(\$xml_array\[\x27fields\x27\] as \$field_name => \$field_array\) \{\s*if \(\(\$field_array\[\x27direction\x27\] == \x27input\x27[^\n]*cacti_sizeof\(\$field_names\)\).*?^\t{6}\})/ms',
			[
				'field_names'    => $field_names,
				'html_dq_header' => '',
				'xml_array'      => [
					'fields' => [
						'ifDescr' => ['direction' => 'input', 'name' => $field_label],
						'ifSpeed' => ['direction' => 'output', 'name' => 'Speed'],
					],
				],
			]
		);

		\header('Content-Type: text/html; charset=UTF-8');
		print "<!doctype html>\n<html><head><meta charset='utf-8'></head><body>\n";
		// graphs_new.php escapes $field_array['name'] with html_escape() inside the slice.
		// nosemgrep: cacti-reflected-xss
		print "<table><thead><tr class='tableHeader'>" . $header_state['html_dq_header'] . "</tr></thead></table>\n";
		print "<pre id='sql-query'>" . html_escape((string) $query_state['sql_query']) . "</pre>\n";
		print "</body></html>\n";

		return;
	case '/templates-import':
	case '/package-import':
		$orphan     = (string) ($_POST['orphan'] ?? '');
		$difference = (string) ($_POST['difference'] ?? '');
		$preview    = '/^\t{4}(\$diff_details = \x27\x27;.*?form_selectable_cell\(\$diff_details, \$id, \x27\x27, \x27white-space:pre-wrap\x27\);)/ms';

		if ($route === '/templates-import') {
			\cacti_fixture_source_block($root . '/templates_import.php', __NAMESPACE__, $preview, [
				'id'     => 3,
				'detail' => ['vals' => ['differences' => [$difference], 'orphans' => [$orphan]]],
			]);
		} else {
			\cacti_fixture_source_block($root . '/package_import.php', __NAMESPACE__, $preview, [
				'id'     => 3,
				'detail' => ['vals' => ['package' => ['differences' => [$difference], 'orphans' => [$orphan]]]],
			]);
		}

		$cell = (string) ($GLOBALS['e2e']['cells'][0] ?? '');

		\header('Content-Type: text/html; charset=UTF-8');
		print "<!doctype html>\n<html><head><meta charset='utf-8'></head><body>\n";
		print "<table><tbody><tr><td id='diff-cell' style='white-space:pre-wrap'>" . $cell . "</td></tr></tbody></table>\n";
		print "</body></html>\n";

		return;
	case '/automation-report':
		$GLOBALS['e2e']['network_row'] = [
			'id'           => 7,
			'name'         => (string) ($_POST['network_name'] ?? 'Lab'),
			'subnet_range' => (string) ($_POST['subnet_range'] ?? '192.0.2.0/24'),
			'last_started' => '2026-01-01 00:00:00',
			'last_runtime' => '4.5',
		];

		$new_ip = (string) ($_POST['ip'] ?? '192.0.2.10');
		$state  = \cacti_fixture_source_block(
			$root . '/poller_automation.php',
			__NAMESPACE__,
			'/^\t{3}(\$table_exist = \x27\x27;.*?\$output \.= \x27<\/table>\x27;\s*\})/ms',
			[
				'network_id'  => 7,
				'table_head'  => '<tr><td><i>Hostname</i></td><td><i>IP Address</i></td><td><i>SNMP Name</i></td><td><i>Has SNMP?</i></td><td><i>Responding?</i></td></tr>',
				'ids'         => [$new_ip => ['old' => ''], '192.0.2.11' => ['old' => '192.0.2.11']],
				'new_devices' => [
					[
						'ip'       => $new_ip,
						'hostname' => (string) ($_POST['hostname'] ?? 'edge'),
						'sysName'  => (string) ($_POST['sys_name'] ?? ''),
						'snmp'     => 1,
						'up'       => 1,
					],
					[
						'ip'       => '192.0.2.11',
						'hostname' => 'plain.example',
						'sysName'  => '',
						'snmp'     => 0,
						'up'       => 0,
					],
				],
			]
		);

		$subject = \str_replace(["\r", "\n"], '', (string) $state['subject']);

		\header('Content-Type: text/html; charset=UTF-8');
		\header('X-Cacti-E2e-Subject: ' . $subject);
		print "<!doctype html>\n<html><head><meta charset='utf-8'></head><body>\n";
		// poller_automation.php escapes network and device fields with html_escape() inside the slice.
		// nosemgrep: cacti-reflected-xss
		print (string) $state['output'];
		print "\n</body></html>\n";

		return;
	case '/settings-save':
		$field_name                  = (string) ($_POST['field_name'] ?? 'path_cactilog');
		$value                       = (string) ($_POST['value'] ?? '');
		$GLOBALS['e2e']['request']   = [$field_name => $value];
		$_SESSION                    = [];
		$log_path                    = '/^\t{4}(\$continue = true;\s*if \(\$field_name == \x27path_cactilog\x27.*?\$errors\[36\]\s*= 36;\s*\$continue\s*= false;\s*\})/ms';
		$state                       = \cacti_fixture_source_block($root . '/settings.php', __NAMESPACE__, $log_path, [
			'field_name' => $field_name,
			'errors'     => [],
		]);

		$ok = $state['errors'] === [] && $state['continue'] === true;

		send_json([
			'errors'       => $state['errors'],
			'continue'     => $state['continue'],
			'error_fields' => $_SESSION['sess_error_fields'] ?? [],
			'messages'     => $GLOBALS['e2e']['messages'],
		], $ok ? 200 : 422);

		return;
	case '/dsdebug':
		$id                                 = (int) ($_POST['datasource_id'] ?? 10);
		$stored_path                        = (string) ($_POST['data_source_path'] ?? '');
		$GLOBALS['e2e']['ds_paths'][$id]    = $stored_path;
		$debug                              = '/^\t{4}(\$real_path = get_data_source_path\(.*?\$info\[\x27owner\x27\] =  \$o \. \x27:\x27 \. \$g;\s*\})/ms';
		$state                              = \cacti_fixture_source_block($root . '/lib/dsdebug.php', __NAMESPACE__, $debug, [
			'c'    => ['datasource' => $id],
			'dtd'  => ['active' => 'on', 'data_source_path' => $stored_path],
			'info' => [],
		]);

		send_json([
			'real_path'     => $state['real_path'],
			'info'          => $state['info'],
			'security_logs' => $GLOBALS['e2e']['security_logs'],
		]);

		return;
	default:
		\http_response_code(404);
		print 'Unknown route';
}
