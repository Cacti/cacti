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

declare(strict_types = 1);

/*
 * api_plugin_run_plugin_hook() runs an action hook and returns the arguments
 * it was given, api_plugin_run_plugin_hook_function() runs a filter hook and
 * returns what the plugin returned, and plugin_load_info_defaults() fills the
 * gaps in a plugin's INFO data and decides its status.
 */

require_once dirname(__DIR__, 3) . '/lib/plugins.php';

function cacti_tphr_record(mixed $args) : mixed {
	$GLOBALS['cacti_tphr_calls'][] = $args;

	return 'ignored';
}

function cacti_tphr_append(mixed $value) : mixed {
	return $value . '+plugin';
}

beforeEach(function () : void {
	if (POLLER_ID > 1) {
		$this->markTestSkipped('The remote poller path needs capability data.');
	}

	$GLOBALS['cacti_tphr_calls'] = [];
});

afterEach(function () : void {
	unset($GLOBALS['cacti_tphr_calls']);
});

describe('api_plugin_run_plugin_hook', function () : void {
	it('calls the plugin function with the arguments', function () : void {
		api_plugin_run_plugin_hook('page_head', 'demo', 'cacti_tphr_record', ['x' => 1]);

		expect($GLOBALS['cacti_tphr_calls'])->toBe([['x' => 1]]);
	});

	it('returns the original arguments, not the plugin return value', function () : void {
		expect(api_plugin_run_plugin_hook('page_head', 'demo', 'cacti_tphr_record', 'in'))->toBe('in');
	});
});

describe('api_plugin_run_plugin_hook_function', function () : void {
	it('returns what the plugin function returned', function () : void {
		expect(api_plugin_run_plugin_hook_function('top_header', 'demo', 'cacti_tphr_append', 'base'))->toBe('base+plugin');
	});

	it('chains the value from one plugin to the next', function () : void {
		$value = api_plugin_run_plugin_hook_function('top_header', 'one', 'cacti_tphr_append', 'base');
		$value = api_plugin_run_plugin_hook_function('top_header', 'two', 'cacti_tphr_append', $value);

		expect($value)->toBe('base+plugin+plugin');
	});
});

describe('plugin_load_info_defaults', function () : void {
	beforeEach(function () : void {
		$this->root = sys_get_temp_dir() . '/cacti-plugin-info-' . bin2hex(random_bytes(4));

		foreach (['demo', 'has space'] as $dir) {
			mkdir($this->root . '/' . $dir, 0777, true);
			touch($this->root . '/' . $dir . '/setup.php');
		}
	});

	afterEach(function () : void {
		foreach (['demo', 'has space'] as $dir) {
			unlink($this->root . '/' . $dir . '/setup.php');
			rmdir($this->root . '/' . $dir);
		}

		rmdir($this->root);
	});

	it('fills every missing field from the directory name', function () : void {
		$info = plugin_load_info_defaults($this->root . '/demo/setup.php', []);

		expect($info)->toMatchArray([
			'name'      => 'Demo',
			'longname'  => 'Demo',
			'directory' => 'demo',
			'requires'  => '',
			'compat'    => '1.0.0',
			'status'    => 0,
		]);
	});

	it('keeps the fields the plugin supplies', function () : void {
		$info = plugin_load_info_defaults($this->root . '/demo/setup.php', ['name' => 'demo', 'version' => '2.1', 'author' => 'Someone']);

		expect($info)->toMatchArray(['name' => 'demo', 'version' => '2.1', 'author' => 'Someone', 'status' => 0]);
	});

	it('takes the home page from the webpage field', function () : void {
		$info = plugin_load_info_defaults($this->root . '/demo/setup.php', ['webpage' => 'https://example.test/demo']);

		expect($info['homepage'])->toBe('https://example.test/demo');
	});

	it('lets the caller change a default but not a supplied value', function () : void {
		$info = plugin_load_info_defaults($this->root . '/demo/setup.php', ['author' => 'Given'], ['author' => 'Default', 'license' => 'GPL']);

		expect($info['author'])->toBe('Given')
			->and($info['license'])->toBe('GPL');
	});

	it('marks a plugin whose name differs from its directory', function () : void {
		$info = plugin_load_info_defaults($this->root . '/demo/setup.php', ['name' => 'other']);

		expect($info['status'])->toBe(-2);
	});

	it('marks a plugin directory that contains a space', function () : void {
		$info = plugin_load_info_defaults($this->root . '/has space/setup.php', []);

		expect($info['status'])->toBe(-3);
	});

	it('marks a plugin that needs a newer Cacti', function () : void {
		$info = plugin_load_info_defaults($this->root . '/demo/setup.php', ['compat' => '7.0.0']);

		expect($info['status'])->toBe(-1);
	});

	it('marks a missing setup file', function () : void {
		$info = plugin_load_info_defaults($this->root . '/gone/setup.php', []);

		expect($info['status'])->toBe(-4)
			->and($info['directory'])->toBe('gone');
	});

	it('names an empty path unknown', function () : void {
		$info = plugin_load_info_defaults('', null);

		expect($info['directory'])->toBe('unknown')
			->and($info['name'])->toBe('Unknown')
			->and($info['status'])->toBe(-4);
	});
});
