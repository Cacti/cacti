<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace CactiApiDeviceCloneGraphTemplateFixture;

/*
 * api_clone_device_template() maps each cloned Graph Template onto
 * snmp_query_graph and host_template_graph. api_duplicate_graph() returns
 * false when the template cannot be duplicated; the clone must stop with an
 * error then, not write graph_template_id = 0 into those tables. The whole
 * function is too heavy to drive end to end, so each loop is cut out of
 * lib/api_device.php unchanged and run against recording fakes.
 */

/**
 * Load one loop of lib/api_device.php, unchanged, as the body of a function.
 * The body keeps its original line numbers, so request coverage credits the
 * checked-in file.
 */
function load_block(string $function, string $signature, string $anchor) : void {
	$file  = dirname(__DIR__, 2) . '/lib/api_device.php';
	$src   = file_get_contents($file);
	$start = strpos($src, $anchor);

	if ($start === false || strpos($src, $anchor, $start + 1) !== false) {
		throw new \RuntimeException('anchor not found exactly once: ' . $anchor);
	}

	$depth  = 0;
	$cursor = strpos($src, '{', $start);

	do {
		$depth += match ($src[$cursor]) {
			'{'     => 1,
			'}'     => -1,
			default => 0,
		};
		$cursor++;
	} while ($depth > 0);

	$line      = substr_count(substr($src, 0, $start), "\n");
	$temporary = tempnam(sys_get_temp_dir(), 'cacti-api-device-block-');
	// the function header shares line 1 with the open tag so the block keeps its line
	file_put_contents($temporary, '<?php namespace ' . __NAMESPACE__ . '; function ' . $function . '(' . $signature . ') { ' . str_repeat("\n", $line) . substr($src, $start, $cursor - $start) . ' return true; }');
	$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath($file);

	try {
		require $temporary;
	} finally {
		unlink($temporary);
	}
}

function api_duplicate_graph(int $local_graph_id, int $graph_template_id, string $title, bool $map = true) : int|false {
	return $GLOBALS['clone_duplicate_result'];
}

function api_clone_get_unique_name(string $name, string $table, string $column = 'name') : string {
	return $name . ' (1)';
}

function api_clone_message(string $message, bool $force = false) : void {
	$GLOBALS['clone_events'][] = 'message ' . $message;
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	$GLOBALS['clone_events'][] = 'sql ' . preg_replace('/\s+/', ' ', trim($sql)) . ' ' . json_encode($params);

	return true;
}

function db_fetch_cell_prepared(string $sql, array $params = []) : int {
	return 0;
}

load_block('clone_data_query_graph_templates', 'array $dqgt, array $duped_graph_templates, array $duped_data_templates', 'foreach ($dqgt as $gt_data) {');
load_block('clone_plain_graph_templates', 'array $cloned_graph_templates, array $objects, int $new_template, array $duped_graph_templates', 'foreach ($cloned_graph_templates as $id) {');

function run_clone(callable $clone, bool $duplicate_fails) : array {
	$GLOBALS['clone_events']           = [];
	$GLOBALS['clone_duplicate_result'] = $duplicate_fails ? false : 77;

	return [$clone(), $GLOBALS['clone_events']];
}

test('a data query graph template that cannot be duplicated stops the device template clone', function () {
	[$result, $events] = run_clone(
		fn () => clone_data_query_graph_templates([['id' => 4, 'graph_template_id' => 2, 'name' => 'Traffic']], [], []),
		true
	);

	expect($result)->toBeFalse()
		->and(array_filter($events, fn ($e) => str_starts_with($e, 'sql UPDATE snmp_query_graph')))->toBe([])
		->and(implode("\n", $events))->toContain('ERROR');
});

test('a graph template that cannot be duplicated is not linked to the cloned device template', function () {
	[$result, $events] = run_clone(
		fn () => clone_plain_graph_templates([2], ['graph_templates' => [2 => ['name' => 'Traffic']]], 9, []),
		true
	);

	expect($result)->toBeFalse()
		->and(array_filter($events, fn ($e) => str_starts_with($e, 'sql INSERT INTO host_template_graph')))->toBe([])
		->and(implode("\n", $events))->toContain('ERROR');
});

test('a graph template that is duplicated is linked to the cloned device template', function () {
	[$result, $events] = run_clone(
		fn () => clone_plain_graph_templates([2], ['graph_templates' => [2 => ['name' => 'Traffic']]], 9, []),
		false
	);

	expect($result)->toBeTrue()
		->and(implode("\n", $events))->toContain('INSERT INTO host_template_graph')->toContain('[9,77]');
});
