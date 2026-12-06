<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Renders the form helpers, header box, report tabs, device drilldown, filter
 * script and login failure page with markup in every value they print, and
 * checks that none of it reaches the output unencoded. The checked-in
 * functions run with their original line numbers; only the request, database
 * and page shell helpers they call are replaced. The real-time graph error
 * pages end the request, so each runs in a child process of this script.
 *
 *   php EscapingSinks.php
 */

namespace CactiEscapingSinksFixture {
	if (PHP_SAPI !== 'cli') {
		exit;
	}

	$root = dirname(__DIR__, 3);

	require $root . '/tests/Helpers/RequestCoverage.php';
	require $root . '/tests/Helpers/FixtureCoverage.php';
	require $root . '/tests/Helpers/SourceSlice.php';

	const MARKUP = "x'><b id=injected>";

	// Helpers the sliced functions call, replaced for this namespace only.
	function get_current_page(bool $basename = true) : string {
		return 'graph_view.php';
	}
	function html_help_page(string $page) : bool {
		return false;
	}
	function isempty_request_var(string $name) : bool {
		return empty($GLOBALS['sink_request'][$name]);
	}
	function isset_request_var(string $name) : bool {
		return isset($GLOBALS['sink_request'][$name]);
	}
	function get_nfilter_request_var(string $name) : string {
		return (string) $GLOBALS['sink_request'][$name];
	}
	function get_request_var(string $name) : string {
		return (string) ($GLOBALS['sink_request'][$name] ?? '');
	}
	function set_request_var(string $name, string $value) : void {
		$GLOBALS['sink_request'][$name] = $value;
	}
	function get_reports_page() : string {
		return 'reports_user.php';
	}
	function get_selected_theme() : string {
		return 'classic';
	}
	function read_config_option(string $name) : string {
		return '0';
	}
	function db_fetch_assoc(string $sql) : array {
		return [];
	}
	function html_create_list() : void {
	}
	function is_realm_allowed(int $realm) : bool {
		return $realm === 3;
	}
	function db_fetch_cell_prepared(string $sql, array $params = []) : string {
		return "7'><b id=injected>";
	}
	function aggregate_build_children_url(int $id) : string {
		return '';
	}
	function read_user_setting(string $name) : string {
		return '';
	}
	function api_plugin_hook(string $hook, array $data = []) : void {
	}
	function cacti_cookie_logout() : void {
	}
	function html_common_header(string $title) : void {
	}
	function get_locale_direction() : string {
		return 'ltr';
	}

	class CactiSecureHeaders {
		public static function getNonceAttribute() : string {
			return '';
		}
	}

