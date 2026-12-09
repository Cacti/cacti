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
 * The selected theme becomes part of file paths, and a stored value can
 * predate the checks made when it is saved. The unchanged production
 * functions run against a temporary installation tree whose rrdtheme.php
 * files record that they were loaded, so each test shows which theme
 * directory a stored or requested name actually reaches.
 */

namespace ThemeNameHardeningTest;

require_once dirname(__DIR__, 3) . '/Helpers/SecurityTestHelpers.php';

const RRD_NL = " \\\n";

final class StopImage extends \RuntimeException {
}

/* a temporary installation: two installed themes, one without main.css and a directory outside include/themes */
function make_tree() : string {
	$base = sys_get_temp_dir() . '/cacti-theme-' . bin2hex(random_bytes(6));

	foreach (array('include/themes/modern', 'include/themes/dark', 'include/themes/classic', 'include/themes/nocss', 'include/other') as $dir) {
		mkdir($base . '/' . $dir, 0700, true);
	}

	foreach (array('include/themes/modern', 'include/themes/dark', 'include/themes/classic', 'include/other') as $dir) {
		file_put_contents($base . '/' . $dir . '/main.css', '');
		file_put_contents($base . '/' . $dir . '/rrdtheme.php', '<?php $GLOBALS[\'theme_loaded\'][] = ' . var_export($dir, true) . ';');
	}

	return $base;
}

function remove_tree(string $path) : void {
	foreach (scandir($path) as $entry) {
		if ($entry !== '.' && $entry !== '..') {
			is_dir($path . '/' . $entry) ? remove_tree($path . '/' . $entry) : unlink($path . '/' . $entry);
		}
	}

	rmdir($path);
}

/* --- the Cacti API the production functions call --- */

function read_config_option($name, $force = false) {
	return $GLOBALS['options'][$name] ?? '';
}

function set_install_config_option($name, $value) {
	$GLOBALS['options'][$name] = $value;
}

function read_user_setting($name, $default = false, $force = false) {
	return $default;
}

function db_table_exists($table) {
	return true;
}

function db_fetch_cell_prepared($sql, $params = array(), $column = '', $log = true) {
	$GLOBALS['queries'][] = array(preg_replace('/\s+/', ' ', trim($sql)), $params);

	return $GLOBALS['stored_theme'];
}

function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['queries'][] = array(preg_replace('/\s+/', ' ', trim($sql)), $params);

	return true;
}

function is_view_allowed($realm) {
	return true;
}

function kill_session_var($name) {
	unset($_SESSION[$name]);
}

function isset_request_var($name) {
	return isset($_REQUEST[$name]);
}

function get_nfilter_request_var($name, $default = '') {
	return $_REQUEST[$name] ?? $default;
}

function set_request_var($name, $value) {
	$_REQUEST[$name] = $value;
}

function set_user_setting($name, $value, $user = -1) {
	$GLOBALS['stored'][$name] = $value;
}

function get_rrdtool_version() {
	return '1.7.2';
}

function cacti_version_compare($a, $b, $op) {
	return version_compare($a, $b, $op);
}

function rrdtool_function_set_font($type, $no_legend, $themefonts) {
	return '';
}

function rrdtool_parse_error($string) {
	return $string;
}

/* the error image is drawn after the theme is loaded; stop there */
function imagecreatetruecolor($width, $height) {
	throw new StopImage();
}

function log_install_medium($tag, $text) {
}

function log_install_debug($tag, $text) {
}

function __($text) {
	return $text;
}

/* --- the unchanged production code --- */

$root   = dirname(__DIR__, 4);
$source = '';

foreach (array(
	'lib/functions.php' => array('cacti_is_theme_name', 'get_selected_theme', 'cacti_validate_theme', 'cacti_user_setting_value_allowed', 'save_user_settings'),
	'auth_profile.php'  => array('api_auth_update_user_setting'),
	'lib/rrd.php'       => array('rrdtool_function_theme_font_options', 'rrdtool_create_error_image'),
) as $file => $functions) {
	foreach ($functions as $function) {
		// cacti_is_theme_name() is new with this change; the other functions must exist
		$code = \cacti_test_extract_php_function($root . '/' . $file, $function);

		if ($code === '' && $function !== 'cacti_is_theme_name') {
			throw new \RuntimeException('Cannot locate ' . $function . ' in ' . $file);
		}

		$source .= $code . "\n\n";
	}
}

