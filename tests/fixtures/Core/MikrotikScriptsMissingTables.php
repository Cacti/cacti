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

print json_encode(['passed' => 'mikrotik-scripts-missing-tables'], JSON_THROW_ON_ERROR) . "\n";
