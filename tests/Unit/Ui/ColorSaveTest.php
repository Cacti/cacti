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
 * The colors table has a unique key on hex and sql_save() is an insert that
 * updates on a duplicate key, so saving a hex that another color has would
 * rename that color. The save is refused instead, and the properties of an
 * existing color, such as read_only, come from the stored row, not the form.
 * The unchanged color.php form_save() runs against an in-memory colors table.
 */

namespace ColorSaveTest;

require_once dirname(__DIR__, 2) . '/Helpers/SecurityTestHelpers.php';

const MESSAGE_LEVEL_ERROR = 3;

function get_filter_request_var($name, $filter = null) {
	return $GLOBALS['request'][$name] ?? '';
}

function get_nfilter_request_var($name) {
	return $GLOBALS['request'][$name] ?? '';
}

function isset_request_var($name) {
	return isset($GLOBALS['request'][$name]);
}

function form_input_validate($value, $name, $regexp, $allow_nulls, $custom_message) {
	if (!preg_match('/' . $regexp . '/', (string) $value)) {
		$GLOBALS['errors'][] = $name;
	}

	return $value;
}

function is_error_message() {
	return count($GLOBALS['errors']) > 0;
}

function raise_message($id, $message = '', $level = 0) {
	$GLOBALS['raised'][$id] = $message;
	if ($level == MESSAGE_LEVEL_ERROR) {
		$GLOBALS['errors'][] = $id;
	}
}

function __($text, $arg = '') {
	return str_replace('%s', $arg, $text);
}

function header($line) {
	$GLOBALS['location'] = $line;
}

function db_fetch_cell_prepared($sql, $params = array()) {
	$colors = $GLOBALS['colors'];

	if (str_contains($sql, 'SELECT read_only')) {
		return $colors[$params[0]]['read_only'] ?? false;
	}

	foreach ($colors as $id => $color) {
		if ($color['hex'] === $params[0] && $id != $params[1]) {
			return $id;
		}
	}

	return false;
}

/* the same upsert as the real sql_save(): a duplicate hex updates that row */
function sql_save($save, $table) {
	$GLOBALS['saved'][] = $save;

	foreach ($GLOBALS['colors'] as $id => $color) {
		if ($color['hex'] === $save['hex']) {
			$GLOBALS['colors'][$id]['name'] = $save['name'];

			return $id;
		}
	}

	$id = max(array_keys($GLOBALS['colors'])) + 1;

	$GLOBALS['colors'][$id] = $save + array('read_only' => '');

	return $id;
}

/* the unchanged function, except that its closing exit becomes an exception the test catches */
$source = \cacti_test_extract_php_function(dirname(__DIR__, 3) . '/color.php', 'form_save');
if (!str_contains($source, "\n\texit;\n}")) {
	throw new \RuntimeException('form_save() no longer ends with exit');
}

$temporary = tempnam(sys_get_temp_dir(), 'color-save-');
file_put_contents($temporary, "<?php namespace " . __NAMESPACE__ . ";\n" . str_replace("\n\texit;\n}", "\n\tthrow new \\RuntimeException('exit');\n}", $source));
require $temporary;
unlink($temporary);

function save(array $request) {
	$GLOBALS['request'] = $request + array('save_component_color' => '1');
	$GLOBALS['errors']  = array();
	$GLOBALS['raised']  = array();
	$GLOBALS['saved']   = array();
	$GLOBALS['colors']  = array(
		1 => array('name' => 'Black', 'hex' => '000000', 'read_only' => 'on'),
		2 => array('name' => 'Ink', 'hex' => '101010', 'read_only' => ''),
	);
	$GLOBALS['location'] = '';
	$_SESSION            = array();

	try {
		form_save();
	} catch (\RuntimeException $e) {
		expect($e->getMessage())->toBe('exit');
	}
}

test('a new color with the hex of another color is refused', function () {
	save(array('id' => '0', 'name' => 'Night', 'hex' => '000000'));

	expect($GLOBALS['saved'])->toBe(array())
		->and($GLOBALS['colors'][1]['name'])->toBe('Black')
		->and($GLOBALS['raised']['color_hex_exists'])->toBe('Another Color already has the Hex value 000000.')
		->and($_SESSION['sess_error_fields'])->toBe(array('hex' => 'hex'))
		->and($GLOBALS['location'])->toBe('Location: color.php?header=false&action=edit&id=0');
});

test('an edited color cannot take the hex of another color', function () {
	save(array('id' => '2', 'name' => 'Ink', 'hex' => '000000'));

	expect($GLOBALS['saved'])->toBe(array())
		->and($GLOBALS['colors'][2]['hex'])->toBe('101010')
		->and($GLOBALS['raised'])->toHaveKey('color_hex_exists');
});

test('an edited color keeps its own hex and a new hex is saved', function () {
	save(array('id' => '2', 'name' => 'Ink Blue', 'hex' => '101010'));

	expect($GLOBALS['colors'][2]['name'])->toBe('Ink Blue')
		->and($GLOBALS['raised'])->not->toHaveKey('color_hex_exists');

	save(array('id' => '0', 'name' => 'Night', 'hex' => '222222'));

	expect($GLOBALS['colors'][3]['hex'])->toBe('222222')
		->and($GLOBALS['location'])->toBe('Location: color.php?header=false');
});

test('a stored named color is not changed by a form that omits read_only', function () {
	save(array('id' => '1', 'name' => 'Renamed', 'hex' => '000001'));

	expect($GLOBALS['saved'])->toBe(array())
		->and($GLOBALS['colors'][1])->toBe(array('name' => 'Black', 'hex' => '000000', 'read_only' => 'on'));
});

test('a form that claims read_only does not make a stored color read only', function () {
	save(array('id' => '2', 'name' => 'Ink Blue', 'hex' => '101011', 'read_only' => 'on'));

	expect($GLOBALS['saved'])->toHaveCount(1)
		->and($GLOBALS['saved'][0])->not->toHaveKey('read_only');
});
