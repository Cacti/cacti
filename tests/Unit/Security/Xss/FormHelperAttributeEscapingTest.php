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
 * The form helpers in lib/html_form.php encode the 'none' entry, the CSS
 * class, option values and field names they write, so a caller-supplied
 * string stays text in its HTML context. form_callback() needs the database,
 * so it is loaded into this namespace with those calls replaced.
 */

namespace {
	// The helpers translate their labels; the catalog is not loaded in unit tests.
	if (!function_exists('__')) {
		function __(string $text, ...$args) : string {
			return $text;
		}
	}
}

namespace CactiFormHelperEscapingTest {
	require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

	function render(callable $draw) : string {
		ob_start();
		$draw();

		return (string) ob_get_clean();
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

	require_once dirname(__DIR__, 4) . '/lib/html_form.php';

	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/html_form.php', 'form_callback', __NAMESPACE__);

	const MARKUP = "x'><b id=injected>";

	test('form_dropdown writes the none entry as text', function () {
		$html = render(fn () => \form_dropdown('f', [], '', '', '', MARKUP, ''));

		expect($html)->not->toContain('<b id=injected>')->and($html)->toContain('&lt;b id=injected&gt;');
	});

	test('a translated none entry that is already encoded is not encoded twice', function () {
		$html = render(fn () => \form_dropdown('f', [], '', '', '', 'Tom &amp; Jerry', ''));

		expect($html)->toContain('>Tom &amp; Jerry</option>');
	});

	test('form_callback writes the none entry and class of its select as text', function () {
		$html = render(fn () => form_callback('f', 'SELECT 1', 'name', 'id', 'cb', '', '', MARKUP, '', MARKUP));

		expect($html)->not->toContain('<b id=injected>')
			->and($html)->toContain("class='x&apos;&gt;&lt;b id=injected&gt;'")
			->and($html)->toContain('>x&apos;&gt;&lt;b id=injected&gt;</option>');
	});

	test('form_file writes its name and accept list as attribute values', function () {
		$html = render(fn () => \form_file("f'x", 30, MARKUP));

		expect($html)->toContain("accept='x&apos;&gt;&lt;b id=injected&gt;'")
			->and($html)->toContain("for='f&apos;x'")
			->and($html)->toContain("id='f&apos;x' name='f&apos;x'")
			->and($html)->not->toContain('<b id=injected>');
	});

	test('form_multi_dropdown encodes its class, name and option values', function () {
		$html = render(fn () => \form_multi_dropdown("f'x", [MARKUP => 'One', 2 => 'Two'], [], 'id', 'multiselect ' . MARKUP));

		expect($html)->not->toContain('<b id=injected>')
			->and($html)->toContain("id='f&apos;x' name='f&apos;x[]'")
			->and($html)->toContain("<option value='x&apos;&gt;&lt;b id=injected&gt;'>One</option>");
	});

	test('a template_drop_array field writes its display value as text', function () {
		$field = ['method' => 'template_drop_array', 'array' => [1 => MARKUP], 'value' => 1];

		$html = render(function () use ($field) {
			\draw_edit_control('f', $field);
		});

		expect($html)->toContain('<em>x&apos;&gt;&lt;b id=injected&gt;</em>')->and($html)->not->toContain('<b id=injected>');
	});
}
