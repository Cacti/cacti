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
 * Probe for the Data Input whitelist checks in lib/template.php and lib/utility.php.
 * CACTI_WHITELIST is a constant and graph_template_whitelist_check() and
 * data_input_whitelist_check() cache the file in a static, so each whitelist
 * state runs in its own process.  Prints the graph creation, Data Input page
 * and poller cache verdicts as JSON.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Unit/Core/Templates/TemplateExchangeFixture.php';
require_once dirname(__DIR__, 3) . '/lib/template.php';
require_once dirname(__DIR__, 3) . '/lib/utility.php';

const PROBE_HASH    = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const PROBE_COMMAND = 'perl <path_cacti>/scripts/ping.pl <hostname>';

$mode = $argv[1] ?? '';
$file = tempnam(sys_get_temp_dir(), 'cacti-whitelist-');

$contents = [
	'empty'    => '',
	'garbage'  => '{not json',
	'scalar'   => '5',
	'valid'    => json_encode([PROBE_HASH => PROBE_COMMAND]),
	'mismatch' => json_encode([PROBE_HASH => PROBE_COMMAND . ' --changed']),
];

if (isset($contents[$mode])) {
	file_put_contents($file, $contents[$mode]);
} else {
	unlink($file);
}

if ($mode !== 'unset') {
	define('CACTI_WHITELIST', $file);
}

// Graph template N collects through Data Input N.  Data Input 1 runs a command,
// 2 is SNMP, 3 and 4 are the indexed script query types, whose input string is
// empty because the query XML holds the command, and 5 is an SNMP query.
$conn = new TemplateExchangePDO();
$conn->exec('CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, graph_template_id INTEGER, local_graph_id INTEGER, task_item_id INTEGER)');
$conn->exec('CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY, data_template_id INTEGER)');
$conn->exec('CREATE TABLE data_template_data (id INTEGER PRIMARY KEY, data_template_id INTEGER, data_input_id INTEGER)');
$conn->exec('CREATE TABLE data_input (id INTEGER PRIMARY KEY, hash TEXT, name TEXT, input_string TEXT, type_id INTEGER)');

foreach ([1, 2, 3, 4, 5] as $id) {
	$conn->exec("INSERT INTO graph_templates_item VALUES ($id, $id, 0, $id)");
	$conn->exec("INSERT INTO data_template_rrd VALUES ($id, $id)");
	$conn->exec("INSERT INTO data_template_data VALUES ($id, $id, $id)");
}

$conn->exec("INSERT INTO data_input VALUES (1, '" . PROBE_HASH . "', 'Ping', '" . PROBE_COMMAND . "', " . DATA_INPUT_TYPE_SCRIPT . ')');
$conn->exec("INSERT INTO data_input VALUES (2, 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', 'Get SNMP Data', '', " . DATA_INPUT_TYPE_SNMP . ')');
$conn->exec("INSERT INTO data_input VALUES (3, 'cccccccccccccccccccccccccccccccc', 'Get Script Data (Indexed)', '', " . DATA_INPUT_TYPE_SCRIPT_QUERY . ')');
$conn->exec("INSERT INTO data_input VALUES (4, 'dddddddddddddddddddddddddddddddd', 'Get Script Server Data (Indexed)', '', " . DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER . ')');
$conn->exec("INSERT INTO data_input VALUES (5, 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee', 'Get SNMP Data (Indexed)', '', " . DATA_INPUT_TYPE_SNMP_QUERY . ')');
template_exchange_wire($conn);

$log = template_exchange_capture_log(function () use (&$verdict) : void {
	$verdict = [
		'graph'          => graph_template_whitelist_check(1),
		'data_input'     => verify_data_input_whitelist(PROBE_HASH, PROBE_COMMAND),
		'repeat'         => graph_template_whitelist_check(1),
		'poller'         => [data_input_whitelist_check(1), data_input_whitelist_check(1)],
		'poller_snmp'    => [data_input_whitelist_check(2), data_input_whitelist_check(5)],
		'poller_indexed' => [data_input_whitelist_check(3), data_input_whitelist_check(4)],
		'graph_snmp'     => graph_template_whitelist_check(2) && graph_template_whitelist_check(5),
		'graph_indexed'  => [graph_template_whitelist_check(3), graph_template_whitelist_check(4)],
	];
});

// graph creation reads the file once per process, so it reports a bad file once
$verdict['parse_errors'] = substr_count($log, 'Failed to parse input whitelist file');

// a refused Data Input is reported once per process, however often it is checked
$verdict['refused_warnings'] = substr_count($log, 'failing validation check');

// the poller cache reports an unusable file once, however many items it checks
$verdict['poller_errors'] = substr_count($log, 'php cli/input_whitelist.php --update');

if (file_exists($file)) {
	unlink($file);
}

print json_encode($verdict);
