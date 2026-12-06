<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Plugins may ship data query XML files in their own resource directory,
 * plugins/<plugin>/resource.  The rest of a plugin's directory, and anything
 * a traversal or symbolic link leads to, stays outside what
 * get_data_query_array() reads.
 */

namespace DataQueryPluginResourceFixture;

$root = dirname(__DIR__, 4);
require_once $root . '/tests/Helpers/SourceSlice.php';

beforeEach(function () use ($root) {
	if (!function_exists(__NAMESPACE__ . '\\data_query_path_is_plugin_resource')) {
		\cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_path_is_within', __NAMESPACE__);
		\cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_normalize_windows_path', __NAMESPACE__);
		\cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_plugin_path', __NAMESPACE__);
		\cacti_fixture_source_function($root . '/lib/functions.php', 'validate_relative_path_within', __NAMESPACE__);
		\cacti_fixture_source_function($root . '/lib/data_query.php', 'data_query_path_is_plugin_resource', __NAMESPACE__);
	}

	$this->base = sys_get_temp_dir() . '/cacti-dq-plugin-' . getmypid() . '-' . mt_rand();

	mkdir($this->base . '/plugins/stream/resource/stream_queries', 0755, true);
	mkdir($this->base . '/plugins/other', 0755, true);
	mkdir($this->base . '/outside', 0755, true);
	mkdir($this->base . '/checkout/resource', 0755, true);

	file_put_contents($this->base . '/plugins/stream/resource/stream_queries/cpu.xml', '<interface/>');
	file_put_contents($this->base . '/plugins/stream/setup.php', '<?php');
	file_put_contents($this->base . '/plugins/query.xml', '<interface/>');
	file_put_contents($this->base . '/outside/secret.xml', '<interface/>');
	file_put_contents($this->base . '/checkout/resource/query.xml', '<interface/>');

	symlink($this->base . '/outside', $this->base . '/plugins/other/resource');
	symlink($this->base . '/checkout', $this->base . '/plugins/linked');

	$GLOBALS['config']['base_path'] = $this->base;
});

afterEach(function () {
	exec('rm -rf ' . escapeshellarg($this->base));
});

if (!function_exists(__NAMESPACE__ . '\\cacti_sizeof')) {
	function cacti_sizeof($value) {
		return is_countable($value) ? count($value) : 0;
	}
}

test('a file in a plugin resource directory is accepted', function () {
	expect(data_query_path_is_plugin_resource($this->base . '/plugins/stream/resource/stream_queries/cpu.xml'))->toBeTrue();
});

test('a plugin installed as a symbolic link keeps its resource directory', function () {
	expect(data_query_path_is_plugin_resource($this->base . '/plugins/linked/resource/query.xml'))->toBeTrue();
});

test('other plugin files, traversals and links out of the plugins tree are rejected', function () {
	expect(data_query_path_is_plugin_resource($this->base . '/plugins/stream/setup.php'))->toBeFalse()
		->and(data_query_path_is_plugin_resource($this->base . '/plugins/query.xml'))->toBeFalse()
		->and(data_query_path_is_plugin_resource($this->base . '/plugins/stream/resource/../setup.php'))->toBeFalse()
		->and(data_query_path_is_plugin_resource($this->base . '/plugins/other/resource/secret.xml'))->toBeFalse()
		->and(data_query_path_is_plugin_resource($this->base . '/outside/secret.xml'))->toBeFalse()
		->and(data_query_path_is_plugin_resource($this->base . '/plugins/stream/resource/missing.xml'))->toBeFalse();
});
