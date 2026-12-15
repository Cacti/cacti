<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace BoostFailureAlertFixture;

$root = dirname(__DIR__, 4);
require_once $root . '/tests/Helpers/SourceSlice.php';

function read_config_option($name) {
	return $GLOBALS['boost_failure_alert_state']['settings'][$name] ?? '';
}

function set_config_option($name, $value) {
	$GLOBALS['boost_failure_alert_state']['settings'][$name] = $value;
}

function admin_email($subject, $message) {
	$GLOBALS['boost_failure_alert_state']['emails'][] = array($subject, $message);
}

// Admin Notifications decides whether to send; the test scripts its answer
function debounce_run_notification($id, $frequency = 7200) {
	$GLOBALS['boost_failure_alert_state']['debounce'][] = array($id, $frequency);

	return $GLOBALS['boost_failure_alert_state']['send'];
}

function __($message) {
	return $message;
}

function time() {
	return $GLOBALS['boost_failure_alert_state']['now'];
}

function boostFailureAlertLoadFunction($root) {
	if (function_exists(__NAMESPACE__ . '\\boost_alert_failure_queue')) {
		return;
	}

	\cacti_fixture_source_function(
		$root . '/lib/boost.php',
		'boost_alert_failure_queue',
		__NAMESPACE__
	);
}

beforeEach(function () use ($root) {
	boostFailureAlertLoadFunction($root);
	$GLOBALS['boost_failure_alert_state'] = array(
		'now'      => 200000,
		'settings' => array(),
		'emails'   => array(),
		'debounce' => array(),
		'send'     => true,
	);
});

test('rate-limited warnings still replace the persisted operator diagnostic', function () {
	$GLOBALS['boost_failure_alert_state']['send'] = false;

	boost_alert_failure_queue('new failure detail');

	expect($GLOBALS['boost_failure_alert_state']['settings']['boost_failure_last_error'])->toBe('new failure detail')
		->and($GLOBALS['boost_failure_alert_state']['emails'])->toBe(array());
});

test('a queue failure is a daily Admin Notification and an urgent one a five-minute one', function () {
	boost_alert_failure_queue('queue detail');
	boost_alert_failure_queue('urgent detail', true);

	expect($GLOBALS['boost_failure_alert_state']['debounce'])->toBe(array(
			array('boost_failure:queue', 86400),
			array('boost_failure:urgent', 300),
		))
		->and($GLOBALS['boost_failure_alert_state']['emails'])->toHaveCount(2)
		->and($GLOBALS['boost_failure_alert_state']['emails'][1][1])->toBe('urgent detail');
});

test('no separate timer is kept outside Admin Notifications', function () {
	boost_alert_failure_queue('detail', true);

	expect($GLOBALS['boost_failure_alert_state']['settings'])->not->toHaveKey('boost_failure_last_alert');
});
