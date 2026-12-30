<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// Runs the real host_export() over a device list and checks the CSV it writes.

namespace CactiHostExportCsvFixture;

use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';

$GLOBALS['cacti_fixture_contract'] = [
	'name'      => 'host-export-csv', 'complete' => false, 'assertions' => 0,
	'producers' => ['tests/fixtures/Core/HostExportCsv.php', 'tests/Helpers/FixtureCoverage.php', 'tests/Helpers/RequestCoverage.php'],
];

// Any notice, warning or deprecation (such as fputcsv() without an escape argument on PHP 8.4) is a failure.
set_error_handler(static function (int $number, string $message) : bool {
	throw new RuntimeException('PHP reported: ' . $message);
});

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function draw_hosts_filter(bool $render = false) : void {
	$GLOBALS['trace']['filter'] = $render;
}

// The user has no device restrictions.
function host_denied_devices(array $host_ids) : array {
	return [];
}

function get_device_records(int &$total_rows, int $rows) : mixed {
	$GLOBALS['trace']['rows'] = $rows;
	$total_rows               = cacti_sizeof($GLOBALS['devices']);

	return $GLOBALS['devices'];
}

function header(string $value) : void {
	$GLOBALS['trace']['headers'][] = $value;
}

function check(bool $condition, string $label) : void {
	if (!$condition) {
		throw new RuntimeException('Failed: ' . $label);
	}

	$GLOBALS['cacti_fixture_contract']['assertions']++;
}

// Run the export for a device list and return the CSV it wrote.
function export(array $devices) : string {
	$GLOBALS['devices'] = $devices;
	$GLOBALS['trace']   = [];

	ob_start();

	try {
		host_export();
	} finally {
		$csv = (string) ob_get_clean();
	}

	return $csv;
}

\cacti_fixture_source_function($root . '/host.php', 'host_export', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_csv_needs_formula_guard', __NAMESPACE__);

$secrets = ['community-s3cret', 'auth-s3cret', 'priv-s3cret'];

$devices = [
	[
		'id'                   => 1,
		'description'          => 'Core Router',
		'hostname'             => '192.0.2.1',
		'snmp_community'       => $secrets[0],
		'snmp_version'         => 3,
		'snmp_username'        => 'monitor',
		'snmp_password'        => $secrets[1],
		'snmp_auth_protocol'   => 'SHA',
		'snmp_priv_passphrase' => $secrets[2],
		'snmp_priv_protocol'   => 'AES',
		'notes'                => "rack 4\nrow 2",
	],
	[
		'id'                   => 2,
		'description'          => '=HYPERLINK("x")',
		'hostname'             => 'edge, "east"',
		'snmp_community'       => $secrets[0],
		'snmp_version'         => 2,
		'snmp_username'        => '',
		'snmp_password'        => $secrets[1],
		'snmp_auth_protocol'   => '',
		'snmp_priv_passphrase' => $secrets[2],
		'snmp_priv_protocol'   => '',
		'notes'                => '-1.5',
	],
];

$csv = export($devices);

// The export asks for every device and downloads the result as a CSV attachment.
check($GLOBALS['trace']['filter'] === false && $GLOBALS['trace']['rows'] === 9999999, 'the export reads every device without drawing the filter');
check($GLOBALS['trace']['headers'][0] === 'Content-type: application/excel', 'the export is sent as a spreadsheet');
check(str_starts_with($GLOBALS['trace']['headers'][1], 'Content-Disposition: attachment; filename=cacti-devices-'), 'the export is a CSV attachment');

// The SNMP community, auth password and privacy passphrase are not exported, as a column or a value.
foreach ($secrets as $secret) {
	check(!str_contains($csv, $secret), 'the CSV does not contain the SNMP secret ' . $secret);
}

foreach (['snmp_community', 'snmp_password', 'snmp_priv_passphrase'] as $column) {
	check(!str_contains($csv, $column), 'the CSV has no ' . $column . ' column');
}

// Every other column keeps its name, order and value.
$expected = 'id,description,hostname,snmp_version,snmp_username,snmp_auth_protocol,snmp_priv_protocol,notes' . "\n"
	. '1,"Core Router",192.0.2.1,3,monitor,SHA,AES,"rack 4 row 2"' . "\n"
	. '2,"\'=HYPERLINK(""x"")","edge, ""east""",2,,,,-1.5' . "\n";

check($csv === $expected, 'the CSV keeps the other columns, flattens newlines and guards formulas: ' . var_export($csv, true));

// A backslash before a quote does not end the quoted field early: read back
// as RFC 4180, the record keeps one cell per column and the value round-trips.
$tricky          = $devices[0];
$tricky['notes'] = 'x\\",=1+1,"';
$lines           = explode("\n", trim(export([$tricky])));
$header          = str_getcsv($lines[0], ',', '"', '');
$record          = str_getcsv($lines[1], ',', '"', '');

check(count($lines) === 2 && count($record) === count($header), 'a backslash before a quote keeps the record in one row of ' . count($header) . ' cells: ' . var_export($lines, true));
check(end($record) === $tricky['notes'], 'the value round-trips unchanged: ' . var_export(end($record), true));

// No devices writes an empty file rather than a header row.
check(export([]) === '', 'an empty device list exports an empty file');

$GLOBALS['cacti_fixture_contract']['complete'] = true;

print "Host export CSV fixture passed\n";
