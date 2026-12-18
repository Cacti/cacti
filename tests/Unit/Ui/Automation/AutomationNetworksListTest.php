<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

$source = static fn (): string => file_get_contents(dirname(__DIR__, 4) . '/automation_networks.php');

test('the Networks filter applies a Rows change', function () use ($source): void {
	expect($source())->toContain("<select id='rows'>")
		->and($source())->not->toContain("<select id='network'")
		->and($source())->toContain("\$('#rows, #refresh').on('change', function() {");
});

test('the Networks filter binds the Rows change when the page loads', function () use ($source): void {
	// as on the other automation pages, so a full page load binds it after the controls exist
	expect(preg_match("/function networks_filter\\(\\).*?\\$\\(function\\(\\) \\{(.*?)\\n\\t\\t\\t\\}\\);/s", $source(), $ready))->toBe(1)
		->and($ready[1])->toContain("\$('#rows, #refresh').on('change', function() {");
});

test('the Networks list prints a network with no start time without a null deprecation', function () use ($source): void {
	expect(preg_match("/form_selectable_cell\(\\\$network\['enabled'\] == '' .*?\n/", $source(), $match))->toBe(1);

	$network = ['enabled' => 'on', 'sched_type' => '2', 'next_start' => '0000-00-00 00:00:00', 'start_at' => null, 'id' => 1];
	$cells = [];
	$code = str_replace('form_selectable_cell(', '$cells[] = array(', $match[0]);
	$__ = static fn (string $text): string => $text;
	$deprecations = [];
	set_error_handler(static function (int $errno, string $message) use (&$deprecations): bool {
		$deprecations[] = $message;
		return true;
	}, E_DEPRECATED);
	try {
		eval(str_replace('__(', '$__(', $code)); // NOSONAR runs a slice of the page's own source, read from the repository
	} finally {
		restore_error_handler();
	}

	expect($deprecations)->toBe([])
		->and($cells[0][0])->toBe('');
});
