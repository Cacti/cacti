<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * GHSA-967c-6qj7-q7rh: a |query_*| rrd_maximum token, substituted from an
 * attacker-influenced SNMP field value, could carry a newline into the rrdtool
 * 'create' command and inject an independent rrdtool-protocol command. The
 * choke point __rrd_execute() strips control characters from the assembled
 * command before it reaches the rrdtool pipe, closing both the RRD-create path
 * here and the sibling graph-render path (GHSA-hcj6-pmvx-fwgr).
 */

require_once dirname(__DIR__, 3) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 4) . '/lib/rrd.php';

/**
 * Run __rrd_execute() against a stand-in rrdtool process and return what the
 * process received on stdin (null when nothing was written) plus the return value.
 */
function rrd_execute_capture(string $command) : array {
	$capture = tempnam(sys_get_temp_dir(), 'rrdcap');
	$script  = 'IFS= read -r line; printf "%s" "$line" > ' . escapeshellarg($capture) . '; echo "OK u:0.00 s:0.00 r:0.00"';
	$proc    = proc_open(['sh', '-c', $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

	$process          = new stdClass();
	$process->process = $proc;
	$process->stdin   = $pipes[0];
	$process->stdout  = $pipes[1];
	$process->stderr  = $pipes[2];
	$process->alive   = true;

	$result   = __rrd_execute($command, false, RRDTOOL_OUTPUT_BOOLEAN, $process);
	$received = file_get_contents($capture);

	foreach ($pipes as $pipe) {
		if (is_resource($pipe)) {
			fclose($pipe);
		}
	}
	proc_close($proc);
	unlink($capture);

	return [$result, $received];
}

test('__rrd_execute strips control characters before executing', function () {
	[$result, $received] = rrd_execute_capture("create /rra/legit.rrd DS:ds:GAUGE:600:0:|query_x|\nfetch /rra/other.rrd AVERAGE");

	// the injected newline never reaches the pipe, so no second command is framed
	expect($result)->toBeTrue();
	expect($received)->toBe('create /rra/legit.rrd DS:ds:GAUGE:600:0:|query_x|fetch /rra/other.rrd AVERAGE');

	[$result, $received] = rrd_execute_capture("create /rra/a.rrd\r\n\x00info /rra/b.rrd");

	expect($result)->toBeTrue();
	expect($received)->toBe('create /rra/a.rrdinfo /rra/b.rrd');
});

test('rrd_strip_control_chars removes the control bytes that enable pipe injection', function () {
	$controls = '';

	for ($i = 0; $i <= 0x1f; $i++) {
		$controls .= chr($i);
	}
	$controls .= chr(0x7f);

	expect(rrd_strip_control_chars("a{$controls}b"))->toBe('ab');
	expect(rrd_strip_control_chars("x\r\ny\0z"))->toBe('xyz');
	expect(rrd_strip_control_chars('graph - DEF:a=/rra/x.rrd:ds:AVERAGE'))->toBe('graph - DEF:a=/rra/x.rrd:ds:AVERAGE');
});
