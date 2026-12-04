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
 * class, option values, hidden action fields and the cancel target they
 * write, so a caller-supplied string stays text in its HTML or JavaScript
 * context. form_callback() and form_continue_confirmation() need the database
 * and the page shell, so tests/fixtures/Core/FormHelperEscaping.php checks
 * them, and the other helpers again, with those replaced.
 */

namespace CactiFormHelperEscapingTest;

function render(callable $draw) : string {
	ob_start();
	$draw();

	return (string) ob_get_clean();
}

const MARKUP = "x'><b id=injected>";

test('form_dropdown and form_dropicon write the none entry as text', function () {
	$html = render(fn () => \form_dropdown('f', [], '', '', '', MARKUP, ''));
	expect($html)->not->toContain('<b id=injected>')->and($html)->toContain('&lt;b id=injected&gt;');

	$html = render(fn () => \form_dropicon('f', [], '', '', '', MARKUP, ''));
	expect($html)->not->toContain('<b id=injected>')->and($html)->toContain('&lt;b id=injected&gt;');
});

test('a translated none entry that is already encoded is not encoded twice', function () {
	$html = render(fn () => \form_dropdown('f', [], '', '', '', 'Tom &amp; Jerry', ''));

	expect($html)->toContain('>Tom &amp; Jerry</option>');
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

test('the form helper escaping fixture passes every check', function () {
	$pipes   = [];
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/fixtures/Core/FormHelperEscaping.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	expect(is_resource($process))->toBeTrue();
	$output = stream_get_contents($pipes[1]);
	$errors = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	expect(proc_close($process))->toBe(0, $output . $errors)->and($errors)->toBe('');
	expect(json_decode($output, true, 512, JSON_THROW_ON_ERROR)['passed'])->toBe(6);
});
