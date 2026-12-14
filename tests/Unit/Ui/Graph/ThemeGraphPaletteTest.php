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

/*
 * Integration tests for theme graph palettes (include/themes/<theme>/rrdtheme.php)
 * and modified theme stylesheets. Exercises the real rrdtheme.php files in
 * function scope and through lib/rrd.php's rrdtool_function_theme_font_options().
 */

require_once dirname(__DIR__, 4) . '/lib/rrd.php';

/**
 * Include a theme's rrdtheme.php in function scope, matching lib/rrd.php.
 *
 * @param string $theme
 *
 * @return array
 */
function theme_graph_palette_load(string $theme): array {
	$rrdcolors       = null;
	$rrdcolors_light = null;
	$rrdcolors_dark  = null;
	$rrdborder       = null;
	$rrdfonts        = null;

	include dirname(__DIR__, 4) . '/include/themes/' . $theme . '/rrdtheme.php';

	return [
		'rrdcolors'       => $rrdcolors,
		'rrdcolors_light' => $rrdcolors_light,
		'rrdcolors_dark'  => $rrdcolors_dark,
		'rrdborder'       => $rrdborder,
		'rrdfonts'        => $rrdfonts,
	];
}

/**
 * Compute WCAG 2.x relative luminance for a 6-digit RGB hex color.
 *
 * @param string $hex
 *
 * @return float
 */
function theme_graph_palette_luminance(string $hex): float {
	$channels = array_map(static function (string $pair): float {
		$value = hexdec($pair) / 255;

		return $value <= 0.03928 ? $value / 12.92 : pow(($value + 0.055) / 1.055, 2.4);
	}, str_split(substr($hex, 0, 6), 2));

	return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
}

/**
 * Compute WCAG 2.x contrast ratio between two 6-digit RGB hex colors.
 *
 * @param string $a
 * @param string $b
 *
 * @return float
 */
function theme_graph_palette_contrast(string $a, string $b): float {
	$la = theme_graph_palette_luminance($a);
	$lb = theme_graph_palette_luminance($b);

	return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
}

/**
 * Run lib/rrd.php's real rrdtool_function_theme_font_options() for a theme
 * and optional CactiColorMode cookie, restoring global state afterward.
 *
 * @param string      $theme
 * @param string|null $color_mode
 *
 * @return string
 */
function theme_graph_palette_rrd_options(string $theme, ?string $color_mode = null): string {
	$saved_config = isset($GLOBALS['config']) ? $GLOBALS['config'] : null;
	$saved_cookie = $_COOKIE;

	try {
		if (!isset($GLOBALS['config']) || !is_array($GLOBALS['config'])) {
			$GLOBALS['config'] = [];
		}

		$GLOBALS['config']['is_web']          = false;
		$GLOBALS['config']['base_path']       = dirname(__DIR__, 4);
		$GLOBALS['config']['cacti_server_os'] = 'unix';

		if (!isset($GLOBALS['config']['config_options_array']) || !is_array($GLOBALS['config']['config_options_array'])) {
			$GLOBALS['config']['config_options_array'] = [];
		}

		$GLOBALS['config']['config_options_array']['selected_theme']  = 'modern';
		$GLOBALS['config']['config_options_array']['rrdtool_version'] = '1.8.0';
		$GLOBALS['config']['config_options_array']['font_method']     = 1;

		if ($color_mode === null) {
			unset($_COOKIE['CactiColorMode']);
		} else {
			$_COOKIE['CactiColorMode'] = $color_mode;
		}

		$graph_data_array = ['graph_theme' => $theme];

		return rrdtool_function_theme_font_options($graph_data_array);
	} finally {
		if ($saved_config === null) {
			unset($GLOBALS['config']);
		} else {
			$GLOBALS['config'] = $saved_config;
		}
		$_COOKIE = $saved_cookie;
	}
}

$theme_rrd_files = glob(dirname(__DIR__, 4) . '/include/themes/*/rrdtheme.php');
$theme_rrd_names = [];

if (is_array($theme_rrd_files)) {
	foreach ($theme_rrd_files as $theme_rrd_file) {
		$theme_rrd_names[] = basename(dirname($theme_rrd_file));
	}
	sort($theme_rrd_names);
}

dataset('rrd_theme_palettes', $theme_rrd_names);

test('all shipped theme rrdtheme.php files define readable opaque default graph palettes', function (string $theme): void {
	$loaded = theme_graph_palette_load($theme);

	if ($theme === 'classic') {
		expect($loaded['rrdcolors'])->toBeNull()
			->and($loaded['rrdborder'])->toBe(1);

		return;
	}

	$colors = $loaded['rrdcolors'];

	expect($colors)->toBeArray()
		->and($colors)->toHaveKeys(['back', 'canvas', 'font']);

	foreach (['back', 'canvas', 'font'] as $key) {
		expect($colors[$key])->toMatch('/^[0-9a-fA-F]{6}$/');
	}

	expect(theme_graph_palette_contrast($colors['font'], $colors['back']))->toBeGreaterThanOrEqual(4.5)
		->and(theme_graph_palette_contrast($colors['font'], $colors['canvas']))->toBeGreaterThanOrEqual(4.5);
})->with('rrd_theme_palettes');

