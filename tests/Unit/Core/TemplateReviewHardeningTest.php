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

/*
 * lib/template.php against scripted database answers: reuse of an existing
 * data source, failed inserts while a graph is created, and PHP 8 errors on
 * empty templates and missing rows. The probe turns every warning and
 * deprecation into a failure.
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

function template_review_probe(string $scenario): array {
	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/TemplateReviewProbe.php', array($scenario));
}

function template_review_writes_to(array $writes, string $needle): array {
	return array_values(array_filter($writes, function ($write) use ($needle) {
		return strpos($write['sql'], $needle) !== false;
	}));
}

test('a previous data source without the suggested value is not reused', function () {
	$verdict = template_review_probe('compat-missing-row');

	expect($verdict)->not->toHaveKey('error')
		->and($verdict['active_empty'])->toBeFalse()
		->and($verdict['custom_zero'])->toBeFalse()
		->and($verdict['item_empty'])->toBeFalse();
});

test('a previous data source with every suggested value is reused', function () {
	$verdict = template_review_probe('compat-matching-row');

	expect($verdict)->not->toHaveKey('error')
		->and($verdict['compatible'])->toBeTrue();
});

test('the reuse check only reads columns that graph creation may set', function () {
	$verdict = template_review_probe('compat-disallowed-field');

	expect($verdict)->not->toHaveKey('error')
		->and($verdict['calls'])->toBe(array())
		->and($verdict['compatible'])->toBeTrue();
});
