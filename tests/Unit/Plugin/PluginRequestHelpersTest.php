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
 * Issue #9106: helpers that plugins otherwise write themselves. Each case runs
 * the unchanged production function in tests/fixtures/Core/PluginRequestHelpers.php
 * in its own process, because a denial ends the request.
 */

function plugin_request_helpers_probe(string ...$args) : array {
	$process = proc_open(array_merge(array(PHP_BINARY, dirname(__DIR__, 2) . '/fixtures/Core/PluginRequestHelpers.php'), $args),
		array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	fclose($pipes[0]);
	$stdout = stream_get_contents($pipes[1]);
	$stderr = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$status = proc_close($process);

	expect($status)->toBe(0, $stderr . $stdout);

	return json_decode(trim($stdout), true, 512, JSON_THROW_ON_ERROR);
}

describe('cacti_exec_argv()', function () {
	test('passes spaces, quotes, ; and $ to the program as literal arguments without a shell', function () {
		$verdict = plugin_request_helpers_probe('exec', 'arguments');

		expect($verdict['result']['exit_code'])->toBe(0)
			->and(json_decode($verdict['result']['stdout'], true))->toBe($verdict['args'])
			->and($verdict['marker'])->toBeFalse();
	});

	test('returns a non-zero exit code with stdout and stderr kept apart', function () {
		expect(plugin_request_helpers_probe('exec', 'exit')['result'])->toBe(array(
			'exit_code' => 3,
			'stdout'    => 'partial',
			'stderr'    => 'bad input',
			'timed_out' => false,
			'truncated' => false
		));
	});

	test('kills the program and the processes it started when the timeout passes', function () {
		$verdict = plugin_request_helpers_probe('exec', 'timeout');

		expect($verdict['result']['timed_out'])->toBeTrue()
			->and($verdict['result']['exit_code'])->toBe(-1)
			->and($verdict['elapsed'])->toBeLessThan(5)
			->and($verdict['pids'])->toHaveCount(2)
			->and($verdict['alive'])->toBe(array());
	})->skip(PHP_OS_FAMILY !== 'Linux' || !is_executable('/usr/bin/setsid') && !is_executable('/bin/setsid'), 'Process groups are created with setsid on Linux.');

	test('times out a program that closed its output but keeps running', function () {
		$verdict = plugin_request_helpers_probe('exec', 'quiet-timeout');

		expect($verdict['result']['timed_out'])->toBeTrue()
			->and($verdict['elapsed'])->toBeLessThan(5);
	})->skip(PHP_OS_FAMILY === 'Windows', 'Uses /bin/sh.');

	test('keeps waiting for the program when a signal interrupts the wait', function () {
		expect(plugin_request_helpers_probe('exec', 'signal'))->toBe(array(
			'result' => array('exit_code' => 0, 'stdout' => 'done', 'stderr' => '', 'timed_out' => false, 'truncated' => false),
			'log'    => array('alarm')
		));
	})->skip(!function_exists('pcntl_alarm'), 'Requires pcntl.');

	test('keeps at most the output bound and drains the rest so the program finishes', function () {
		expect(plugin_request_helpers_probe('exec', 'bound')['result'])->toBe(array(
			'exit_code' => 0,
			'stdout'    => 1048576,
			'stderr'    => 100,
			'timed_out' => false,
			'truncated' => true
		));
	});

	test('runs the program in the given working directory', function () {
		$verdict = plugin_request_helpers_probe('exec', 'cwd');

		expect($verdict['result']['stdout'])->toBe($verdict['cwd']);
	});

	test('refuses an argument list it cannot pass exactly and logs the refusal', function () {
		$verdict = plugin_request_helpers_probe('exec', 'invalid');

		foreach ($verdict['results'] as $name => $result) {
			expect($result['exit_code'])->toBe(-1, $name)
				->and($result['stdout'])->toBe('', $name);
		}

		expect($verdict['log'])->toHaveCount(count($verdict['results']));
	});

	test('reports a program that could not be started', function () {
		$verdict = plugin_request_helpers_probe('exec', 'no-start');

		expect($verdict['result']['exit_code'])->toBe(-1)
			->and($verdict['log'])->toBe(array('WARNING: cacti_exec_argv() could not start php'));
	})->skip(basename(PHP_BINARY) !== 'php', 'The log names the binary.');
});

test('exec_background() quotes each element of an argument list and keeps the string form', function () {
	$verdict = plugin_request_helpers_probe('exec', 'background');

	expect($verdict['received']['list'])->toBe($verdict['args'])
		->and($verdict['received']['string'])->toBe(array('plain', 'wordstouch', substr($verdict['args'][2], strlen('; touch '))))
		->and($verdict['marker'])->toBeFalse();
})->skip(PHP_OS_FAMILY === 'Windows', 'Uses the Unix launch path.');

describe('api_plugin_require_realm()', function () {
	test('returns true when the user holds the plugin realm', function (string $case) {
		expect(plugin_request_helpers_probe('realm', $case))->toBe(array('exited' => false, 'returned' => true, 'log' => array()));
	})->with(array('file-allowed', 'path-allowed', 'id-allowed'));

	test('sends a user without the realm to the permission denied page', function (string $case) {
		$verdict = plugin_request_helpers_probe('realm', $case);

		expect($verdict['exited'])->toBeTrue()
			->and($verdict['returned'])->toBeNull()
			->and($verdict['log'])->toBe(array());

		/* the CLI records headers only through Xdebug; the HTTP test checks the response */
		if ($verdict['headers'] !== array()) {
			expect($verdict['headers'])->toBe(array('Location: /cacti/permission_denied.php'));
		}
	})->with(array('file-denied', 'id-denied', 'disabled'));

	test('answers an Ajax request with the core permission denied response', function () {
		$verdict = plugin_request_helpers_probe('realm', 'ajax-denied');

		expect($verdict['exited'])->toBeTrue()
			->and($verdict['ajax_denied'])->toBeTrue();
	});

	test('refuses and logs a realm the plugin has not registered, even for a user who holds it', function (string $case) {
		$verdict = plugin_request_helpers_probe('realm', $case);

		expect($verdict['exited'])->toBeTrue()
			->and($verdict['returned'])->toBeNull()
			->and($verdict['log'])->toHaveCount(1)
			->and($verdict['log'][0])->toContain("Plugin 'probe' requires realm");
	})->with(array('unregistered', 'numeric-string', 'other-plugin', 'core-realm'));
});

test('is_post_request() is true only for a POST request', function (string $method, bool $post) {
	expect(plugin_request_helpers_probe('post', $method))->toBe(array('post' => $post));
})->with(array(
	array('POST', true),
	array('GET', false),
	array('post', false),
	array('none', false)
));

describe('sortable columns passed by the page', function () {
	test('accept a listed column before the table header is drawn', function (string $case, array $listed) {
		$verdict = plugin_request_helpers_probe('sort', $case);

		expect($verdict['sort_column'])->toBe('description')
			->and($verdict['sort_direction'])->toBe('DESC')
			->and($verdict['order'])->toBe('ORDER BY `description` DESC')
			->and($verdict['listed'])->toBe($listed);
	})->with(array(
		'header array' => array('header', array('name', 'description', 'snmp_community')),
		'column names' => array('names', array('name', 'description'))
	));

	test('fall back to the page default for an unlisted, credential or unsortable column', function (string $case) {
		$verdict = plugin_request_helpers_probe('sort', $case);

		expect($verdict['sort_column'])->toBe('name')
			->and($verdict['sort_direction'])->toBe('ASC')
			->and($verdict['order'])->toBe('ORDER BY `name` ASC');
	})->with(array('unlisted', 'credential', 'not-sortable'));

	test('leave a page that passes none with its default until a header is drawn', function () {
		expect(plugin_request_helpers_probe('sort', 'without'))->toBe(array(
			'sort_column'    => 'name',
			'sort_direction' => 'ASC',
			'order'          => 'ORDER BY `name` ASC',
			'listed'         => array('name')
		));
	});

	test('let get_order_string() accept the page columns on its own', function () {
		expect(plugin_request_helpers_probe('sort', 'order-only'))->toBe(array('order' => 'ORDER BY `description` DESC', 'listed' => array('name', 'description')))
			->and(plugin_request_helpers_probe('sort', 'order-only-without'))->toBe(array('order' => '', 'listed' => array()));
	});
});
