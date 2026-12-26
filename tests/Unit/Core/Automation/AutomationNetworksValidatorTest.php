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

it('validates network rule name (NotBlank)', function (): void {
	$constraints = [new Assert\NotBlank()];
	expect(CactiValidator::isValid('My Network', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('', $constraints))->toBeFalse();
});

it('validates numeric fields (NotBlank + Regex)', function (): void {
	$constraints = [new Assert\NotBlank(), new Assert\Regex('/^[0-9]+$/')];
	expect(CactiValidator::isValid('123', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('0', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('abc', $constraints))->toBeFalse();
	expect(CactiValidator::isValid('', $constraints))->toBeFalse();
});

it('validates notification email (Email)', function (): void {
	$constraints = [new Assert\Email(mode: 'html5')];
	expect(CactiValidator::isValid('test@example.com', $constraints))->toBeTrue();
	expect(CactiValidator::isValid('invalid-email', $constraints))->toBeFalse();
	// Email is allowed to be empty in automation_networks.php for some fields (ignore_ips, dns_servers)
	// but here we are testing the Email constraint itself.
	expect(CactiValidator::isValid('', $constraints))->toBeTrue(); // Symfony Email allows empty if not combined with NotBlank
});

it('verifies CactiValidator::validateInput populates session for networks', function (): void {
	expect_automation_input('name', 'valid_net', [new Assert\NotBlank()]);
});
