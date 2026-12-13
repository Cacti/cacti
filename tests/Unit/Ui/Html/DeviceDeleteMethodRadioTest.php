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
 * The Delete action on Management > Devices asks whether to keep or delete
 * the device's Graphs and Data Sources.  api_device_remove_multi() keeps them
 * for delete_type 1 and deletes them for delete_type 2, so each radio button
 * must post its own value.  When both posted 2, choosing "Leave" deleted them.
 *
 * The delete_type field is extracted from host.php and evaluated with the
 * translation call replaced, so the test reads the production definition.
 */

function _device_delete_type_field() : array {
	$src   = file_get_contents(dirname(__DIR__, 4) . '/host.php');
	$start = strpos($src, "'delete_type' => [");

	if ($start === false) {
		throw new RuntimeException('could not locate the delete_type field in host.php');
	}

	$open  = strpos($src, '[', $start);
	$depth = 0;

	for ($i = $open; $i < strlen($src); $i++) {
		if ($src[$i] === '[') {
			$depth++;
		} elseif ($src[$i] === ']' && --$depth === 0) {
			break;
		}
	}

	$block = substr($src, $open, $i - $open + 1);

	return eval('return ' . str_replace('__(', 'sprintf(', $block) . ';');
}

test('the Delete Method radio buttons post different values', function () {
	$values = array_column(_device_delete_type_field()['items'], 'radio_value');

	expect($values)->toHaveCount(2)
		->and(array_unique(array_map('intval', $values)))->toHaveCount(2);
});

test('Leave posts delete_type 1 and Delete posts delete_type 2', function () {
	$values = [];

	foreach (_device_delete_type_field()['items'] as $item) {
		$key          = str_starts_with($item['radio_caption'], 'Leave') ? 'leave' : 'delete';
		$values[$key] = (int) $item['radio_value'];
	}

	expect($values)->toBe(['leave' => 1, 'delete' => 2]);
});
