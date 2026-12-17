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

it('validates tree rule name (optional)', function (): void {
	$constraints = [];
	expect(CactiValidator::isValid('My Tree Rule', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('', $constraints))->toBeTrue();
});

it('validates numeric fields (NotBlank + Regex)', function (): void {
	$constraints = [new Assert\NotBlank(), new Assert\Regex('/^[0-9]+$/')];
	expect(CactiValidator::isValid('123', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('0', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('abc', $constraints))->toBeFalse();
	expect(CactiValidator::isValid('', $constraints))->toBeFalse();
	expect(CactiValidator::isValid(null, $constraints))->toBeFalse();
});

it('validates operation field (Regex allowing empty)', function (): void {
	$constraints = [new Assert\Regex('/^[-0-9]+$/')];
	expect(CactiValidator::isValid('1', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('-1', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('0', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('', $constraints))->toBeTrue();
	expect(CactiValidator::isValid(null, $constraints))->toBeTrue();
	expect(CactiValidator::isValid('abc', $constraints))->toBeFalse();
});

it('validates operator field (Regex allowing empty)', function (): void {
	$constraints = [new Assert\Regex('/^[0-9]+$/')];
	expect(CactiValidator::isValid('1', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('', $constraints))->toBeTrue();
	expect(CactiValidator::isValid(null, $constraints))->toBeTrue();
	expect(CactiValidator::isValid('abc', $constraints))->toBeFalse();
});

it('validates search_pattern (NotBlank)', function (): void {
	$constraints = [new Assert\NotBlank()];
	expect(CactiValidator::isValid('pattern', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('', $constraints))->toBeFalse();
	expect(CactiValidator::isValid(null, $constraints))->toBeFalse();
});

it('verifies CactiValidator::validateInput populates session and raises message on failure', function (): void {
    // Define constants if not present
    if (!defined('SESS_FIELD_VALUES')) define('SESS_FIELD_VALUES', 'sess_field_values');
    if (!defined('SESS_ERROR_FIELDS')) define('SESS_ERROR_FIELDS', 'sess_error_fields');

    // Mock raise_message if it doesn't exist (a full-suite run may have already
    // loaded the real one from lib/functions.php; either is safe to call here).
    if (!function_exists('raise_message')) {
        function raise_message($id) {}
    }

    $_SESSION = [];
    $constraints = [new Assert\NotBlank()];

    // Test valid input
    CactiValidator::validateInput('valid', 'test_field', $constraints);
    expect($_SESSION[SESS_FIELD_VALUES]['test_field'])->toBe('valid');
    expect($_SESSION[SESS_ERROR_FIELDS] ?? [])->not->toHaveKey('test_field');

    // Test invalid input
    $_SESSION = [];
    CactiValidator::validateInput('', 'test_field', $constraints, 999);
    expect($_SESSION[SESS_FIELD_VALUES]['test_field'])->toBe('');
    expect($_SESSION[SESS_ERROR_FIELDS]['test_field'])->toBe(999);
});
