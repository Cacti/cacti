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
 * The Install link on Plugin Management posts a full page. When the dependency
 * check refuses the install, the redirect has to name the full page: a
 * header=false target is only the page fragment, shown without menu or styles.
 */

$libPluginsPath = __DIR__ . '/../../lib/plugins.php';
$pluginsPath    = __DIR__ . '/../../plugins.php';

test('a refused plugin install redirects to the full Plugin Management page', function () use ($libPluginsPath) {
	$source = file_get_contents($libPluginsPath);

	$fn_pos   = strpos($source, 'function api_plugin_install(');
	$fail_pos = strpos($source, "raise_message('dependency_check'", $fn_pos);
	$exit_pos = strpos($source, 'exit;', $fail_pos);

	expect($fn_pos)->not->toBeFalse();
	expect($fail_pos)->not->toBeFalse();
	expect($exit_pos)->not->toBeFalse();

	$branch = substr($source, $fail_pos, $exit_pos - $fail_pos);

	expect($branch)->toContain("header('Location: plugins.php');");
	expect($branch)->not->toContain('header=false');
});

test('the Install link is a full page POST action', function () use ($pluginsPath) {
	$source = file_get_contents($pluginsPath);

	expect(preg_match("/<a data-full-page='true' href='[^\\n]*plugins\\.php\\?mode=install&id=[^\\n]*class='piinstall linkEditMain cactiPostAction'/", $source))->toBe(1);
});
