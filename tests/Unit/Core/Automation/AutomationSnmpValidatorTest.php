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

require_once dirname(__DIR__, 4) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 4) . '/lib/CactiValidator.php';
require_once dirname(__DIR__, 4) . '/lib/api_automation.php';

use Symfony\Component\Validator\Constraints as Assert;

beforeEach(function (): void {
	CactiValidator::reset();
});

it('validates automation name (NotBlank)', function (): void {
	$constraints = [new Assert\NotBlank()];
	expect(CactiValidator::isValid('Default SNMP', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('', $constraints))->toBeFalse();
});

it('validates SNMP community (NotBlank + Regex)', function (): void {
	$constraints = [new Assert\NotBlank(), new Assert\Regex('/^[a-zA-Z0-9_\-\.]+$/')];
	expect(CactiValidator::isValid('public', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('v2-community.string_123', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('comm unity', $constraints))->toBeFalse();
	expect(CactiValidator::isValid('comm!unity', $constraints))->toBeFalse();
	expect(CactiValidator::isValid('', $constraints))->toBeFalse();
});

it('validates SNMP version (Choice)', function (): void {
	$constraints = [new Assert\NotBlank(), new Assert\Choice(['1', '2', '3'])];
	expect(CactiValidator::isValid('1', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('2', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('3', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('0', $constraints))->toBeFalse();
	expect(CactiValidator::isValid('4', $constraints))->toBeFalse();
	expect(CactiValidator::isValid('', $constraints))->toBeFalse();
});

it('validates SNMP port (Range)', function (): void {
	$constraints = [new Assert\NotBlank(), new Assert\Range(min: 1, max: 65535)];
	expect(CactiValidator::isValid('161', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('1', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('65535', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('0', $constraints))->toBeFalse();
	expect(CactiValidator::isValid('65536', $constraints))->toBeFalse();
	expect(CactiValidator::isValid('-1', $constraints))->toBeFalse();
});

it('validates numeric fields (NotBlank + GreaterThanOrEqual)', function (): void {
	$constraints = [new Assert\NotBlank(), new Assert\Type('numeric'), new Assert\GreaterThanOrEqual(0)];
	expect(CactiValidator::isValid('0', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('100', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('-1', $constraints))->toBeFalse();
	expect(CactiValidator::isValid('abc', $constraints))->toBeFalse();
});

it('validates bulk_walk_size (NotBlank + numeric)', function (): void {
	$constraints = [new Assert\NotBlank(), new Assert\Type('numeric')];
	expect(CactiValidator::isValid('20', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('-1', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('0', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('abc', $constraints))->toBeFalse();
});

it('verifies CactiValidator::validateInput behavior for SNMP', function (): void {
	if (!defined('SESS_FIELD_VALUES')) define('SESS_FIELD_VALUES', 'sess_field_values');
	if (!defined('SESS_ERROR_FIELDS')) define('SESS_ERROR_FIELDS', 'sess_error_fields');

	// Mock raise_message if it doesn't exist (a full-suite run may have already
	// loaded the real one from lib/functions.php; either is safe to call here).
	if (!function_exists('raise_message')) {
		function raise_message($id) {}
	}

	$_SESSION = [];
	$constraints = [new Assert\NotBlank()];

	CactiValidator::validateInput('snmp_opt', 'name', $constraints);
	expect($_SESSION[SESS_FIELD_VALUES]['name'])->toBe('snmp_opt');
	expect($_SESSION[SESS_ERROR_FIELDS] ?? [])->not->toHaveKey('name');

	$_SESSION = [];
	CactiValidator::validateInput('', 'name', $constraints, 3);
	expect($_SESSION[SESS_FIELD_VALUES]['name'])->toBe('');
	expect($_SESSION[SESS_ERROR_FIELDS]['name'])->toBe(3);
});
