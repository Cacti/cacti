<?php
declare(strict_types = 1);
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
 * Form fields must belong to the form the page submits. A select printed with
 * form="" belongs to no form (#9215, #9238), and a filter <form> drawn inside
 * an editor form closes it early, leaving the editor fields outside every
 * form (#9234).
 */

require_once dirname(__DIR__, 3) . '/Helpers/CactiStubs.php';
require_once CACTI_PATH_INCLUDE . '/global.php';

function form_target_output(callable $draw) : string {
	ob_start();
	$draw();

	return (string) ob_get_clean();
}

function form_target_filter(string $format) : CactiTableFilter {
	$filter                 = (new ReflectionClass(CactiTableFilter::class))->newInstanceWithoutConstructor();
	$filter->form_action    = 'graphs.php?action=graph_edit&id=1';
	$filter->form_id        = 'graphs';
	$filter->session_var    = 'sess_form_target';
	$filter->filter_format  = $format;
	$filter->render_layouts = $format === 'modern';
	$filter->set_filter_array([
		'rows' => [[
			'host_id' => [
				'method'        => 'drop_array',
				'friendly_name' => 'Device',
				'filter'        => FILTER_VALIDATE_INT,
				'array'         => [0 => 'None', 3 => 'Router'],
				'value'         => '3',
			],
			'local_graph_id' => [
				'method' => 'hidden',
				'filter' => FILTER_VALIDATE_INT,
				'value'  => '1',
			],
		]],
	]);

	return $filter;
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('form_id', 'form_open');
});

beforeEach(function () {
	$GLOBALS['form_id']   = null;
	$GLOBALS['form_open'] = false;
	$_SESSION             = [];
	$_REQUEST             = [];
	$_GET                 = [];
});

test('a dropdown drawn before form_start() names no form (#9215, #9238)', function () {
	$html = form_target_output(fn () => form_dropdown('site_id', [], '', '', '2', '', '0'));

	expect($html)->toStartWith("<select id='site_id' name='site_id'")
		->and($html)->not->toContain('form=');
});

test('a dropdown writes its class and change handler as attribute values', function () {
	$html = form_target_output(fn () => form_dropdown('site_id', [], '', '', '2', '', '0', "x'><b>", "setSite('a')"));

	expect($html)->toContain("class='x&apos;&gt;&lt;b&gt;'")
		->and($html)->toContain("onChange='setSite(&apos;a&apos;)'")
		->and($html)->not->toContain('<b>');
});

test('a dropdown inside a started form still names that form', function () {
	$html = form_target_output(function () {
		form_start('host.php', 'action_confirm');
		form_dropdown('site_id', [], '', '', '2', '', '0');
		form_end(false);
	});

	expect($html)->toContain(' form="action_confirm">');
});

test('a dropdown drawn after form_end() names no form', function () {
	$html = form_target_output(function () {
		form_start('host.php', 'chk');
		form_end(false);
		form_dropdown('site_id', [], '', '', '2', '', '0');
	});

	// form_end() leaves $form_id set, so it cannot tell whether a form is open.
	expect(substr($html, strpos($html, '<select')))->not->toContain('form=');
});

test('a filter drawn inside an editor form adds no form of its own (#9234)', function (string $format) {
	$filter = form_target_filter($format);

	$html = form_target_output(function () use ($filter) {
		form_start('graphs.php', 'graph_edit');
		$filter->render();
		print "<input type='text' name='title'>";
		form_end(false);
	});

	expect(substr_count($html, '<form'))->toBe(1)
		->and(substr_count($html, '</form>'))->toBe(1)
		->and($html)->toContain("id='graph_edit'")
		// The editor fields from the filter and after it are all inside the one form.
		->and($html)->toContainInOrder('<form', "name='host_id'", "name='title'", '</form>')
		->and($html)->toContainInOrder('<form', "name='local_graph_id'", "name='title'", '</form>')
		// Saving the editor must not be turned into a filter reload.
		->and($html)->not->toContain("$('#graphs').submit(")
		// Saved layouts would move the fields into a dialog outside the form.
		->and($html)->not->toContain('layout_name');
})->with(['legacy', 'modern']);

test('a filter drawn after the page form is closed keeps its own form', function () {
	$filter = form_target_filter('legacy');

	$html = form_target_output(function () use ($filter) {
		form_start('graphs.php', 'chk');
		form_end(false);
		$filter->render();
	});

	expect(substr_count($html, '<form'))->toBe(2)
		->and($html)->toContain("<form id='graphs'")
		->and($html)->toContain("$('#graphs').submit(");
});

afterEach(function () : void {
	$this->restoreGlobals();
});
