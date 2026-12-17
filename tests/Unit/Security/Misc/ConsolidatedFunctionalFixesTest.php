<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

function consolidatedFixesSource(string $path): string {
	$source = file_get_contents(dirname(__DIR__, 4) . '/' . $path);

	expect($source)->not->toBeFalse("$path must be readable");

	return $source;
}

test('database recovery and identifier handling retain the corrected connection', function (): void {
	$source = consolidatedFixesSource('lib/database.php');

	expect($source)->toContain('function db_check_reconnect(mixed &$db_conn = false')
		->and($source)->toContain('$db_conn = $cnn_id;')
		->and($source)->toContain('if (!$db_conn->inTransaction())')
		->and($source)->toContain("str_replace('`', '``', \$k)")
		->and($source)->toContain("VALUES(' . \$ek . ')'");
});

test('CSV export capacity follows the selected archive resolution', function (): void {
	$source = consolidatedFixesSource('lib/rrd.php');
	$start  = 0;
	$end    = 90 * 24 * 60 * 60;
	$step   = 300;

	expect(max(10000, (int) ceil(abs($end - $start) / $step) + 10))->toBe(25930)
		->and($source)->toContain('$export_rows = (int) ceil(abs($graph_end - $graph_start) / $export_step) + 10;')
		->and($source)->toContain("'--maxrows=' . max(10000, \$export_rows)");
});

test('automation host offsets carry across every IPv4 octet', function (): void {
	$source = consolidatedFixesSource('lib/api_automation.php');
	$offset = static fn (string $start, int $count): string|false => long2ip((int) ip2long($start) + $count);

	expect($offset('10.1.255.255', 1))->toBe('10.2.0.0')
		->and($offset('10.255.255.255', 1))->toBe('11.0.0.0')
		->and($source)->toContain('return long2ip($base + $count);');
});

test('single-value lm-sensors reads use query-path scaling', function (): void {
	$source = consolidatedFixesSource('scripts/ss_netsnmp_lmsensors.php');

	expect($source)->toContain("if (\$sensor_type == 'voltage' || \$sensor_type == 'temperature')")
		->and($source)->toContain('$snmp_test = $snmp_test / 1000;')
		->and(42000 / 1000)->toBe(42);
});

test('theme validation marks the configured theme valid', function (): void {
	$source = consolidatedFixesSource('lib/functions.php');
	$probe  = strpos($source, "\$theme = read_config_option('selected_theme', true);\n\n\t\tif (cacti_is_theme_name(\$theme)) {");

	expect($probe)->not->toBeFalse()
		->and(strpos($source, '$valid = true;', $probe))->not->toBeFalse();
});

test('automation sorting accepts query aliases', function (): void {
	$source = consolidatedFixesSource('lib/api_automation.php');

	expect($source)->toContain("static \$aliases = ['site_name', 'host_template_name'];")
		->and($source)->toContain('in_array($column, $aliases, true)');
});

test('automation filters bind the selected values and columns', function (): void {
	$devices = consolidatedFixesSource('automation_devices.php');
	$html    = consolidatedFixesSource('lib/html.php');

	expect($devices)->toContain("'os = ?'")
		->and($devices)->toContain('$sql_params[] = $os;')
		->and($html)->toContain("'h.host_template_id = ' . grv('host_template_id')")
		->and($html)->not->toContain("'h.location = ' . grv('host_template_id')");
});

test('remote host listing applies hostname and description filters', function (): void {
	$source = consolidatedFixesSource('api/include/db_functions.php');

	expect($source)->toContain('hostname LIKE ?')
		->and($source)->toContain('description LIKE ?')
		->and($source)->toContain("\$values[]     = '%' . \$params['hostname'] . '%';")
		->and($source)->toContain("\$values[]     = '%' . \$params['description'] . '%';");
});

test('direct collector address authorization precedes hostname availability', function (): void {
	$source = consolidatedFixesSource('remote_agent.php');
	$direct = strpos($source, 'if ($direct_match) {');
	$empty  = strpos($source, 'if (!cacti_sizeof($allowed_hostnames)) {');

	expect($direct)->not->toBeFalse()
		->and($empty)->not->toBeFalse()
		->and($direct)->toBeLessThan($empty);
});

test('cactid passes a writable reconnect handle', function (): void {
	$source = consolidatedFixesSource('cactid.php');

	expect($source)->toContain('$reconnect_conn = false;')
		->and($source)->toContain('db_check_reconnect($reconnect_conn, $logrecon);');
});
