<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 */

/* Issue a form token in one web request and check it in the next one, with
 * the unchanged include/csrf.php, for a site whose secret may not be stored
 * yet.  An array stands in for the settings table.
 *
 * Options, as JSON in the second argument:
 *   stored    'none', 'valid' or 'short': the csrf_secret row before the first request
 *   writable  whether the settings table accepts the write
 *   session   'lost' when the session data does not reach the next request, as with
 *             database sessions before sign-in, or 'kept' as with file sessions
 *   race      another request stores its secret between this request's read and write
 *   external  'missing' when $path_csrf_secret names a file that does not exist
 *   pending   whether an installation or upgrade is pending
 *   visitor   'other' to check the token under another session id
 */
$repo    = $argv[1];
$options = json_decode($argv[2], true) + array(
	'stored'   => 'none',
	'writable' => true,
	'session'  => 'lost',
	'race'     => false,
	'external' => 'none',
	'pending'  => false,
	'visitor'  => 'same',
);

$config = array(
	'base_path'        => $repo,
	'include_path'     => $repo . '/include',
	'is_web'           => true,
	'url_path'         => '/cacti/',
	'cacti_db_version' => $options['pending'] ? '1.2.31' : 'current',
);

define('CACTI_VERSION', 'current');

$other    = str_repeat('0f', 32);
$settings = array();
$writes   = 0;
$misses   = $options['race'] ? 2 : 0;

if ($options['stored'] === 'valid' || $options['race']) {
	$settings['csrf_secret'] = $other;
} elseif ($options['stored'] === 'short') {
	$settings['csrf_secret'] = 'short';
}

$before = isset($settings['csrf_secret']) ? $settings['csrf_secret'] : '';

if ($options['external'] === 'missing') {
	$outside = sys_get_temp_dir() . '/cacti-probe-' . bin2hex(random_bytes(6));
	mkdir($outside, 0700);
	register_shutdown_function('rmdir', $outside);

	$config['path_csrf_secret'] = $outside . '/csrf-secret.php';
}

function read_config_option($name, $force = false) {
	global $settings, $misses;

	/* the row another request is about to store is not there yet when this
	   request looks for it */
	if ($misses > 0) {
		$misses--;

		return '';
	}

	return isset($settings[$name]) ? $settings[$name] : '';
}

/* Applies the one statement the startup may issue the way MySQL does: the
 * row is created, and an existing value is replaced only when it is too
 * short to be a secret. */
function db_execute_prepared($sql, $params = array(), $log = true) {
	global $settings, $writes, $options;

	if (!preg_match('/^INSERT INTO settings\s+\(name, value\)\s+VALUES \(\?, \?\)\s+ON DUPLICATE KEY UPDATE value = IF\(LENGTH\(value\) >= 32, value, VALUES\(value\)\)$/', trim($sql))) {
		throw new RuntimeException('Unexpected statement: ' . $sql);
	}

	if (!$options['writable']) {
		return false;
	}

	$writes++;

	if (!isset($settings[$params[0]]) || strlen($settings[$params[0]]) < 32) {
		$settings[$params[0]] = $params[1];
	}

	return true;
}

function cacti_log() {
}

function probe_report($report) {
	while (ob_get_level()) {
		ob_end_clean();
	}

	print json_encode($report) . PHP_EOL;
}

$_SERVER['REMOTE_ADDR'] = '192.0.2.10';
$_COOKIE                = array('Cacti' => 'visitorsession');
$_SESSION               = array();

/* a refused startup ends the request: report what it left behind */
register_shutdown_function(function () use (&$settings, &$writes, &$done) {
	if (!$done) {
		$text = '';

		while (ob_get_level()) {
			$text = ob_get_clean() . $text;
		}

		print json_encode(array(
			'refused' => strpos($text, 'external Cacti CSRF secret is unavailable or invalid') !== false,
			'writes'  => $writes,
			'stored'  => isset($settings['csrf_secret']),
		)) . PHP_EOL;
	}
});

$done = false;

ob_start();

/* first request: the page with the form */
session_id('visitorsession');
require_once($repo . '/include/csrf.php');
$token = csrf_get_tokens();
$first = csrf_get_secret();

/* next request of the same visitor: the post of that form */
if ($options['session'] === 'lost') {
	$_SESSION = array();
}

if ($options['visitor'] === 'other') {
	session_id('othervisitorsession');
}

csrf_startup();
$valid  = csrf_check_tokens($token);
$second = csrf_get_secret();
$stored = isset($settings['csrf_secret']) ? $settings['csrf_secret'] : '';
$done   = true;

probe_report(array(
	'valid'        => $valid,
	'same_secret'  => $first !== '' && hash_equals($first, $second),
	'writes'       => $writes,
	'stored'       => $stored !== '',
	'stored_valid' => (bool) preg_match('/^[a-f0-9]{64}$/', $stored),
	'stored_used'  => $stored !== '' && hash_equals($stored, $second),
	'kept_stored'  => $before !== '' && hash_equals($before, $stored),
	'in_session'   => !empty($_SESSION['cacti_bootstrap_csrf_secret']),
	'fingerprint'  => $stored !== '' ? hash('sha256', $stored) : '',
));
