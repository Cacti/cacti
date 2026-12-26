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

require_once CACTI_PATH_LIBRARY . '/CactiForm.php';

function cacti_form_test_fields() : array {
	return [
		'name' => [
			'method'        => 'textbox',
			'friendly_name' => 'Name',
			'value'         => '|arg1:name|',
		],
	];
}

test('CactiForm builds the legacy renderer contract immutably', function () {
	$form = (new CactiForm(cacti_form_test_fields()))
		->withoutFormTag()
		->postTo('sites.php')
		->named('site')
		->multipart();

	expect($form->definition())->toBe([
		'config' => [
			'no_form_tag' => true,
			'post_to'     => 'sites.php',
			'form_name'   => 'site',
			'enctype'     => 'multipart/form-data',
		],
		'fields' => cacti_form_test_fields(),
	]);
});

test('CactiForm hydrates values through an injected Cacti adapter', function () {
	$hydrator = function (array $fields, array $values) : array {
		$fields['name']['value'] = $values['name'];

		return $fields;
	};

	$original = new CactiForm(cacti_form_test_fields(), hydrator: $hydrator);
	$hydrated = $original->withValues(['name' => 'Datacenter']);

	expect($original->definition()['fields']['name']['value'])->toBe('|arg1:name|')
		->and($hydrated->definition()['fields']['name']['value'])->toBe('Datacenter');
});

test('CactiForm delegates rendering through its Cacti contract', function () {
	$rendered = null;
	$form     = new CactiForm(cacti_form_test_fields(), function (array $definition) use (&$rendered) : void {
		$rendered = $definition;
	});

	$form->withoutFormTag()->render();

	expect($rendered)->toBe([
		'config' => ['no_form_tag' => true],
		'fields' => cacti_form_test_fields(),
	]);
});

test('CactiForm rejects malformed definitions and empty identifiers', function () {
	expect(fn () => new CactiForm(['name' => []]))
		->toThrow(InvalidArgumentException::class, "field 'name' must define a method")
		->and(fn () => new CactiForm([0 => ['method' => 'textbox']]))
		->toThrow(InvalidArgumentException::class, 'non-empty string names')
		->and(fn () => (new CactiForm(cacti_form_test_fields()))->postTo(''))
		->toThrow(InvalidArgumentException::class, 'action cannot be empty')
		->and(fn () => (new CactiForm(cacti_form_test_fields()))->named(''))
		->toThrow(InvalidArgumentException::class, 'name cannot be empty');
});

test('submissions include only active, explicitly validated fields, keeping zero distinct from blank', function () {
	$form = new CactiForm([
		'enabled' => ['method' => 'checkbox', 'validate' => ['when' => ['mode' => ['1', '2']]]],
		'mode'    => ['method' => 'drop_array', 'array' => ['Off', 'One', 'Two'], 'validate' => ['type' => 'integer', 'min' => 0, 'max' => 2, 'required' => true]],
		'legacy'  => ['method' => 'textbox'],
	]);

	expect($form->submit(['mode' => '0', 'enabled' => 'on', 'legacy' => 'ignored', 'id' => 3]))
		->toEqual(new CactiFormResult(null, [], ['mode' => '0']))
		->and($form->submit(['mode' => 1])->values)->toBe(['enabled' => '', 'mode' => '1'])
		->and($form->submit(['mode' => '2', 'enabled' => 'on'])->values['enabled'])->toBe('on')
		->and($form->submit(['mode' => '1', 'enabled' => 'yes'])->messages)->toHaveKey('enabled')
		->and($form->submit(['mode' => ['2']])->values)->toBe([]);
});

