<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Regression tests for #8952. The textbox style helpers only fall back to the
 * field default when there is no stored value. A stored zero is a value, so it
 * must be drawn as '0' and not replaced by the default or a blank.
 *
 * The fields render in a child process: lib/html_form.php wants helpers that
 * read globals, and stubbing them in the Pest process would leak into every
 * other file in the suite.
 */

function _render_zero_value_box($function, $value, $default) {
	$stub = <<<'PHP'
<?php
function html_escape($string) {
	return htmlspecialchars((string) $string, ENT_QUOTES, 'UTF-8');
}

function __($text) {
	return $text;
}

function __esc($text) {
	return html_escape($text);
}

$_SESSION = array();

require $argv[1];

$value = json_decode($argv[3]);

$argv[2]('test_field', $value, $argv[4], 10, 10, 'text', 0);
PHP;

	$script = tempnam(sys_get_temp_dir(), 'cacti_zv_');
	file_put_contents($script, $stub);

	$cmd = escapeshellarg(PHP_BINARY) . ' ' .
		escapeshellarg($script) . ' ' .
		escapeshellarg(dirname(__DIR__, 4) . '/lib/html_form.php') . ' ' .
		escapeshellarg($function) . ' ' .
		escapeshellarg(json_encode($value)) . ' ' .
		escapeshellarg($default) . ' 2>&1';

	$output = array();
	$status = 0;
	exec($cmd, $output, $status);

	unlink($script);

	expect($status)->toBe(0, 'rendering the field must not error: ' . implode("\n", $output));

	preg_match("/<input type='text'[^>]*\sid='test_field'[^>]*\svalue='([^']*)'/", implode("\n", $output), $m);

	expect($m)->toHaveKey(1);

	return $m[1];
}

$boxes = array('form_text_box', 'form_filepath_box', 'form_dirpath_box', 'form_font_box');

test('a stored zero is drawn as zero and not replaced by the default', function ($function, $value) {
	expect(_render_zero_value_box($function, $value, ''))->toBe('0');
	expect(_render_zero_value_box($function, $value, '5'))->toBe('0');
})->with($boxes)->with(array('string zero' => '0', 'integer zero' => 0));

test('a blank or null value still falls back to the default', function ($function, $value) {
	expect(_render_zero_value_box($function, $value, '5'))->toBe('5');
})->with($boxes)->with(array('blank' => '', 'null' => null));