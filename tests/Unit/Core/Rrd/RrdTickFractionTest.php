<?php
// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.

/*
 * A TICK item's value is its fraction of the y-axis. The column defaults to an
 * empty string and the item editor does not require it. RRDtool 1.7 rejects an
 * empty fraction field, so an unset value falls back to RRDtool's documented
 * default of 0.1.
 */

/** Run the compiled production TICK case in an isolated process. */
function rrd_tick_fraction_fixture() : array {
	$fixture = dirname(__DIR__, 3) . '/Fixtures/Core/Rrd/TickFraction.php';
	exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg($fixture), $output, $status);
	expect($status)->toBe(0);

	return json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR);
}

test('the graph command builds each TICK through the checked fraction', function () : void {
	expect(rrd_tick_fraction_fixture())->toBe([
		'blank'    => "TICK:a#FF0000:0.1:'  Ticks'",
		'half'     => "TICK:a#FF0000:0.5:'  Ticks'",
		'zero'     => "TICK:a#FF0000:0:'  Ticks'",
		'negative' => "TICK:a#FF0000:-0.25:'  Ticks'",
		'command'  => "TICK:a#FF0000:0.1:'  Ticks'",
		'nolegend' => "TICK:a#FF0000:0.5:''",
	]);
});

test('the graph command leaves the TICK legend to RRDtool 1.10 and later', function () : void {
	$fixture = dirname(__DIR__, 3) . '/Fixtures/Core/Rrd/TickFraction.php';
	exec('CACTI_TICK_RRDTOOL_VERSION=1.10.0 ' . escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg($fixture), $output, $status);
	expect($status)->toBe(0);

	expect(json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR)['half'])->toBe("TICK:a#FF0000:0.5:'Ticks'");
});

test('RRDtool renders every TICK the graph command builds', function () : void {
	$rrdtool = getenv('RRDTOOL_BINARY') ?: trim((string) shell_exec('command -v rrdtool'));

	$ticks = rrd_tick_fraction_fixture();
	$rrd   = tempnam(sys_get_temp_dir(), 'cacti-tick-') . '.rrd';
	$end   = time() - time() % 60;

	try {
		exec(escapeshellarg($rrdtool) . ' create ' . escapeshellarg($rrd) . ' --start ' . ($end - 600) . ' --step 60 DS:a:GAUGE:120:0:U RRA:AVERAGE:0.5:1:20', $ignored, $status);
		expect($status)->toBe(0);

		foreach ($ticks as $name => $tick) {
			// The legend is quoted for the shell exactly as Cacti runs it.
			$command = escapeshellarg($rrdtool) . ' graph /dev/null --start ' . ($end - 600) . ' --end ' . $end
				. ' DEF:a=' . escapeshellarg($rrd) . ':a:AVERAGE ' . $tick . ' 2>&1';
			$result = [];
			exec($command, $result, $status);
			expect($status)->toBe(0, $name . ': ' . implode("\n", $result));
		}
	} finally {
		@unlink($rrd);
		@unlink(substr($rrd, 0, -4));
	}
})->skip(fn () => !is_executable(getenv('RRDTOOL_BINARY') ?: trim((string) shell_exec('command -v rrdtool'))), 'RRDtool is not installed');
