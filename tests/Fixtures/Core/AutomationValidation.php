<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

declare(strict_types = 1);

use Symfony\Component\Validator\Constraint;

require_once dirname(__DIR__, 3) . '/lib/CactiValidator.php';

/**
 * Check both submissions against the same field rules. The unit bootstrap
 * provides the session constants and raise_message(). CactiTestCase restores
 * the caller's session after the test.
 *
 * @param list<Constraint> $constraints Rules for this field.
 */
function expect_automation_input(string $field, string $valid, array $constraints, int $error = 3) : void {
	$_SESSION = [];
	CactiValidator::validateInput($valid, $field, $constraints);

	expect($_SESSION[SESS_FIELD_VALUES][$field])->toBe($valid)
		->and($_SESSION[SESS_ERROR_FIELDS] ?? [])->not->toHaveKey($field);

	$_SESSION = [];
	CactiValidator::validateInput('', $field, $constraints, $error);

	expect($_SESSION[SESS_FIELD_VALUES][$field])->toBe('')
		->and($_SESSION[SESS_ERROR_FIELDS][$field])->toBe($error);
}
