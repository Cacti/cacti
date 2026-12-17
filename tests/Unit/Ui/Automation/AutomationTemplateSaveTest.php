<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

$probe = dirname(__DIR__, 3) . '/fixtures/template_save_probe.php';

test('a Device Rule that fails validation returns to its edit form', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['error']);
	expect($result['location'])->toBe('Location: automation_templates.php?header=false&action=edit&id=0')
		->and($result['saved'])->toBe([]);
});

test('a new Device Rule opens its edit form after saving', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['new']);
	expect($result['location'])->toBe('Location: automation_templates.php?header=false&action=edit&id=12')
		->and($result['saved'][0]['id'])->toEqual(0);
});

// unchanged by the fix: an existing rule still returns to the list
test('an existing Device Rule returns to the list after saving', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['existing']);
	expect($result['location'])->toBe('Location: automation_templates.php?header=false')
		->and($result['saved'][0]['id'])->toEqual(8);
});

test('a Device Rule save validates the id before saving it', function (string $mode) use ($probe): void {
	$result = cacti_test_isolated_probe($probe, [$mode]);
	expect($result['filtered'])->toContain('id');
})->with(['error', 'new', 'existing']);
