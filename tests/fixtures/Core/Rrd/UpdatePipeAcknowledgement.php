<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Run rrdtool_function_update() against a real RRDtool through the pipe a caller opens.
 * Usage: UpdatePipeAcknowledgement.php <write-only|acknowledged> <template> */
require __DIR__ . '/Runtime.php';

$pipe = false;

try {
	$rrd = cacti_rrd_runtime_create('user_rt_7.rrd', '--start 1700000000 --step 10 DS:traffic_in:GAUGE:600:0:U RRA:LAST:0.5:1:100');

	// poller_realtime.php opens its pipe with rrd_init(); the main poller asks for acknowledgements.
	$pipe = ($argv[1] ?? '') === 'acknowledged' ? rrd_init(false, true) : rrd_init(false);
	$updates = [$rrd => ['local_data_id' => 7, 'data_template_id' => 0, 'times' => [
		1700000010 => [$argv[2] ?? 'traffic_in' => 1],
		1700000020 => [$argv[2] ?? 'traffic_in' => 2],
		1700000030 => [$argv[2] ?? 'traffic_in' => 3],
	]]];
	$count = rrdtool_function_update($updates, $pipe, array(), $updated);
	rrd_close($pipe);
	$pipe = false;

	$last = array();
	exec(escapeshellarg($binary) . ' lastupdate ' . escapeshellarg($rrd), $last);

	echo json_encode([
		'count'      => $count,
		'updated'    => array_keys($updated[7] ?? array()),
		'lastupdate' => trim(end($last)),
		'log'        => cacti_rrd_runtime_log(),
	], JSON_THROW_ON_ERROR), "\n";
} finally {
	if ($pipe !== false) {
		rrd_close($pipe);
	}
}
