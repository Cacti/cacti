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
 * Issue #9368. boost_poller_on_demand() stages device-collected samples into
 * poller_output_boost. Those values (output, and the data-source name rrd_name)
 * originate from a monitored device's SNMP/script data-query result and so are
 * attacker-influenced. The staged INSERT must quote them with db_qstr() so a
 * value that legitimately contains a single quote is stored as a literal and
 * cannot change the shape of the statement.
 *
 * This test drives the real staging path: it extracts and eval's the actual
 * boost_poller_on_demand() body and the real db_qstr() implementation, stubs
 * only the DB/config helpers so the statement the poller would send is
 * captured, feeds it a sample whose value carries a single quote, and asserts
 * on the captured statement. It does not scan source text.
 */

function _run_boost_on_demand(array $results): array {
	$boostFile  = var_export(dirname(__DIR__, 3) . '/lib/boost.php', true);
	$dbFile     = var_export(dirname(__DIR__, 3) . '/lib/database.php', true);
	$resultsB64 = var_export(base64_encode(json_encode($results)), true);

	$runner = sys_get_temp_dir() . '/cacti-boost-qstr-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.php';

	file_put_contents($runner, <<<PHP
<?php
\$GLOBALS['captured'] = array();

/* minimal stubs so the extracted function reaches its VALUES build and we can
 * capture the exact statement it hands to the database */
function read_config_option(\$name, \$force = false) {
	if (\$name === 'boost_rrd_update_enable') return 'on';
	if (\$name === 'boost_redirect')          return 'off';
	return '';
}
function set_config_option(\$name, \$value) {}
function boost_check_correct_enabled() { return true; }
function db_fetch_row(\$sql, \$log = true, \$conn = false) { return array('Value' => '16777216'); }
function db_execute(\$sql, \$log = true, \$conn = false) { \$GLOBALS['captured'][] = \$sql; return true; }
function cacti_sizeof(\$a) { return is_array(\$a) || \$a instanceof Countable ? count(\$a) : 0; }
function cacti_log(\$m, \$o = false, \$f = '') {}
function boost_error_handler(\$a = 0, \$b = '', \$c = '', \$d = 0) { return true; }

\$boost = file_get_contents($boostFile);
if (!preg_match('/^function boost_poller_on_demand\\(.*?^\\}/ms', \$boost, \$m)) {
	fwrite(STDERR, 'could not extract boost_poller_on_demand'); exit(2);
}
eval(\$m[0]);

/* use the real escaping routine, not a hand-rolled copy */
\$db = file_get_contents($dbFile);
if (!preg_match('/^function db_qstr\\(.*?^\\}/ms', \$db, \$dm)) {
	fwrite(STDERR, 'could not extract db_qstr'); exit(3);
}
eval(\$dm[0]);

\$GLOBALS['config'] = array('poller_id' => 1, 'connection' => 'offline');
global \$config;
\$config = \$GLOBALS['config'];

\$results = json_decode(base64_decode($resultsB64), true);
boost_poller_on_demand(\$results);

error_reporting(0);
print json_encode(array(
	'sql'      => \$GLOBALS['captured'],
	'qstr'     => array_map('db_qstr', array_column(\$results, 'output')),
	'qstr_rrd' => array_map('db_qstr', array_column(\$results, 'rrd_name')),
));
PHP);

	$output = array();
	$exit   = 0;
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner) . ' 2>&1', $output, $exit);
	@unlink($runner);

	$raw  = implode("\n", $output);
	expect($exit)->toBe(0, $raw);

	$data = json_decode($raw, true);
	expect($data)->toBeArray($raw);

	return $data;
}

test('boost staging escapes an output value that contains a single quote (#9368)', function (): void {
	$marker = "U'INJ"; /* benign: a legitimate value with an embedded quote */

	$data = _run_boost_on_demand(array(
		array('local_data_id' => 99901, 'rrd_name' => 'traffic_in', 'time' => '2026-12-07 00:00:00', 'output' => $marker),
	));

	expect($data['sql'])->toHaveCount(1);
	$sql = $data['sql'][0];

	/* the output literal is the real db_qstr() rendering of the value ... */
	expect($sql)->toContain($data['qstr'][0]);

	/* ... and the raw, unescaped break-out form is absent */
	expect($sql)->not->toContain(",'" . $marker . "')");
});

test('boost staging escapes an rrd_name that contains a single quote (#9368, defensive)', function (): void {
	$marker = "ds'X";

	$data = _run_boost_on_demand(array(
		array('local_data_id' => 99902, 'rrd_name' => $marker, 'time' => '2026-12-07 00:00:01', 'output' => '1.5'),
	));

	expect($data['sql'])->toHaveCount(1);
	$sql = $data['sql'][0];

	expect($sql)->toContain($data['qstr_rrd'][0]);
	expect($sql)->not->toContain(",'" . $marker . "',");
});

test('boost staging still builds a well-formed insert for normal and empty output', function (): void {
	$data = _run_boost_on_demand(array(
		array('local_data_id' => 99903, 'rrd_name' => 'traffic_in',  'time' => '2026-12-07 00:00:02', 'output' => '12345'),
		array('local_data_id' => 99904, 'rrd_name' => 'traffic_out', 'time' => '2026-12-07 00:00:03', 'output' => ''),
	));

	expect($data['sql'])->toHaveCount(1);
	$sql = $data['sql'][0];

	expect($sql)->toStartWith('INSERT INTO poller_output_boost');
	expect(substr_count($sql, "('999"))->toBe(2);   /* both rows present in one statement */
	expect($sql)->toContain("'12345'");              /* normal numeric value preserved */
	expect($sql)->toContain($data['qstr'][1]);       /* empty output -> empty quoted literal, not a dropped column */
});
