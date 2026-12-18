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
 * A color template item is edited and confirmed for removal only under the
 * color template it belongs to, as its save and its removal already require.
 * The probe runs the unchanged page code.
 */

namespace ColorTemplateItemOwnerTest;

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function run(string $function, array $request) {
	return \cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/ColorPagesProbe.php', array(json_encode(array(
		'slice'   => array(array('color_templates_items.php', $function)),
		'call'    => $function,
		'request' => $request,
		'db'      => array(
			'colors'               => array(array('id' => 1, 'name' => 'Blue', 'hex' => '0000FF')),
			'color_templates'      => array(array('color_template_id' => 1, 'name' => 'Blues'), array('color_template_id' => 2, 'name' => 'Reds')),
			'color_template_items' => array(array('color_template_item_id' => 1, 'color_template_id' => 1, 'color_id' => 1, 'sequence' => 1)),
		),
	))));
}

test('an item is not edited under another color template', function () {
	$result = run('aggregate_color_item_edit', array('color_template_id' => '2', 'color_template_item_id' => '1'));

	expect($result['location'])->toBe('Location: color_templates.php')
		->and(array_column($result['raised'], 'id'))->toBe(array('color_item_not_found'))
		->and($result['output'])->toBe('');
});

test('an item is edited under its own color template', function () {
	$result = run('aggregate_color_item_edit', array('color_template_id' => '1', 'color_template_item_id' => '1'));

	expect($result['location'])->toBeNull()
		->and($result['output'])->toContain('Blues');
});

test('the removal of an item is not confirmed under another color template', function () {
	$result = run('aggregate_color_item_remove_confirm', array('id' => '2', 'color_id' => '1'));

	expect($result['location'])->toBe('Location: color_templates.php')
		->and(array_column($result['raised'], 'id'))->toBe(array('color_item_not_found'))
		->and($result['output'])->not->toContain('Reds');
});

test('the removal of an item is confirmed under its own color template', function () {
	$result = run('aggregate_color_item_remove_confirm', array('id' => '1', 'color_id' => '1'));

	expect($result['location'])->toBeNull()
		->and($result['output'])->toContain('Blues')
		->and($result['output'])->toContain('0000FF');
});
