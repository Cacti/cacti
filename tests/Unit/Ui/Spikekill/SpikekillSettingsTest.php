<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The number of spikes and the settings of the float and fill methods are
 * checked before an RRDfile is changed.
 */

function spikekill_settings_errors($settings) {
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/fixtures/Core/SpikekillSettings.php') . ' ' . escapeshellarg(json_encode($settings)) . ' 2>&1', $output, $status);

	expect($status)->toBe(0, implode("\n", $output));

	return json_decode(implode("\n", $output), true);
}

test('settings are accepted or refused', function ($settings, $errors) {
	expect(spikekill_settings_errors($settings))->toBe($errors);
})->with(array(
	'defaults'            => array(array(), array('')),
	'a number'            => array(array('number' => '3'), array('')),
	'a negative number'   => array(array('number' => '-5'), array('FATAL: Number of spikes to remove must be a positive integer')),
	'a word as number'    => array(array('number' => 'all'), array('FATAL: Number of spikes to remove must be a positive integer')),
	'a float range'       => array(array('method' => 'float', 'start' => '2026-01-01 00:00', 'end' => '2026-01-02 00:00'), array('')),
	'float without range' => array(array('method' => 'float'), array("FATAL: The 'float' removal method requires the specification of a start and end date.")),
	'fill outliers'       => array(array('method' => 'fill', 'start' => '1767225600', 'end' => '1767312000', 'outliers' => 'x'), array('FATAL: The number of outliers to exclude must be a positive integer.')),
	'fill bad end'        => array(array('method' => 'fill', 'start' => '1767225600', 'end' => 'never'), array(
		'FATAL: The outlier-start and outlier-end arguments must be in the format of YYYY-MM-DD HH:MM or a unix timestamp.',
		'FATAL: Outlier time range requires outlier-start and outlier-end to be specified.',
		'FATAL: Outlier time range requires outlier-start to be less than outlier-end.',
	)),
));
