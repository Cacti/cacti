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

require_once dirname(__DIR__, 3) . '/Fixtures/Core/AutomationValidation.php';

use Symfony\Component\Validator\Constraints as Assert;

beforeEach(fn () => CactiValidator::reset());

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
	expect_automation_input('test_field', 'valid', [new Assert\NotBlank()], 999);
});
