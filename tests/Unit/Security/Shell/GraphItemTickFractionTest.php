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
 * A TICK item's value is its fraction of the y-axis. The column defaults to an
 * empty string and the item editor does not require it. RRDtool 1.7 rejects an
 * empty fraction field, and a float cast would draw zero-length ticks, so an
 * unset value falls back to RRDtool's documented default of 0.1.
 *
 * Before RRDtool 1.10 the coloured legend box covers the first character of a
 * TICK legend, so Cacti indents the legend by two spaces for those releases.
 */

require_once dirname(__DIR__, 4) . '/lib/rrd.php';

test('a numeric fraction is kept', function ($value, $fraction) {
	expect(rrd_graph_item_tick_fraction($value))->toBe($fraction);
})->with(array(
	'half'     => array('0.5', ':0.5'),
	'zero'     => array('0', ':0'),
	'negative' => array('-0.25', ':-0.25'),
));

test('an unset or unusable fraction uses the RRDtool default', function ($value) {
	expect(rrd_graph_item_tick_fraction($value))->toBe(':0.1');
})->with(array(
	'empty'        => array(''),
	'null'         => array(null),
	'command text' => array('0.5:DEF:x=/etc/passwd:a:AVERAGE'),
));

test('the graph command builds each TICK through the checked fraction', function () {
	$fixture = dirname(__DIR__, 4) . '/tests/fixtures/Core/Rrd/TickFraction.php';
	exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg($fixture), $output, $status);
	expect($status)->toBe(0);

	expect(json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR))->toBe(array(
		'blank'    => "TICK:a#FF0000:0.1:'  Ticks'",
		'half'     => "TICK:a#FF0000:0.5:'  Ticks'",
		'zero'     => "TICK:a#FF0000:0:'  Ticks'",
		'negative' => "TICK:a#FF0000:-0.25:'  Ticks'",
		'command'  => "TICK:a#FF0000:0.1:'  Ticks'",
	));
});

test('the graph command leaves the TICK legend to RRDtool 1.10 and later', function () {
	$fixture = dirname(__DIR__, 4) . '/tests/fixtures/Core/Rrd/TickFraction.php';
	exec('CACTI_TICK_RRDTOOL_VERSION=1.10.0 ' . escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg($fixture), $output, $status);
	expect($status)->toBe(0);

	expect(json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR)['half'])->toBe("TICK:a#FF0000:0.5:'Ticks'");
});

test('a TICK legend is indented for the legend box before RRDtool 1.10', function ($version, $legend) {
	expect(rrd_graph_item_tick_legend('On Battery', $version))->toBe($legend);
})->with(array(
	'1.7.2'  => array('1.7.2', '  On Battery'),
	'1.9.0'  => array('1.9.0', '  On Battery'),
	'1.10.0' => array('1.10.0', 'On Battery'),
	'1.11.0' => array('1.11.0', 'On Battery'),
));

test('an empty TICK legend is not indented', function ($legend) {
	expect(rrd_graph_item_tick_legend($legend, '1.7.2'))->toBe('');
})->with(array(
	'empty' => array(''),
	'null'  => array(null),
));

test('RRDtool renders every TICK the graph command builds', function () {
	$rrdtool = getenv('RRDTOOL_BINARY') ?: trim((string) shell_exec('command -v rrdtool'));

	if ($rrdtool === '' || !is_executable($rrdtool)) {
		$this->markTestSkipped('RRDtool is not installed');
	}

	$fixture = dirname(__DIR__, 4) . '/tests/fixtures/Core/Rrd/TickFraction.php';
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixture), $output, $status);
	expect($status)->toBe(0);

	$rrd = tempnam(sys_get_temp_dir(), 'cacti-tick-') . '.rrd';
	$end = time() - time() % 60;

	try {
		exec(escapeshellarg($rrdtool) . ' create ' . escapeshellarg($rrd) . ' --start ' . ($end - 600) . ' --step 60 DS:a:GAUGE:120:0:U RRA:AVERAGE:0.5:1:20', $ignored, $status);
		expect($status)->toBe(0);

		foreach (json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR) as $name => $tick) {
			// The legend is quoted for the shell exactly as Cacti runs it.
			$command = escapeshellarg($rrdtool) . ' graph /dev/null --start ' . ($end - 600) . ' --end ' . $end
				. ' DEF:a=' . escapeshellarg($rrd) . ':a:AVERAGE ' . $tick . ' 2>&1';
			$result = array();
			exec($command, $result, $status);
			expect($status)->toBe(0, $name . ': ' . implode("\n", $result));
		}
	} finally {
		@unlink($rrd);
		@unlink(substr($rrd, 0, -4));
	}
});
