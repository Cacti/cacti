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

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

$root = dirname(__DIR__, 4);

test('plugin hook callback validation, realm loading, and raw INFO parsing enforce security invariants', function () {
	$res = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/BulkPluginsHardeningProbe.php');

	expect($res['cb']['internal_config'])->toBeTrue()
		->and($res['cb']['internal_nav'])->toBeTrue()
		->and($res['cb']['internal_phpinfo'])->toBeFalse()
		->and($res['cb']['internal_system'])->toBeFalse()
		->and($res['cb']['empty_fn'])->toBeFalse()
		->and($res['cb']['missing_fn'])->toBeFalse()
		->and($res['cb']['bad_plugin_path'])->toBeFalse()
		->and($res['cb']['php_internal'])->toBeFalse()
		->and($res['cb']['outside_user_fn'])->toBeFalse()
		->and($res['cb']['valid_plugin_fn'])->toBeTrue()
		->and($res['deps_traversal'])->toBeFalse()
		->and($res['deps_raw']['${PATH}'])->toBeTrue()
		->and($res['deps_raw']['thold'])->toBe('1.0')
		->and($res['caps'])->toBe('online_view:1')
		->and($res['compat']['compat'])->toBeTrue()
		->and($res['compat_bad']['compat'])->toBeFalse()
		->and($res['reg_plugins_php'])->toBeFalse()
		->and($res['reg_core_host'])->toBeFalse()
		->and($res['reg_mixed'])->not->toBeFalse()
		->and($res['reg_mixed_sql'][0][0])->toContain('REPLACE INTO plugin_realms')
		->and($res['reg_mixed_sql'][0][1])->toBe(['sample', 'sample_a.php,sample_b.php', 'Sample Mixed'])
		->and($res['reg_mixed_logs'])->toBe(["SECURITY: WARNING: Plugin 'sample' attempted to register reserved realm filename 'host.php'.  The file keeps its Cacti realm."])
		->and($res['reg_only_empty'])->toBeFalse()
		->and($res['realm_files']['host.php'])->toBe(3)
		->and($res['realm_files']['plugins.php'])->toBe(101)
		->and(isset($res['realm_files']['disabled_page.php']))->toBeFalse()
		->and($res['realm_files']['enabled_a.php'])->toBe(111)
		->and($res['realm_files']['enabled_b.php'])->toBe(112)
		->and($res['realms'][110])->toBe('Disabled Plugin')
		->and($res['load_logs'])->toBe([
			"SECURITY: WARNING: Plugin 'enabled_a' realm filename 'host.php' collides with an existing realm and was ignored.",
			"SECURITY: WARNING: Plugin 'enabled_b' realm filename 'enabled_a.php' collides with an existing realm and was ignored.",
		])
		->and($res['load_debounce'])->toBe([
			'realm_collision:enabled_a:host.php'      => 86400,
			'realm_collision:enabled_b:enabled_a.php' => 86400,
		])
		// the reserved core name is dropped from the stored row; a name another plugin owns is left alone
		->and($res['load_sql'])->toHaveCount(1)
		->and($res['load_sql'][0][0])->toContain('UPDATE plugin_realms')
		->and($res['load_sql'][0][1])->toBe(['enabled_a.php', 11])
		// a second load in the same window logs nothing new
		->and($res['logs_second'])->toBe($res['logs_first']);
});

test('lib/plugins.php fails closed on hook file validation and uses INI_SCANNER_RAW everywhere', function () use ($root) {
	$source = file_get_contents($root . '/lib/plugins.php');

	expect($source)->toContain("if (\$plugin_include === false || !is_file(\$plugin_include))")
		->and($source)->toContain("if (!api_plugin_callback_is_allowed(\$hdata['name'], \$function))")
		->and($source)->toContain("if (!api_plugin_callback_is_allowed(\$plugin_name, \$plugin_func))")
		->and(substr_count($source, 'parse_ini_file($file, true, INI_SCANNER_RAW)'))->toBe(3)
		->and($source)->not->toContain('parse_ini_file($file, true)');
});