test('typed fields return localized errors while retaining valid values', function () {
	$form = new CactiForm([
		'latitude' => ['method' => 'textbox', 'validate' => ['type' => 'number', 'scale' => 10, 'min' => -90, 'max' => 90]],
		'zoom'     => ['method' => 'textbox', 'validate' => ['type' => 'integer', 'min' => 0, 'max' => 23]],
		'name'     => ['method' => 'textbox', 'max_length' => 2, 'validate' => ['required' => true]],
	]);

	expect($form->submit(['latitude' => '-90', 'zoom' => '23', 'name' => 'éé'])->messages)->toBe([])
		->and($form->submit(['latitude' => '90.00', 'zoom' => 0, 'name' => '0'])->messages)->toBe([])
		->and($form->submit(['latitude' => '1.1', 'zoom' => null, 'name' => ' ']))->toEqual(new CactiFormResult(
			'invalid_request',
			['name' => __('This field is required.')],
			['latitude' => '1.1', 'zoom' => '']
		))
		->and($form->submit(['latitude' => '-90.01', 'zoom' => '24', 'name' => 'ééé'])->messages)->toBe([
			'latitude' => __('Enter a value of at least %s.', -90),
			'zoom'     => __('Enter a value of at most %s.', 23),
			'name'     => __('Enter at most %d characters.', 2),
		])
		->and($form->submit(['latitude' => '1e2', 'zoom' => '2.0', 'name' => false])->messages)->toBe([
			'latitude' => __('Enter a decimal number.'),
			'zoom'     => __('Enter a whole number.'),
			'name'     => __('Enter a valid value.'),
		])
		->and($form->submit(['latitude' => '90.00000000000000000001'])->messages['latitude'])->toBe(__('Enter at most %d decimal places.', 10))
		->and($form->submit(['latitude' => '-89.1234567890'])->values['latitude'])->toBe('-89.1234567890')
		->and($form->submit(['latitude' => str_repeat('9', 1000)])->messages)->toHaveKeys(['latitude', 'name']);
});

test('multiple conditions are conjunctive and the selector must be an offered value', function () {
	$form = new CactiForm([
		'reader'  => ['method' => 'textbox', 'validate' => ['required' => true, 'when' => ['mode' => ['3'], 'enabled' => ['on']]]],
		'mode'    => ['method' => 'drop_array', 'array' => [0 => 'None', 3 => 'v3'], 'validate' => ['required' => true]],
		'enabled' => ['method' => 'checkbox', 'validate' => []],
	]);

	expect($form->submit(['mode' => '3', 'reader' => ['ignored']]))->toEqual(new CactiFormResult(null, [], ['mode' => '3', 'enabled' => '']))
		->and($form->submit(['mode' => '3', 'enabled' => 'on'])->messages)->toHaveKey('reader')
		->and($form->submit(['mode' => '03', 'reader' => 'x'])->messages)->toBe(['mode' => __('Select a valid option.')]);
});

test('invalid rule definitions are programmer errors', function (array $rules) {
	expect(fn () => new CactiForm(['x' => ['method' => 'textbox', 'validate' => $rules]]))
		->toThrow(InvalidArgumentException::class);
})->with([
	'unknown key'    => [['ignored' => true]],
	'negative scale' => [['type' => 'number', 'scale' => -1]],
	'unknown type'   => [['type' => 'other']],
	'bad limit'      => [['type' => 'number', 'min' => 'abc']],
	'string range'   => [['max' => 1]],
	'reversed range' => [['type' => 'number', 'min' => 4, 'max' => 3]],
	'unknown field'  => [['when' => ['missing' => ['x']]]],
	'circular'       => [['when' => ['x' => ['x']]]],
	'bad required'   => [['required' => 'true']],
]);

test('sensitive fields cannot opt into automatic retention', function (array $field) {
	expect(fn () => new CactiForm(['pass' => $field + ['validate' => []]]))
		->toThrow(InvalidArgumentException::class, "Invalid validation rules for 'pass'");
})->with([
	'password control' => [['method' => 'textbox_password']],
	'password box'     => [['method' => 'textbox', 'type' => 'password']],
	'confirmation box' => [['method' => 'textbox', 'type' => 'password_confirm']],
	'masked box'       => [['method' => 'textbox', 'type' => 'masked']],
	'stored secret'    => [['method' => 'textbox', 'secret' => true]],
]);
