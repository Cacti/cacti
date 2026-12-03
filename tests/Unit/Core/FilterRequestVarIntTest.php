<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

function filter_request_var_int_reset(string $name, ?string $raw) : void {
	global $_CACTI_REQUEST;

	unset($_CACTI_REQUEST[$name], $_REQUEST[$name], $_POST[$name], $_GET[$name]);

	if ($raw !== null) {
		$_REQUEST[$name] = $raw;
	}
}

test('gfrv returns an int with the default filter and no options', function (?string $raw, int $expected) {
	filter_request_var_int_reset('gfrv_int_probe', $raw);

	expect(gfrv('gfrv_int_probe'))->toBe($expected)
		->and(get_filter_request_var('gfrv_int_probe'))->toBe($expected);
})->with([
	'valid id'  => ['42', 42],
	'zero'      => ['0', 0],
	'empty'     => ['', 0],
	'undefined' => ['undefined', 0],
	'unset'     => [null, 0],
]);

test('gfrv keeps the uncast result when options or another filter are given', function () {
	filter_request_var_int_reset('gfrv_int_probe', null);
	expect(gfrv('gfrv_int_probe', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))->toBeNull();

	filter_request_var_int_reset('gfrv_int_probe', 'undefined');
	expect(gfrv('gfrv_int_probe', FILTER_VALIDATE_INT, ['default' => -1]))->toBe(-1);

	filter_request_var_int_reset('gfrv_int_probe', 'abc');
	expect(gfrv('gfrv_int_probe', FILTER_DEFAULT))->toBe('abc');
});
