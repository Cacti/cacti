<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 3) . '/Helpers/UnitStubs.php';
require_once CACTI_PATH_LIBRARY . '/rrd.php';
require_once CACTI_PATH_LIBRARY . '/html.php';

/*
 * Every table cell reads the user's visible-column setting, which looks its
 * default up in the user settings schema. A test that ran earlier may have left
 * the schema undefined, and the resulting warning is printed into the output
 * these tests inspect, so each test gets an empty schema of its own.
 */
beforeEach(function () : void {
	$this->settings_user = array_key_exists('settings_user', $GLOBALS) ? [$GLOBALS['settings_user']] : [];

	$GLOBALS['settings_user'] = [];
});

afterEach(function () : void {
	if ($this->settings_user === []) {
		unset($GLOBALS['settings_user']);
	} else {
		$GLOBALS['settings_user'] = $this->settings_user[0];
	}
});

/**
 * Capture what a rendering function prints.
 */
function xss_rrd_capture(callable $callback) : string {
	ob_start();

	try {
		$callback();
	} finally {
		$output = ob_get_clean();
	}

	return $output;
}

test('rrdtool_info2html escapes the free-text header and item cells', function () {
	$markup = '<img src=x onerror=alert(1)>';
	$info   = [
		// the RRD filename (the stored data_source_path) is rendered in the header value cell
		'filename'    => '/rra/' . $markup . '.rrd',
		'rrd_version' => '0003',
		'step'        => 300,
		'last_update' => 1700000000,
		'ds'          => [
			'ds' . $markup => [
				'type'              => 'GAUGE' . $markup,
				'minimal_heartbeat' => 600,
				// the non-numeric min/max fall-throughs must not stay raw
				'min'               => 'min' . $markup,
				'max'               => 'max' . $markup,
				'last_ds'           => 'last' . $markup,
				'value'             => 'value' . $markup,
				'unknown_sec'       => 0,
			],
		],
		'rra' => [
			'rra' . $markup => [
				'cf'          => 'AVERAGE' . $markup,
				'rows'        => 600,
				'cur_row'     => 1,
				'pdp_per_row' => 1,
				'xff'         => '0.5',
				'cdp_prep'    => [['value' => 'NaN', 'unknown_datapoints' => 0]],
			],
		],
	];

	$output = xss_rrd_capture(function () use ($info): void {
		rrdtool_info2html($info, ['filename' => true]);
	});

	// rrdtool limits DS names to [a-zA-Z0-9_] and RRA keys are indexes, so the row
	// id attribute built from a key is not a cell the escaping covers
	$cells = preg_replace("/ id='[^']*'/", '', $output);

	expect($cells)->not->toContain('<img')
		->and($output)->toContain('/rra/&lt;img src=x onerror=alert(1)&gt;.rrd')
		->and($output)->toContain('ds&lt;img')
		->and($output)->toContain('rra&lt;img')
		->and($output)->toContain('GAUGE&lt;img')
		->and($output)->toContain('min&lt;img')
		->and($output)->toContain('max&lt;img')
		->and($output)->toContain('AVERAGE&lt;img');
});

test('rrdtool_tune_print_leaves escapes the formRow line', function () {
	$output = xss_rrd_capture(function (): void {
		rrdtool_tune_print_leaves(['<script>alert(1)</script>', ['nested <b>line</b>']], true);
	});

	expect($output)->not->toContain('<script')
		->and($output)->not->toContain('<b>')
		->and($output)->toContain("<div class='formRow'>&lt;script&gt;alert(1)&lt;/script&gt;</div>")
		->and($output)->toContain('nested &lt;b&gt;line&lt;/b&gt;');
});

test('rrdtool_tune_print_html escapes the suggested tune and resize commands', function () {
	$diff = [
		'tune'   => ['/rra/x.rrd DEL:<img src=x onerror=alert(1)>'],
		'resize' => ['/rra/x.rrd 0 GROW <svg onload=alert(2)>'],
	];

	$output = xss_rrd_capture(function () use ($diff): void {
		rrdtool_tune_print_html('/rra/<script>alert(3)</script>.rrd', $diff);
	});

	expect($output)->not->toContain('<img')
		->and($output)->not->toContain('<svg')
		->and($output)->not->toContain('<script')
		->and($output)->toContain(' tune /rra/x.rrd DEL:&lt;img src=x onerror=alert(1)&gt;')
		->and($output)->toContain(' resize /rra/x.rrd 0 GROW &lt;svg onload=alert(2)&gt;')
		// the file name appears in the rename suggestion, escaped
		->and($output)->toContain('/rra/&lt;script&gt;alert(3)&lt;/script&gt;.rrd');
});