	function check(bool $condition, string $message) : void {
		if (!$condition) {
			throw new \RuntimeException($message);
		}
		$GLOBALS['sink_passed']++;
	}
	function render(callable $draw) : string {
		ob_start();

		try {
			$draw();

			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	$GLOBALS['sink_passed']  = 0;
	$GLOBALS['sink_request'] = [];
	$GLOBALS['config']       = ['poller_id' => 1, 'connection' => 'online', 'url_path' => '/', 'is_web' => false, 'config_options_array' => ['storage_location' => 0]];
	$GLOBALS['sink_state']   = 'done';

	foreach ([
		$root . '/lib/html.php'         => ['html_start_box', 'graph_drilldown_icons'],
		$root . '/lib/html_form.php'    => ['form_callback'],
		$root . '/lib/html_reports.php' => ['reports_tabs'],
		$root . '/lib/auth.php'         => ['auth_display_custom_error_message'],
	] as $file => $functions) {
		foreach ($functions as $function) {
			\cacti_fixture_source_function($file, $function, __NAMESPACE__);
		}
	}
}

namespace CactiEscapingSinksRealtime {
	// Helpers the real-time error pages call, replaced for this namespace only.
	function read_config_option(string $name) : string {
		if ($name === 'realtime_enabled') {
			return $GLOBALS['realtime_mode'] === 'disabled' ? '' : 'on';
		}

		return '/realtime-cache';
	}
	function is_dir(string $path) : bool {
		return $GLOBALS['realtime_mode'] !== 'missing';
	}
	function is_writable(string $path) : bool {
		return false;
	}
	function get_locale_direction() : string {
		return 'rtl';
	}

	/* Runs one error page of graph_realtime.php with its original line numbers.
	 * Each page ends the request, so a return means it did not print. */
	function run(string $mode) : void {
		$GLOBALS['realtime_mode'] = $mode;

		if ($mode === 'disabled') {
			$pattern = "/^(if \\(read_config_option\\('realtime_enabled'\\) != 'on'\\) \\{.*?^\\})$/ms";
		} else {
			$pattern = "/^(if \\(!is_dir\\(read_config_option\\('realtime_cache_path'\\)\\)\\) \\{.*?^\\})\\s+^\\\$selectedTheme/ms";
		}

		\cacti_fixture_source_block(dirname(__DIR__, 3) . '/graph_realtime.php', __NAMESPACE__, $pattern);

		throw new \RuntimeException("the real-time $mode page did not end the request");
	}

	function page(string $mode) : string {
		$env      = getenv();
		$coverage = getenv('CACTI_COVERAGE_FILE');

		// Each child keeps its own fixture coverage file; the parent writes the main one last.
		if ($coverage !== false && $coverage !== '') {
			$env['CACTI_COVERAGE_FILE'] = "$coverage.$mode.json";
		}

		$process = proc_open([PHP_BINARY, __FILE__, $mode], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $env);

		if (!is_resource($process)) {
			throw new \RuntimeException("the real-time $mode page could not be started");
		}

		$output = stream_get_contents($pipes[1]);
		fclose($pipes[1]);

		if (proc_close($process) !== 0) {
			throw new \RuntimeException("the real-time $mode page failed: $output");
		}

		return $output;
	}
}

namespace {
	use function CactiEscapingSinksFixture\check;
	use function CactiEscapingSinksFixture\render;

	$root = dirname(__DIR__, 3);

	if (!function_exists('__')) {
		function __(string $text, ...$args) : string {
			return $text;
		}
	}
	if (!function_exists('__esc')) {
		function __esc(string $text, ...$args) : string {
			return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
		}
	}
	if (!defined('CACTI_LOCALE')) {
		define('CACTI_LOCALE', 'en-US');
	}
	if (!class_exists('CactiSecureHeaders')) {
		class CactiSecureHeaders {
			public static function getNonceAttribute() : string {
				return '';
			}
		}
	}

	require_once $root . '/include/global_constants.php';
	require_once $root . '/lib/functions.php';
	require_once $root . '/lib/html.php';
	require_once $root . '/lib/html_form.php';
	require_once $root . '/lib/html_filter.php';

	if (in_array($argv[1] ?? '', ['disabled', 'missing', 'readonly'], true)) {
		CactiEscapingSinksRealtime\run($argv[1]);
	}

	$markup = CactiEscapingSinksFixture\MARKUP;
	$bare   = '<b id=injected>';

	// Form helpers
	$html = render(fn () => form_dropdown('f', [], '', '', '', $markup, ''));
	check(!str_contains($html, $bare) && str_contains($html, '&lt;b id=injected&gt;'), 'form_dropdown wrote the none entry unencoded');
	$html = render(fn () => form_dropdown('f', [], '', '', '', 'Tom &amp; Jerry', ''));
	check(str_contains($html, '>Tom &amp; Jerry</option>'), 'form_dropdown encoded an encoded none entry twice');
	$html = render(fn () => form_file("f'x", 30, $markup));
	check(!str_contains($html, $bare) && str_contains($html, "for='f&apos;x'") && str_contains($html, "id='f&apos;x' name='f&apos;x'"), 'form_file wrote its name or accept list unencoded');
	$html = render(fn () => form_file('f', '30' . $markup));
	check(!str_contains($html, $bare) && str_contains($html, "size='30'"), 'form_file wrote its size unencoded');
	$html = render(fn () => form_multi_dropdown("f'x", [$markup => 'One', 2 => 'Two'], [], 'id', 'multiselect ' . $markup));
	check(!str_contains($html, $bare) && str_contains($html, "name='f&apos;x[]'"), 'form_multi_dropdown wrote its class, name or values unencoded');
	$field = ['method' => 'template_drop_array', 'array' => [1 => $markup], 'value' => 1];
	$html  = render(function () use ($field) {
		draw_edit_control('f', $field);
	});
	check(!str_contains($html, $bare), 'template_drop_array wrote its display value unencoded');
	$html = render(fn () => CactiEscapingSinksFixture\form_callback('f', 'SELECT 1', 'name', 'id', 'cb', '', '', $markup, '', $markup));
	check(!str_contains($html, $bare) && str_contains($html, "class='x&apos;&gt;&lt;b id=injected&gt;'"), 'form_callback wrote its none entry or class unencoded');

	// Header box, report tabs, drilldown icons
	$encoded = 'x&apos;&gt;&lt;b id=injected&gt;';
	$html    = render(fn () => CactiEscapingSinksFixture\html_start_box('Title', '100%', true, 3, 'center', 'page.php', $markup));
	check(!str_contains($html, $bare) && str_contains($html, "title='$encoded'"), 'html_start_box wrote its add label unencoded');
	$html = render(fn () => CactiEscapingSinksFixture\html_start_box('Title', '100%', true, 3, 'center', 'page.php', 'Tom &amp; Jerry'));
	check(str_contains($html, "title='Tom &amp; Jerry'"), 'html_start_box encoded an encoded add label twice');
	$html = render(fn () => CactiEscapingSinksFixture\html_start_box('Title', '100%', true, 3, 'center', [['title' => $markup, 'id' => $markup, 'class' => $markup]]));
	check(!str_contains($html, $bare) && substr_count($html, $encoded) >= 3, 'html_start_box wrote an icon title, id or class unencoded');
	$GLOBALS['sink_request'] = ['id' => '7', 'tab' => "details'&x=<b>"];
	$html                    = render(fn () => CactiEscapingSinksFixture\reports_tabs(7));
	check(str_contains($html, 'action=send&amp;id=7&amp;tab=details%27%26x%3D%3Cb%3E') && !str_contains($html, '<b>'), 'reports_tabs did not encode the tab');
	$html = render(fn () => CactiEscapingSinksFixture\graph_drilldown_icons(5));
	check(!str_contains($html, $bare) && str_contains($html, 'host.php?action=edit&amp;id=7'), 'graph_drilldown_icons printed the device id unchanged');

	// Filter script
	$filter = new CactiTableFilter('Header', 'graphs.php' . '"+alert(1)+"</script>', 'form_filter');
	$filter->set_filter_array(['rows' => [['filter' => ['method' => 'textbox', 'friendly_name' => 'Filter', 'filter' => FILTER_DEFAULT, 'default' => '', 'max_length' => 20]]]]);
	$script = new ReflectionMethod($filter, 'create_javascript');
	$html   = render(fn () => $script->invoke($filter));
	check(!str_contains($html, '"+alert(1)+"') && str_contains($html, 'graphs.php\u0022+alert(1)+\u0022\u003C\/script\u003E'), 'the filter script wrote its action unencoded');

	// Login failure page
	$html = render(fn () => CactiEscapingSinksFixture\auth_display_custom_error_message($markup));
	check(str_contains($html, "<html lang='en-US' dir='ltr'>") && !str_contains($html, $bare), 'the login failure page lacks lang and dir or wrote its message unencoded');

	// Real-time graph error pages
	foreach (['disabled' => 'Real-time has been disabled', 'missing' => 'does not exist', 'readonly' => 'is not writable'] as $mode => $text) {
		$html = CactiEscapingSinksRealtime\page($mode);
		check(str_contains($html, "<html lang='en-US' dir='rtl'>") && str_contains($html, $text), "the real-time $mode page lacks lang and dir");
	}

	print json_encode(['passed' => $GLOBALS['sink_passed']]);
}
