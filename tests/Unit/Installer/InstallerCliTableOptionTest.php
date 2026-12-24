<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace InstallerCliTableOptionTest;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

function log_install_high($section, $text, $background = false) {
}

if (!function_exists(__NAMESPACE__ . '\\set_install_multioption')) {
	$cli = dirname(__DIR__, 3) . '/cli/install_cacti.php';
	\cacti_fixture_source_function($cli, 'set_install_option', __NAMESPACE__);
	\cacti_fixture_source_function($cli, 'set_install_multioption', __NAMESPACE__);
}

test('--table stores the selection under the key setTables() reads', function () {
	/*
	 * setTables() looks up chk_table_<name>. With an empty prefix the CLI stored
	 * the bare table name, so --table=plugin_config:1 was accepted and then
	 * ignored: the table was listed as found but never converted.
	 */
	$cli     = file_get_contents(dirname(__DIR__, 3) . '/cli/install_cacti.php');
	$options = [];

	preg_match('/case \'--table\':\s*set_install_multioption\(\$options, \'Tables\', \'Table\', \$value, \'([^\']*)\'\);/', $cli, $call);
	expect($call)->toHaveCount(2);

	set_install_multioption($options, 'Tables', 'Table', 'plugin_config:1', $call[1]);

	expect($options['Tables'])->toBe(['chk_table_plugin_config' => '1']);
});
