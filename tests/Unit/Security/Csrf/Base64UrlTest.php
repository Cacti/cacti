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

use Cacti\Csrf\Base64Url;

require_once CACTI_PATH_LIBRARY . '/csrf.php';

mutates(Base64Url::class);

test('encoding uses the URL-safe alphabet and drops padding', function () {
	expect(Base64Url::encode("\xfb\xff\xfe"))->toBe('-__-')
		->and(Base64Url::encode('a'))->toBe('YQ')
		->and(Base64Url::encode('ab'))->toBe('YWI')
		->and(Base64Url::encode(''))->toBe('');
});

test('decoding reverses encoding for every input length', function () {
	for ($length = 0; $length <= 48; $length++) {
		$bytes = $length === 0 ? '' : random_bytes($length);

		expect(Base64Url::decode(Base64Url::encode($bytes)))->toBe($bytes);
	}
});

test('decoding accepts the two URL-safe replacement characters', function () {
	expect(Base64Url::decode('-__-'))->toBe("\xfb\xff\xfe");
});

test('decoding rejects characters outside the URL-safe alphabet', function (string $value) {
	expect(Base64Url::decode($value))->toBeNull();
})->with([
	'standard plus'   => ['+__-'],
	'standard slash'  => ['/__-'],
	'padding'         => ['YQ=='],
	'whitespace'      => ['YW I'],
	'dot separator'   => ['YW.I'],
	'trailing line'   => ["YWI\n"],
	'leading line'    => ["\nYWI"],
]);

test('decoding rejects a spelling with unused bits set', function () {
	expect(Base64Url::decode('QQ'))->toBe('A')
		->and(Base64Url::decode('QR'))->toBeNull()
		->and(Base64Url::decode('YWJ'))->toBeNull();
});

test('decoding rejects a length no encoder can produce', function () {
	expect(Base64Url::decode('A'))->toBeNull()
		->and(Base64Url::decode('AAAAA'))->toBeNull()
		->and(Base64Url::decode('AA'))->toBe("\x00");
});
