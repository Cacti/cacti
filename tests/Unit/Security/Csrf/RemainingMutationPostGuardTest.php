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
 * The New Graphs data query reload and saved defaults, and the test email,
 * changed state or sent mail on a plain GET. They now refuse anything but a
 * CSRF-checked POST, and their page scripts send the POST themselves.
 *
 * The Data Source Troubleshooter Run All action (runall) is guarded the same
 * way in data_debug.php; GetMutationPostGuardTest lists it, and loadUrl()
 * posts it through the include/layout.js transport map.
 */

dataset('remaining mutation requests', function () {
	$actions = [
		'graphs_new.php' => ['query_reload', 'ajax_save', 'ajax_save_filter'],
		'settings.php'   => ['send_test'],
	];

	foreach ($actions as $file => $names) {
		foreach ($names as $action) {
			foreach (['GET', 'HEAD', 'PUT', 'POST'] as $method) {
				yield "$file $action $method" => [$file, $action, $method];
			}
		}
	}
});

test('remaining mutation guards reject other methods before dispatch', function (string $file, string $action, string $method) {
	$root    = dirname(__DIR__, 4);
	$fixture = dirname(__DIR__, 3) . '/Fixtures/Unit/mutation_guard_probe.php';
	$process = proc_open([PHP_BINARY, $fixture, $root, $file, $action, $method], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	expect($process)->not->toBeFalse();
	$output = stream_get_contents($pipes[1]);
	$error  = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$status = proc_close($process);
	expect($error)->toBe('')->and($status)->toBe(0);
	$result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
	expect($result)->toBe(['status' => $method === 'POST' ? 200 : 405, 'reached' => $method === 'POST']);
})->with('remaining mutation requests');

test('each page lists every converted action in its POST guard', function (string $file, array $actions) {
	$source = file_get_contents(dirname(__DIR__, 4) . '/' . $file);

	preg_match_all('/if \(in_array\(grv\(\'action\'\), \[([^\]]*)\], true\)\) \{\s*csrf_require_post\(\);/', $source, $blocks);
	preg_match_all("/'([^']+)'/", implode(',', $blocks[1]), $names);

	expect(array_diff($actions, $names[1]))->toBe([]);
})->with([
	'new graphs' => ['graphs_new.php', ['query_reload', 'ajax_save', 'ajax_save_filter']],
	'settings'   => ['settings.php', ['send_test']],
]);

test('the page scripts send the converted actions as POST', function () {
	$root = dirname(__DIR__, 4);

	$graphs   = file_get_contents($root . '/graphs_new.php');
	$settings = file_get_contents($root . '/settings.php');

	expect($graphs)->not->toContain("'url'     => 'graphs_new.php?action=ajax_save_filter'")
		->and($graphs)->toContain("postUrl({ url: \\'graphs_new.php?action=ajax_save_filter\\', funcEnd: \\'finishFinalize\\' }, { __csrf_magic: csrfMagicToken, rows: $(\\'#rows\\').val(), graph_type: $(\\'#graph_type\\').val() })")
		->and($graphs)->toContain("window.postUrl({url:'graphs_new.php?action=query_reload&id='")
		->and($graphs)->not->toContain("loadUrl({url:'graphs_new.php?action=query_reload")
		->and($graphs)->toContain("\$.post('graphs_new.php?action=ajax_save&query=")
		->and($graphs)->not->toContain("\$.get('graphs_new.php?action=ajax_save")
		->and($settings)->toContain("\$.post(<?php print json_encode('settings.php?action=send_test'); ?>, {__csrf_magic: csrfMagicToken})")
		->and($settings)->not->toContain("\$.get('settings.php?action=send_test')");
});