test('midwinter rrdtheme.php defaults to the readable light palette and switches cleanly via lib/rrd.php', function (): void {
	$loaded = theme_graph_palette_load('midwinter');

	expect($loaded['rrdcolors'])->toBe($loaded['rrdcolors_light'])
		->and($loaded['rrdcolors_dark'])->toBeArray();

	foreach (['rrdcolors_light', 'rrdcolors_dark'] as $variant) {
		$palette = $loaded[$variant];

		expect(theme_graph_palette_contrast($palette['font'], $palette['back']))->toBeGreaterThanOrEqual(7.0)
			->and(theme_graph_palette_contrast($palette['font'], $palette['canvas']))->toBeGreaterThanOrEqual(7.0);
	}

	$default_opts = theme_graph_palette_rrd_options('midwinter', null);
	expect($default_opts)->toContain('--color BACK#F5F7F9')
		->and($default_opts)->toContain('--color CANVAS#F5F7F9')
		->and($default_opts)->toContain('--color FONT#000000')
		->and($default_opts)->not->toContain('--color FONT#C7D0D9');

	$dark_opts = theme_graph_palette_rrd_options('midwinter', 'dark');
	expect($dark_opts)->toContain('--color BACK#242639')
		->and($dark_opts)->toContain('--color CANVAS#242639')
		->and($dark_opts)->toContain('--color FONT#C7D0D9');

	$light_opts = theme_graph_palette_rrd_options('midwinter', 'light');
	expect($light_opts)->toContain('--color BACK#F5F7F9')
		->and($light_opts)->toContain('--color FONT#000000');
});

test('sunrise rrdtheme.php emits an opaque background and readable font via lib/rrd.php', function (): void {
	$loaded = theme_graph_palette_load('sunrise');
	$colors = $loaded['rrdcolors'];

	expect($colors['back'])->toBe('04335b')
		->and(strlen($colors['back']))->toBe(6)
		->and(theme_graph_palette_contrast($colors['font'], $colors['back']))->toBeGreaterThanOrEqual(4.5)
		->and(theme_graph_palette_contrast($colors['font'], $colors['canvas']))->toBeGreaterThanOrEqual(4.5);

	$opts = theme_graph_palette_rrd_options('sunrise', null);
	expect($opts)->toContain('--color BACK#04335B')
		->and($opts)->not->toContain('--color BACK#04335B00')
		->and($opts)->toContain('--color CANVAS#060606')
		->and($opts)->toContain('--color FONT#C3C3C3');
});

test('modified theme stylesheets have valid syntax and synchronized midwinter @import hashes', function (): void {
	$themes_root = dirname(__DIR__, 4) . '/include/themes';
	$modified    = [
		'classic/pace.css',
		'dark/main.css',
		'midwinter/css/media/core.css',
		'midwinter/css/media/print.css',
		'midwinter/css/pre/keyframes.css',
		'midwinter/jquery.zoom.css',
		'midwinter/main.css',
		'paper-plane/main.css',
		'paper-plane/pace.css',
		'paw/pace.css',
		'sunrise/main.css',
	];

	foreach ($modified as $rel) {
		$path = $themes_root . '/' . $rel;
		expect(is_file($path))->toBeTrue();

		$raw = file_get_contents($path);
		expect($raw)->not->toBeFalse();

		$stripped = preg_replace('/\/\*[\s\S]*?\*\//', '', $raw);
		expect($stripped)->not->toBeNull()
			->and(strpos($stripped, '*/'))->toBeFalse()
			->and(preg_match('/;\s*!important\b/', $stripped))->toBe(0)
			->and(preg_match('/:\s*#white\b/i', $stripped))->toBe(0);
	}

	foreach (['classic/pace.css', 'paper-plane/pace.css', 'paw/pace.css'] as $pace_file) {
		$css = file_get_contents($themes_root . '/' . $pace_file);
		expect($css)->toMatch('/box-shadow:\s*[^;\n]+;\s*\n\s*opacity:\s*1\.0;/');
	}

	$zoom_css = file_get_contents($themes_root . '/midwinter/jquery.zoom.css');
	expect($zoom_css)->toMatch('/padding:\s*6px;\s*\n\s*border:\s*1px solid var\(--border-color\);/');

	$midwinter_main = file_get_contents($themes_root . '/midwinter/main.css');
	$matches        = [];
	$count          = preg_match_all('/@import\s+url\(\s*[\'"]?([^\'")?]+)\?([0-9a-f]+)[\'"]?\s*\)/', $midwinter_main, $matches, PREG_SET_ORDER);

	expect($count)->toBeGreaterThanOrEqual(15);

	foreach ($matches as $match) {
		$target = $themes_root . '/midwinter/' . $match[1];
		expect(is_file($target))->toBeTrue()
			->and(md5_file($target))->toBe($match[2]);
	}
});
