<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the lines where core calls the Audit Log directly, now that its hooks
 * are gone: logout, permission denied, the authorization check, the poller's
 * end of cycle, the Settings page's Audit tab, the CLI plugin guard and the
 * offline Remote Data Collector menu. Each fragment runs from the unchanged
 * file against stubs, and the checks confirm what each one did.
 */

if (php_sapi_name() !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';

$GLOBALS['fixture_calls'] = [];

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

function __(string $text, mixed ...$args) : string {
	return $text;
}

function audit_logout_pre_session_destroy() : void {
	$GLOBALS['fixture_calls'][] = 'logout_pre';
}

function audit_logout_post_session_destroy() : void {
	$GLOBALS['fixture_calls'][] = 'logout_post';
}

function audit_access_denied() : void {
	$GLOBALS['fixture_calls'][] = 'denied';
}

function audit_poller_bottom() : void {
	$GLOBALS['fixture_calls'][] = 'poller_bottom';
}

function audit_user_is_admin() : bool {
	return $GLOBALS['fixture_admin'] ?? false;
}

function api_plugin_hook_function(string $name, mixed $data = '') : mixed {
	$GLOBALS['fixture_calls'][] = 'hook:' . $name;

	return $GLOBALS['fixture_reskin'] ?? false ? OPER_MODE_RESKIN : $data;
}

// logout.php records the logout before the session goes and confirms it after
$file = $root . '/logout.php';

foreach (['audit_logout_pre_session_destroy();', 'audit_logout_post_session_destroy();'] as $marker) {
	$line = line_of($file, $marker);
	cacti_fixture_map_fragment($file, $line, $line, '');
}

check($GLOBALS['fixture_calls'] === ['logout_pre', 'logout_post'], 'logout.php did not record the logout');

// permission_denied.php records the denial
$GLOBALS['fixture_calls'] = [];
$file                     = $root . '/permission_denied.php';
$line                     = line_of($file, 'audit_access_denied();');
cacti_fixture_map_fragment($file, $line, $line, '');
check($GLOBALS['fixture_calls'] === ['denied'], 'permission_denied.php did not record the denial');

// poller.php runs the Audit Log's end of cycle work on the main and remote pollers
$GLOBALS['fixture_calls'] = [];
$file                     = $root . '/poller.php';

foreach (file($file) as $index => $text) {
	if (trim($text) === 'audit_poller_bottom();') {
		cacti_fixture_map_fragment($file, $index + 1, $index + 1, '');
	}
}

check($GLOBALS['fixture_calls'] === ['poller_bottom', 'poller_bottom'], 'poller.php did not run the Audit Log on both paths');

// settings.php hides the Audit tab from a user without Audit Log Admin
$file = $root . '/settings.php';
$from = line_of($file, 'if (!audit_user_is_admin()) {');
cacti_fixture_map_fragment($file, $from, $from + 2, '$tabs = ["general" => "General", "audit" => "Audit"];', [$from + 2 => "}\n\$GLOBALS['fixture_tabs'] = \$tabs;\n"]);
check($GLOBALS['fixture_tabs'] === ['general' => 'General'], 'settings.php showed the Audit tab to a user without Audit Log Admin');

// It lists the Audit tab with the system tabs
$from = line_of($file, '$system_tabs = [');
$to   = line_of($file, "'audit'\n") + 1;
cacti_fixture_map_fragment($file, $from, $to, '', [$to => "];\n\$GLOBALS['fixture_system_tabs'] = \$system_tabs;\n"]);
check(end($GLOBALS['fixture_system_tabs']) === 'audit', 'settings.php does not count the Audit tab as a system tab');

// Its search skips the Audit settings for a user without Audit Log Admin
$from = line_of($file, '$audit_admin = audit_user_is_admin();');
cacti_fixture_map_fragment($file, $from, $from + 5, '$settings = ["general" => [], "audit" => []]; $GLOBALS["fixture_searched"] = [];', [$from + 5 => "}\n\$GLOBALS['fixture_searched'][] = \$tab; }\n"]);
check($GLOBALS['fixture_searched'] === ['general'], 'settings.php searched the Audit settings for a user without Audit Log Admin');

// cli/plugin_manage.php refuses to manage an integrated plugin
$file = $root . '/cli/plugin_manage.php';
$line = line_of($file, 'global $plugins_integrated;');
cacti_fixture_map_fragment($file, $line, $line, '');

$from = line_of($file, 'if (in_array($plugin, $plugins_integrated, true)) {');
ob_start();

// The fragment's continue needs a loop around it
cacti_fixture_map_fragment($file, $from, $from + 5, '$plugins_integrated = ["audit"]; $plugin = "audit"; $success = true;', [
	$from     => "foreach ([0] as \$unused) { if (in_array(\$plugin, \$plugins_integrated, true)) {\n",
	$from + 5 => "} }\n\$GLOBALS['fixture_success'] = \$success;\n",
]);
check(str_contains((string) ob_get_clean(), 'is integrated into Cacti') && $GLOBALS['fixture_success'] === false, 'cli/plugin_manage.php managed an integrated plugin');

// An offline Remote Data Collector's menu still offers the Audit Log
$file = $root . '/include/global_arrays.php';
$from = line_of($file, "'user_log.php'  => __('User Log'),") - 12;
$to   = line_of($file, "'audit.php'     => __('Audit Log'),") + 2;
cacti_fixture_map_fragment($file, $from, $to, '', [$to => "];\n\$GLOBALS['fixture_menu'] = \$menu;\n"]);
check(isset($GLOBALS['fixture_menu']['Utilities']['audit.php']), 'The offline Remote Data Collector menu has no Audit Log');

// The installer upgrades a Remote Data Collector's own Audit tables before its version, and stops when it can not
define('CACTI_PATH_INSTALL', __DIR__ . '/audit-install-root');

$file = $root . '/lib/installer.php';
$from = line_of($file, "// The collector's own Audit Log tables are upgraded before its version moves on");

foreach ([true => '', false => 'Unable to upgrade the Audit Log tables of this Remote Data Collector.  They were left for the next upgrade attempt.'] as $adopted => $expected) {
	$GLOBALS['fixture_calls']   = [];
	$GLOBALS['fixture_adopted'] = (bool) $adopted;

	cacti_fixture_map_fragment($file, $from, $from + 7, '$failure = ""; $local_db_cnn_id = "local";', [$from + 7 => "}\n\$GLOBALS['fixture_failure'] = \$failure;\n"]);
	check($GLOBALS['fixture_calls'] === ['collector:local'] && $GLOBALS['fixture_failure'] === $expected, 'The installer did not upgrade the collector Audit tables before its version');
}

// A full sync upgrades a collector's own Audit tables before it replicates anything, and stops when it can not
function replicate_out_audit_schema(mixed $rcnn_id, int $remote_poller_id) : bool {
	$GLOBALS['fixture_calls'][] = 'sync:' . $rcnn_id . ':' . $remote_poller_id;

	return $GLOBALS['fixture_adopted'];
}

$file = $root . '/lib/poller.php';
$from = line_of($file, "// A collector's own Audit tables are upgraded before its version moves on");

foreach ([true, false] as $adopted) {
	$GLOBALS['fixture_calls']     = [];
	$GLOBALS['fixture_adopted']   = $adopted;
	$GLOBALS['fixture_continued'] = false;

	cacti_fixture_map_fragment($file, $from, $from + 3, '$class = "all"; $rcnn_id = "remote"; $remote_poller_id = 2;', [$from + 3 => "}\n\$GLOBALS['fixture_continued'] = true;\n"]);
	check($GLOBALS['fixture_calls'] === ['sync:remote:2'] && $GLOBALS['fixture_continued'] === $adopted, 'A full sync went on past Audit tables it could not upgrade');
}

// Outside the installer, the sync's schema probes stop answering from their cache
$from = line_of($file, "if (!defined('IN_CACTI_INSTALL') && !defined('IN_PLUGIN_INSTALL')) {");
cacti_fixture_map_fragment($file, $from, $from + 2, '');
check(defined('IN_PLUGIN_INSTALL'), 'A full sync left the schema probes answering from their cache');

// include/auth.php records a denial and lets a plugin draw its own page, which ends the request
$GLOBALS['fixture_calls'] = [];
$file                     = $root . '/include/auth.php';
$from                     = line_of($file, 'audit_access_denied();') - 1;
cacti_fixture_map_fragment($file, $from, $from + 6, '$plugin_disabled = false;');
check($GLOBALS['fixture_calls'] === ['denied', 'hook:custom_denied'], 'include/auth.php did not record the denial');

$GLOBALS['fixture_reskin'] = true;

register_shutdown_function(static function () : void {
	check($GLOBALS['fixture_calls'] === ['denied', 'hook:custom_denied', 'denied', 'hook:custom_denied'], 'include/auth.php did not stop for a plugin page');

	print json_encode(['passed' => 'audit-call-sites']) . PHP_EOL;
});

cacti_fixture_map_fragment($file, $from, $from + 6, '$plugin_disabled = false;');

check(false, 'include/auth.php went on after a plugin drew its own page');
