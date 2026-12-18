<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Run rrd_rra_delete() and rrd_rra_clone() against a real RRDtool.
 * Usage: RraDumpRestore.php <delete|clone>[-refused|-slow|-unwritable][-debug] */
require __DIR__ . '/Runtime.php';

function rrdInfoRras(string $binary, string $rrd) : array {
	exec(escapeshellarg($binary) . ' info ' . escapeshellarg($rrd), $lines);

	return array_values(array_map(static function ($line) {
		return trim(substr($line, strpos($line, '=') + 1));
	}, array_unique(preg_grep('/^rra\[\d+\]\.cf = /', $lines))));
}

$rrd    = cacti_rrd_runtime_create('x.rrd', '--start 1700000000 --step 10 DS:traffic_in:GAUGE:600:0:U RRA:AVERAGE:0.5:1:100 RRA:MAX:0.5:1:50');
$mode   = $argv[1] ?? '';
$before = hash_file('sha256', $rrd);

// a stand-in RRDtool that passes every command on, except that it refuses or delays a restore
$restore = array('-refused' => "echo 'ERROR: restore refused'", '-slow' => 'sleep 33; printf \'%s\n\' "$line" | ' . escapeshellarg($binary) . ' -');

foreach ($restore as $suffix => $action) {
	if (str_contains($mode, $suffix)) {
		$config['config_options_array']['path_rrdtool'] = cacti_rrd_runtime_script('rrdtool', "while IFS= read -r line; do\n\tcase \"\$line\" in\n\t\t*restore*) $action ;;\n\t\tquit*) exit 0 ;;\n\t\t*) printf '%s\\n' \"\$line\" | " . escapeshellarg($binary) . " - ;;\n\tesac\ndone\n");
	}
}

if (str_contains($mode, '-unwritable')) {
	// the poller user can read the RRDfile but not replace it
	chmod($rrd, 0400);
}

// with the debug switch on, the changed XML and each change are printed instead of restored
$debug = str_ends_with($mode, '-debug');
ob_start();

if (str_starts_with($mode, 'delete')) {
	$result = rrd_rra_delete(array($rrd), array(array('cf' => 'MAX', 'pdp_per_row' => 1, 'xff' => 0.5, 'rows' => 50)), $debug);
} else {
	$result = rrd_rra_clone(array($rrd), 'MIN', array(array('cf' => 'AVERAGE', 'pdp_per_row' => 1, 'xff' => 0.5, 'rows' => 100)), $debug);
}

$printed = ob_get_clean();

echo json_encode([
	'result'  => $result,
	'printed' => $printed,
	'file'    => $rrd,
	'rras'    => rrdInfoRras($binary, $rrd),
	'xml'     => is_file($rrd . '.xml'),
	'changed' => hash_file('sha256', $rrd) !== $before,
	'log'     => cacti_rrd_runtime_log(),
], JSON_THROW_ON_ERROR), "\n";