/*
 * The sink tests replace get_selected_theme() with a stub so that they show
 * the include path is checked where it is built, whatever the theme source.
 */
$source = str_replace('function get_selected_theme(', 'function real_get_selected_theme(', $source);

$installer = \cacti_test_extract_php_function($root . '/lib/installer.php', 'setTheme');

if ($installer === '') {
	throw new \RuntimeException('Cannot locate Installer::setTheme()');
}

$source .= "class Installer {\n\tconst STEP_WELCOME = 1;\n\tpublic \$theme = '';\n\tpublic \$errors = array();\n\n"
	. "\tpublic function set(\$theme) {\n\t\t\$this->setTheme(\$theme);\n\t}\n\n"
	. "\tprivate function addError(\$step, \$field, \$message) {\n\t\t\$this->errors[\$field] = \$message;\n\t}\n\n"
	. "\tprivate " . $installer . "\n}\n";

$temporary = tempnam(sys_get_temp_dir(), 'theme-name-');
file_put_contents($temporary, '<?php namespace ' . __NAMESPACE__ . ";\n" . $source);
require $temporary;
unlink($temporary);

function get_selected_theme() {
	return $GLOBALS['forced_theme'] ?? real_get_selected_theme();
}

/* cacti_validate_theme() caches the installed themes, so one tree serves the whole file */
$GLOBALS['tree'] = make_tree();
register_shutdown_function(function () {
	remove_tree($GLOBALS['tree']);
});

function reset_state(array $session = array()) : void {
	$GLOBALS['config']       = array('base_path' => $GLOBALS['tree'], 'cacti_server_os' => 'unix');
	$GLOBALS['options']      = array('selected_theme' => 'modern');
	$GLOBALS['themes']       = array('classic' => 'Classic', 'dark' => 'Dark', 'modern' => 'Modern');
	$GLOBALS['dejavu_paths'] = array();
	$GLOBALS['queries']      = array();
	$GLOBALS['stored']       = array();
	$GLOBALS['stored_theme'] = '';
	$GLOBALS['theme_loaded'] = array();
	$_REQUEST                = array();
	$_SESSION                = $session;

	unset($GLOBALS['forced_theme'], $_COOKIE['CactiColorMode']);
}

/* the error image function opens an output buffer before it loads the theme */
function draw_error_image() : void {
	$level = ob_get_level();

	try {
		rrdtool_create_error_image('marker');
	} catch (StopImage $e) {
	}

	while (ob_get_level() > $level) {
		ob_end_clean();
	}
}

/* the theme files the graph functions load for the given theme name */
function loaded_by_graph_sinks(string $theme) : array {
	reset_state(array('sess_user_id' => 7));
	$GLOBALS['forced_theme'] = $theme;

	$graph = array();
	rrdtool_function_theme_font_options($graph);
	$font_options = $GLOBALS['theme_loaded'];

	$GLOBALS['theme_loaded'] = array();

	draw_error_image();

	return array('font options' => $font_options, 'error image' => $GLOBALS['theme_loaded']);
}

beforeEach(function () {
	$this->saved = array($GLOBALS['config'] ?? null, $_SESSION ?? null, $_REQUEST);
});

afterEach(function () {
	list($GLOBALS['config'], $session, $_REQUEST) = $this->saved;

	if ($session === null) {
		unset($_SESSION);
	} else {
		$_SESSION = $session;
	}
});

test('an installed theme directory name is a theme name', function () {
	reset_state();

	expect(cacti_is_theme_name('modern'))->toBeTrue()
		->and(cacti_is_theme_name('dark'))->toBeTrue();
});

test('a value is not a theme name unless it is a plain installed directory name with a main.css', function ($value) {
	reset_state();

	expect(cacti_is_theme_name($value))->toBeFalse();
})->with(array(
	'parent reference'       => array('../other'),
	'detour through a theme' => array('modern/../modern'),
	'detour out of the tree' => array('modern/../../other'),
	'backslash separator'    => array('modern\\..\\modern'),
	'leading separator'      => array('/modern'),
	'trailing separator'     => array('modern/'),
	'quote'                  => array("modern'"),
	'trailing newline'       => array("modern\n"),
	'leading dot'            => array('.modern'),
	'empty string'           => array(''),
	'no main.css'            => array('nocss'),
	'not installed'          => array('absent'),
	'array'                  => array(array('modern')),
	'null'                   => array(null),
));

