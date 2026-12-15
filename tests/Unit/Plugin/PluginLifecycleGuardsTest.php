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
 * Plugin management with broken, incompatible and depended-upon plugins. Each
 * case runs the unchanged code in tests/fixtures/Core/PluginLifecycleProbe.php
 * in its own process, because a parse error or a redirect ends the request.
 */

function plugin_lifecycle_probe(string ...$args) : array {
	$process = proc_open(array_merge(array(PHP_BINARY, dirname(__DIR__, 2) . '/fixtures/Core/PluginLifecycleProbe.php'), $args),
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

describe('a plugin setup.php that does not parse', function () {
	test('is reported instead of ending the request', function () {
		$verdict = plugin_lifecycle_probe('include');

		expect($verdict['good'])->toBeTrue()
			->and($verdict['broken'])->toBeFalse()
			->and($verdict['missing'])->toBeNull()
			->and($verdict['messages']['plugin_setup_error'])->toContain('Plugin broken has errors')
			->and($verdict['log'][0])->toContain("Plugin 'broken' setup.php failed to load: syntax error");
	});

	test('keeps the plugin installed when it is uninstalled', function () {
		$verdict = plugin_lifecycle_probe('uninstall_broken');

		expect($verdict['calls'])->toBe(array())
			->and($verdict['messages'])->toHaveKey('plugin_setup_error');
	});

	test('is not recorded as installed', function () {
		$verdict = plugin_lifecycle_probe('install_broken');

		expect($verdict['installed'])->toBeFalse()
			->and($verdict['calls'])->toBe(array())
			->and($verdict['messages'])->toHaveKey('plugin_setup_error');
	});

	test('can not be enabled', function () {
		$verdict = plugin_lifecycle_probe('check_config_broken');

		expect($verdict['broken'])->toBeFalse()
			->and($verdict['good'])->toBeTrue();
	});
});

test('a plugin setup.php sees $config at file scope, as it did in the callers', function () {
	$verdict = plugin_lifecycle_probe('include_scope');

	expect($verdict['loaded'])->toBeTrue()
		->and($verdict['config'])->toBe('/cacti/');
});

describe('plugin dependencies', function () {
	test('name a missing plugin as not installed and an old one by version', function () {
		$verdict = plugin_lifecycle_probe('can_install');

		expect($verdict['proceed'])->toBeFalse()
			->and($verdict['message'])->toBe('Missing is required for Dep, and it is not installed. Old Version 2.0 or above is required for Dep. ');
	});

	test('are read from the INFO file of each installed plugin', function () {
		$verdict = plugin_lifecycle_probe('required_by');

		expect($verdict['thold'])->toBe(array('monitor'))
			->and($verdict['monitor'])->toBe(array());
	});

	test('count a dependent awaiting configuration or upgrade as installed', function () {
		expect(plugin_lifecycle_probe('required_by_status')['thold'])->toBe(array('awaitcfg', 'awaitupg'));
	});

	test('are checked on the Plugins page by directory, not by the displayed name', function () {
		expect(plugin_lifecycle_probe('required_installed')['message'])->toBe('Thold is required for Monitor, and it is not installed. ');
	});
});

describe('plugins.php actions', function () {
	test('refuse to install a plugin that is not compatible', function () {
		$verdict = plugin_lifecycle_probe('page', 'install', 'newer');

		expect($verdict['calls'])->toBe(array())
			->and($verdict['messages']['plugin_not_compatible'])->toBe('Plugin newer can not be installed.  It is not compatible, Requires: Cacti >= 9.9.9')
			->and($verdict['redirect'])->toBe('Location: plugins.php');
	});

	test('refuse to install a plugin whose INFO file names another directory', function () {
		$verdict = plugin_lifecycle_probe('page', 'install', 'mismatch');

		expect($verdict['calls'])->toBe(array())
			->and($verdict['messages']['plugin_not_compatible'])->toBe("Plugin mismatch can not be installed.  It is not compatible, Plugin directory is not correct.  Should be 'other' but is 'mismatch'")
			->and($verdict['redirect'])->toBe('Location: plugins.php');
	});

	test('install a compatible plugin', function () {
		expect(plugin_lifecycle_probe('page', 'install', 'good')['calls'])->toBe(array('api_plugin_install'));
	});

	test('refuse to uninstall a plugin another installed plugin requires', function () {
		$verdict = plugin_lifecycle_probe('page', 'uninstall', 'thold');

		expect($verdict['calls'])->toBe(array())
			->and($verdict['messages']['uninstall_required'])->toBe("Plugin 'thold' can not be Uninstalled because it is still required by: 'Monitor'")
			->and($verdict['redirect'])->toBe('Location: plugins.php');
	});

	test('uninstall a plugin nothing requires', function () {
		expect(plugin_lifecycle_probe('page', 'uninstall', 'monitor')['calls'])->toBe(array('api_plugin_uninstall'));
	});

	test('return to a page fragment with a query string', function () {
		expect(plugin_lifecycle_probe('page', 'movedown', 'good', 'header')['redirect'])->toBe('Location: plugins.php?header=false');
	});
});

test('is_console_page() takes a boolean answer from a plugin at its word', function () {
	expect(plugin_lifecycle_probe('console_page'))->toMatchArray(array(
		'false'   => false,
		'null'    => false,
		'true'    => true,
		'same'    => false,
		'changed' => true
	));
});
