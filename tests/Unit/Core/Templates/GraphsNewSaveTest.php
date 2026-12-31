<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/*
 * The fixture runs the checked-in host_new_graphs_save() against a database of
 * one Graph Template, in its own process because the page functions and the
 * request-ending exit cannot share this one.
 */
function graphs_new_save_forms() : array {
	static $forms = null;

	return $forms ??= cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/GraphsNewSave.php', [], true);
}

$not_allowed = 'One or more values are not allowed by the Graph Template.  Check the values and try again.';

test('every field the form offers is applied to the graph it creates', function () : void {
	$form = graphs_new_save_forms();

	expect($form['accepted']['result'])->toBeTrue()
		->and($form['accepted']['status'])->toBe(200)
		->and($form['accepted']['messages'])->toBe([])
		->and($form['accepted']['saved'])->toBe([[5, 'cg', 7, ['cg' => [7 => [
			'graph_template'      => ['title' => 'Office'],
			'graph_template_item' => [4 => ['text_format' => 'Usage 2']],
			'data_template'       => [20 => ['name' => 'Source 2']],
			'data_template_item'  => [10 => ['rrd_maximum' => '100']],
			'custom_data'         => [20 => [40 => '42']],
		]]]]]);
});

test('fields of a data query graph are kept apart from those of a template graph', function () : void {
	expect(graphs_new_save_forms()['query']['saved'])->toBe([[5, 'cg', 7, ['sg' => [3 => [7 => [
		'graph_template' => ['title' => 'Port'],
		'data_template'  => [20 => ['name' => 'Port source']],
	]]]]]]);
});

test('a form that holds nothing for the template still creates its graph', function () : void {
	$form = graphs_new_save_forms()['other fields'];

	expect($form['result'])->toBeTrue()
		->and($form['saved'])->toBe([[5, 'cg', 7, []]]);
});

test('an input the template has but that holds no graph items is skipped, and the graph is created', function () : void {
	$form = graphs_new_save_forms()['empty input'];

	expect($form['result'])->toBeTrue()
		->and($form['status'])->toBe(200)
		->and($form['messages'])->toBe([])
		->and($form['saved'])->toBe([[5, 'cg', 7, ['cg' => [7 => ['graph_template' => ['title' => 'Office']]]]]]);
});

test('a value the template field does not allow creates nothing and tells the user', function (string $scenario) use ($not_allowed) : void {
	$form = graphs_new_save_forms()[$scenario];

	expect($form['result'])->toBeFalse()
		->and($form['saved'])->toBe([])
		->and($form['messages'])->toBe([$not_allowed])
		->and($form['fields'])->toBe(['graph_template_id']);
})->with(['a value its field rejects' => 'refused width', 'a field the template locks' => 'locked template']);

test('a custom data value that fails its input field creates nothing and marks that field', function (string $scenario) : void {
	$form = graphs_new_save_forms()[$scenario];

	expect($form['result'])->toBeFalse()
		->and($form['saved'])->toBe([])
		->and($form['fields'])->toBe(['c_0_7_20_40']);
})->with(['not matching the expression' => 'invalid custom', 'blank where blanks are refused' => 'blank custom']);

test('a form that does not match what the page draws is answered with 400 and creates nothing', function (string $scenario) : void {
	$form = graphs_new_save_forms()[$scenario];

	expect($form['result'])->toBeFalse()
		->and($form['status'])->toBe(400)
		->and($form['saved'])->toBe([])
		->and($form['messages'])->toBe([]);
})->with([
	'a list as a value'                   => 'array value',
	'an input the template does not have' => 'unknown input',
	'an input for another column'         => 'wrong input',
	'an empty input for another column'   => 'empty, column',
	'an empty input of another template'  => 'empty, template',
	'a custom field that does not exist'  => 'unknown custom',
	'text after the field name'           => 'trailing text',
	'a field name that is not drawn'      => 'unknown prefix',
]);

test('a refused form that has a saved copy is sent back for correction, with nothing created', function () use ($not_allowed) : void {
	$resent = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/GraphsNewSave.php', ['resend'], true);

	expect($resent['saved'])->toBe([])
		->and($resent['messages'])->toBe([$not_allowed])
		->and($resent['fields'])->toBe(['graph_template_id'])
		->and($resent['output'])->toContain('var formData={"form":1};')
		->and($resent['output'])->toContain("loadPageUsingPost('graphs_new.php', formData)")
		->and($resent['form'])->toBeNull();
});

test('the page redirects to the device after the graphs are created', function () : void {
	expect(graphs_new_save_forms()['page saved'])->toBe([
		'status'  => 200,
		'saved'   => 1,
		'headers' => ['Location: graphs_new.php?host_id=5'],
		'output'  => '',
	]);
});

test('the page does not redirect, and creates nothing, when a field is refused', function () : void {
	expect(graphs_new_save_forms()['page refused'])->toBe([
		'status'  => 400,
		'saved'   => 0,
		'headers' => [],
		'output'  => '',
	]);
});
