<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Settings written into the scripts of the profile and password change pages
 * are JavaScript literals whatever the stored value, so an empty setting does
 * not stop the script. The password change page shows its version line.
 * The profile page stores each setting when it changes, so its Save button
 * does not post the settings again.
 */

namespace ProfileScriptValuesTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

foreach (['settings_javascript', 'form_save'] as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/auth_profile.php', $function, __NAMESPACE__);
}

const COPYRIGHT_YEARS_SHORT = '2004-2026';

final class CactiSecureHeaders {
	public static function getNonceAttribute() : string {
		return '';
	}
}

function read_config_option(string $name) : string {
	return $GLOBALS['script_options'][$name] ?? '';
}

function get_nfilter_request_var(string $name, mixed $default = '') : mixed {
	return $GLOBALS['script_request'][$name] ?? $default;
}

function isset_request_var(string $name) : bool {
	return isset($GLOBALS['script_request'][$name]);
}

function get_selected_theme() : string {
	return 'modern';
}

function __(string $text, mixed ...$args) : string {
	return vsprintf($text, $args);
}

function __esc(string $text) : string {
	return htmlspecialchars($text, ENT_QUOTES);
}

function csrf_require_post() : void {
}

function get_guest_account() : int {
	return 0;
}

function cacti_user_is_guest_account(int $user, int $guest) : bool {
	return false;
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function is_view_allowed(string $view) : bool {
	return true;
}

function save_user_settings(int $user = -1) : void {
	$GLOBALS['script_saved'][] = $user;
}

function auth_profile_hide_disabled_settings() : void {
}

function api_plugin_hook(string $name) : void {
	$GLOBALS['script_saved'][] = $name;
}

function raise_message(mixed $id) : void {
}

function kill_session_var(string $name) : void {
}

/* the value the script assigns to a variable, which must parse as a literal */
function script_literal(string $script, string $variable) : mixed {
	expect(preg_match('/var ' . $variable . '\s*=\s*(.*?);\n/', $script, $match))->toBe(1);

	return json_decode($match[1], false, 2, JSON_THROW_ON_ERROR);
}

function profile_script(string $font_method) : string {
	$GLOBALS['script_options'] = ['font_method' => $font_method];

	ob_start();
	settings_javascript();

	return ob_get_clean();
}

function password_page(string $minlen) : string {
	$GLOBALS['script_options'] = ['secpass_minlen' => $minlen];

	$source = file_get_contents(dirname(__DIR__, 4) . '/auth_changepassword.php');

	expect(preg_match("~\n\t\t(<div class='versionInfo'>.*?var minChars=[^\n]*\n)~s", $source, $match))->toBe(1);

	$version = '1.2.32';

	ob_start();
	eval('namespace ' . __NAMESPACE__ . '; ?>' . $match[1]);

	return ob_get_clean();
}

test('the font method is a literal in the profile script', function (string $stored, mixed $literal) : void {
	expect(script_literal(profile_script($stored), 'themeFonts'))->toBe($literal);
})->with([
	'theme'   => ['1', '1'],
	'system'  => ['0', '0'],
	'not set' => ['', ''],
]);

test('a font method with quotes and markup stays inside its string literal', function () : void {
	$stored = "1\"; alert(1); //</script><b>";
	$script = profile_script($stored);

	expect(script_literal($script, 'themeFonts'))->toBe($stored)
		->and($script)->not->toContain('</script><b>')
		->and($script)->toContain('"1\\"; alert(1); \/\/<\/script><b>"');
});

test('the minimum password length is a number in the password change script', function (string $stored, int $literal) : void {
	expect(script_literal(password_page($stored), 'minChars'))->toBe($literal);
})->with([
	'eight'   => ['8', 8],
	'not set' => ['', 0],
]);

test('the password change page shows its version', function () : void {
	expect(password_page('8'))->toContain("<div class='versionInfo'>Version 1.2.32 | 2004-2026</div>");
});

test('the profile script stores each setting as it changes and the Save button does not post them again', function () : void {
	$script = profile_script('1');

	expect($script)->toContain("\$.post('auth_profile.php?tab='+currentTab+'&action=update_data', {")
		->toContain("\$.post('auth_profile.php?header=false', \$('input, select, textarea').serialize())");

	$GLOBALS['script_saved']   = [];
	$GLOBALS['script_request'] = ['default_height' => '200'];
	$_SESSION                  = ['sess_user_id' => 7];

	form_save();

	expect($GLOBALS['script_saved'])->toBe([]);
});

/* the user and group editors write the same settings into their scripts */
test('the user and group editors write the settings as literals', function (string $file, string $variable, string $option, mixed $literal) : void {
	$GLOBALS['script_options'] = [$option => ''];

	$source = file_get_contents(dirname(__DIR__, 4) . '/' . $file);

	expect(preg_match('/var ' . $variable . '=<\?php print (.*?);\?>;/', $source, $match))->toBe(1);

	$script = 'var ' . $variable . '=' . eval('namespace ' . __NAMESPACE__ . '; return ' . $match[1] . ';') . ";\n";

	expect(script_literal($script, $variable))->toBe($literal);
})->with([
	'user font method'     => ['user_admin.php', 'themeFonts', 'font_method', ''],
	'user password length' => ['user_admin.php', 'minChars', 'secpass_minlen', 0],
	'group font method'    => ['user_group_admin.php', 'themeFonts', 'font_method', ''],
]);