test('a session theme outside the themes directory is not returned', function () {
	reset_state(array('selected_theme' => '../other'));

	expect(real_get_selected_theme())->toBe('modern')
		->and($_SESSION['selected_theme'])->toBe('modern');
});

test('an installed session theme is returned unchanged', function () {
	reset_state(array('selected_theme' => 'dark'));

	expect(real_get_selected_theme())->toBe('dark')
		->and($GLOBALS['queries'])->toBe(array());
});

test('a stored user theme outside the themes directory is replaced by an installed one', function () {
	reset_state(array('sess_user_id' => 7));
	$GLOBALS['stored_theme'] = '../other';

	expect(real_get_selected_theme())->toBe('dark')
		->and($_SESSION['selected_theme'])->toBe('dark')
		->and($GLOBALS['queries'][1])->toBe(array('UPDATE settings_user SET value = ? WHERE user_id = ? AND name = "selected_theme"', array('dark', 7)));
});

test('a stored installed user theme is returned', function () {
	reset_state(array('sess_user_id' => 7));
	$GLOBALS['stored_theme'] = 'classic';

	expect(real_get_selected_theme())->toBe('classic')
		->and($GLOBALS['queries'])->toHaveCount(1);
});

test('a default theme outside the themes directory gives way to an installed one without a user session', function () {
	reset_state();
	$GLOBALS['options']['selected_theme'] = '../other';

	expect(real_get_selected_theme())->toBe('dark')
		->and($GLOBALS['queries'])->toBe(array());
});

test('a failing default falls back to a fixed name when no theme is listed', function () {
	reset_state();
	$GLOBALS['options']['selected_theme'] = '../other';
	$GLOBALS['themes'] = array();

	expect(real_get_selected_theme())->toBe('modern');
});

test('both graph theme includes load only an installed theme', function () {
	expect(loaded_by_graph_sinks('../other'))->toBe(array(
		'font options' => array('include/themes/modern'),
		'error image'  => array('include/themes/modern'),
	));
});

test('both graph theme includes load the selected installed theme', function () {
	expect(loaded_by_graph_sinks('dark'))->toBe(array(
		'font options' => array('include/themes/dark'),
		'error image'  => array('include/themes/dark'),
	));
});

test('a stored user theme outside the themes directory never reaches a graph theme include', function () {
	reset_state(array('sess_user_id' => 7));
	$GLOBALS['stored_theme'] = '../other';

	$graph = array();
	rrdtool_function_theme_font_options($graph);

	draw_error_image();

	expect($GLOBALS['theme_loaded'])->toBe(array('include/themes/dark', 'include/themes/dark'));
});

test('the profile update stores only an installed theme', function () {
	$settings = array('general' => array('selected_theme' => array('method' => 'drop_array', 'array' => array('modern' => 'Modern', 'dark' => 'Dark'))));

	foreach (array('dark' => 1, '../other' => 0) as $value => $count) {
		reset_state(array('sess_user_id' => 7, 'selected_theme' => 'modern'));
		$GLOBALS['settings_user'] = $settings;

		api_auth_update_user_setting('selected_theme', $value);

		expect($GLOBALS['queries'])->toHaveCount($count);
	}
});

test('the profile form saves an installed theme and skips one outside the themes directory', function () {
	foreach (array('dark' => array('selected_theme' => 'dark'), '../other' => array()) as $value => $stored) {
		reset_state(array('sess_user_id' => 7));
		$GLOBALS['settings_user'] = array('general' => array('selected_theme' => array('method' => 'drop_array', 'array' => array('modern' => 'Modern', 'dark' => 'Dark'))));
		$_REQUEST                 = array('selected_theme' => $value);

		save_user_settings();

		expect($GLOBALS['stored'])->toBe($stored);
	}
});

test('the installer accepts only an installed theme name', function () {
	reset_state(array('sess_user_id' => 7));

	$installer = new Installer();
	$installer->set('../other');

	expect($installer->theme)->toBe('')
		->and($installer->errors)->toHaveKey('Theme')
		->and($GLOBALS['stored'])->toBe(array());

	$installer->set('dark');

	expect($installer->theme)->toBe('dark')
		->and($GLOBALS['stored'])->toBe(array('selected_theme' => 'dark'))
		->and($_SESSION['selected_theme'])->toBe('dark');
});
