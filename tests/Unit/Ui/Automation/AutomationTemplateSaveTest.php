<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

$probe = dirname(__DIR__, 3) . '/fixtures/template_save_probe.php';

test('a Device Rule that fails validation returns to its edit form', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['error']);
	expect($result['saved'])->toBe([])
		->and($result['location'])->toBe('Location: automation_templates.php?header=false&action=edit&id=0');
});

test('a new Device Rule opens its edit form after saving', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['new']);
	expect($result['saved'][0]['id'])->toBe(0)
		->and($result['location'])->toBe('Location: automation_templates.php?header=false&action=edit&id=12');
});

test('an existing Device Rule returns to the list after saving', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['existing']);
	expect($result['saved'][0]['id'])->toBe(8)
		->and($result['location'])->toBe('Location: automation_templates.php?header=false');
});
