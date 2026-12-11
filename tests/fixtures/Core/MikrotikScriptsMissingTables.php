<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';

/*
 * The MikroTik data query scripts read tables that only exist when the
 * mikrotik plugin is installed.  Without them every command must answer
 * without querying: no indexes, a zero index count and U for every value.
 */

function check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

function db_table_exists(string $table, bool $log = true, mixed $db_conn = false) : bool {
	return false;
}

$called_by_script_server = true;

$root = dirname(__DIR__, 3);

foreach (['wireless_aps', 'storage', 'health_sensors'] as $name) {
	require $root . '/scripts/ss_mikrotik_' . $name . '.php';

	$function = 'ss_mikrotik_' . $name;

	check($function(1, 'num_indexes') === '0', "$name counts no indexes");
	check($function(1, 'get', 'value', '1') === 'U', "$name returns U");
	check($function(1, 'index') === '', "$name lists no indexes");
	check($function(1, 'query', 'name') === '', "$name returns no query values");
}

/**
 * Run a script as a command line entry point: without $called_by_script_server,
 * in its own namespace so its functions do not clash with the ones loaded above,
 * with the cli_check.php include replaced by an assignment on the same line, so the
 * line numbers, and the coverage, map back to the script.
 */
function run_cli(string $root, string $name, array $argv) : string {
	$source = $root . '/scripts/ss_mikrotik_' . $name . '.php';
	$code   = preg_replace('/^<\?php\b/', '<?php namespace CactiMikrotikCli\\' . ucfirst(str_replace('_', '', $name)) . ';', file_get_contents($source), 1);
	$code   = preg_replace('/^(\s*)include\(__DIR__ \. \'\/\.\.\/include\/cli_check\.php\'\);$/m', '$1$cli_checked = true;', $code);

	$temporary = tempnam(sys_get_temp_dir(), 'cacti-mikrotik-cli-');
	file_put_contents($temporary, $code);
	$GLOBALS['cacti_fixture_source_map'][realpath($temporary)] = realpath($source);

	$_SERVER['argv'] = $argv;

	ob_start();

	try {
		require $temporary;
	} finally {
		$output = ob_get_clean();
		unlink($temporary);
	}

	return $output;
}

foreach (['wireless_aps', 'storage', 'health_sensors'] as $name) {
	check(run_cli($root, $name, ['ss_mikrotik_' . $name . '.php', '1', 'num_indexes']) === '0', "$name answers on the command line");
}

print json_encode(['passed' => 'mikrotik-scripts-missing-tables'], JSON_THROW_ON_ERROR) . "\n";
