<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 */

/*
 * Run cli/config_as_code.php with the real include/cli_check.php and
 * include/global.php, in the global scope as PHP runs the script itself.
 *
 *   php ConfigAsCodeBootstrap.php --action=import --file=x.json --apply
 *
 * ConfigAsCodeCli.php replaces the start-up, so it cannot show a variable that
 * the start-up overwrites or a library that nothing loads. Here only the
 * database is replaced, by sqlite tables that are connected after the start-up.
 * --seeded adds a data input method first. The rows that are stored at the end
 * are written to the error output.
 */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';

function config_as_code_bootstrap_connect() : void {
	require_once dirname(__DIR__, 2) . '/Unit/Core/Templates/TemplateExchangeFixture.php';
	require_once __DIR__ . '/ConfigAsCodeTables.php';

	$conn = new TemplateExchangePDO();

	template_exchange_wire($conn);
	config_as_code_test_seed($conn);
	$conn->exec("INSERT INTO data_source_profiles (id, hash, name, \"default\") VALUES (1, 'p1', 'Default', 'on')");

	if (in_array('--seeded', $_SERVER['argv'], true)) {
		config_as_code_test_data_input($conn);
	}

	register_shutdown_function(static function () use ($conn) : void {
		fwrite(STDERR, 'stored: ' . json_encode(config_as_code_test_dump_data_input($conn)) . "\n");
	});
}

$fixture_root   = dirname(__DIR__, 3);
$fixture_line   = "require(__DIR__ . '/../include/cli_check.php');";
$fixture_source = (string) file_get_contents($fixture_root . '/cli/config_as_code.php');

if (substr_count($fixture_source, $fixture_line) !== 1) {
	throw new RuntimeException('cli/config_as_code.php no longer has the line this fixture extends');
}

$fixture_script = tempnam(sys_get_temp_dir(), 'config-as-code-cli-');

file_put_contents($fixture_script, str_replace($fixture_line,
	'require(' . var_export($fixture_root . '/include/cli_check.php', true) . '); config_as_code_bootstrap_connect();', $fixture_source));

register_shutdown_function(static function () use ($fixture_script) : void {
	unlink($fixture_script);
});

require $fixture_script;
