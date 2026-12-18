<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Run RRDtool commands through __rrd_execute() whose output is not wanted, or whose pipe has died.
 * Usage: OneOffCommands.php <discard <count>|restart-failure|restart-exhausted> */
require __DIR__ . '/Runtime.php';

function openDescriptors() : array {
	return array_values(array_diff(scandir('/proc/self/fd'), array('.', '..')));
}

function childProcesses() : int {
	exec('ps -o pid= --ppid ' . getmypid(), $children);

	// the ps run itself is a child while it is counted
	return max(0, count($children) - 1);
}

/* A pipe to a process that has already ended, so every write to it fails. */
function deadPipe() {
	$pipe = popen('exit 0', 'w');

	while (@fwrite($pipe, "\n") !== false) {
		usleep(10000);
	}

	return $pipe;
}

/* Lines a stand-in RRDtool appended to a file in the private directory. */
function recorded(string $name) : array {
	global $directory;

	return is_file($directory . '/' . $name) ? file($directory . '/' . $name, FILE_IGNORE_NEW_LINES) : array();
}

$verdict = array();

switch ($argv[1] ?? '') {
case 'discard':
	// a dump of this file is larger than a pipe buffer, so RRDtool is still writing when the caller stops reading
	$rrd = cacti_rrd_runtime_create('x.rrd', '--start 1700000000 --step 10 DS:traffic_in:GAUGE:600:0:U RRA:AVERAGE:0.5:1:20000');

	// the stand-in passes the real RRDtool output on and records whether all of it could be delivered
	$config['config_options_array']['path_rrdtool'] = cacti_rrd_runtime_script('rrdtool', escapeshellarg($binary) . ' "$@" | { cat; echo $? >> ' . escapeshellarg($directory . '/status') . "; }\n");

	$descriptors = openDescriptors();
	$results     = array();

	for ($run = 0; $run < (int) ($argv[2] ?? 1); $run++) {
		$results[] = __rrd_execute('dump ' . $rrd, false, RRDTOOL_OUTPUT_NULL);
		$results[] = __rrd_execute('info ' . $rrd, false, RRDTOOL_OUTPUT_NULL);
	}

	$verdict = array(
		'results'     => array_values(array_unique($results, SORT_REGULAR)),
		'descriptors' => count(openDescriptors()) - count($descriptors),
		'children'    => childProcesses(),
		'statuses'    => array_values(array_unique(recorded('status'))),
	);

	break;
case 'restart-failure':
	$pipe = deadPipe();

	// leave no descriptor free once the dead pipe is closed, so a new RRDtool process cannot get its pipe
	$fds = openDescriptors();
	posix_setrlimit(POSIX_RLIMIT_NOFILE, max(array_map('intval', $fds)) + 16, posix_getrlimit()['hard openfiles']);
	$fillers = array();

	while (($filler = @fopen('/dev/null', 'r')) !== false) {
		$fillers[] = $filler;
	}

	// the crash notice cannot be written without a descriptor, so only the later notice is asserted
	$result = __rrd_execute('update x.rrd N:1', false, RRDTOOL_OUTPUT_NULL, $pipe);

	array_map('fclose', $fillers);

	$verdict = array('result' => $result, 'log' => cacti_rrd_runtime_log());

	break;
case 'restart-exhausted':
	// every RRDtool started again ends before it reads the command, which is larger than a pipe buffer
	$config['config_options_array']['path_rrdtool'] = cacti_rrd_runtime_script('rrdtool', 'echo started >> ' . escapeshellarg($directory . '/starts') . "\n");

	$descriptors = openDescriptors();
	$result      = __rrd_execute('update ' . $directory . '/x.rrd ' . str_repeat('N:1 ', 20000), false, RRDTOOL_OUTPUT_RETURN_STDERR, deadPipe());

	$verdict = array(
		'result'      => $result,
		'starts'      => count(recorded('starts')),
		'descriptors' => count(openDescriptors()) - count($descriptors),
		'children'    => childProcesses(),
		'log'         => cacti_rrd_runtime_log(),
	);

	break;
}

echo json_encode($verdict, JSON_THROW_ON_ERROR), "\n";
