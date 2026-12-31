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
 * Issues a form token in one web request and checks it in the next one, with
 * the unchanged include/csrf.php, for a site whose secret may not be stored
 * yet.  An array stands in for the settings table.  With SIGNIN_DB_HOST,
 * SIGNIN_DB_PORT, SIGNIN_DB_USER and SIGNIN_DB_PASSWORD set to a disposable
 * MariaDB server, the table of cacti.sql is used instead, in a database of
 * the probe's own.  The account needs CREATE DATABASE and TRIGGER.
 *
 *   php CsrfBootstrapSecretProbe.php '{"stored":"none",...}'
 *
 * Options:
 *   stored    the csrf_secret row before the first request: 'none', 'valid',
 *             'short' (31 bytes), 'shortest' (32 bytes in 16 characters),
 *             'longest' (4096 bytes in 1024 characters) or 'long' (one byte more)
 *   writable  whether the settings table accepts the write
 *   session   'lost' when the session data does not reach the next request, as with
 *             database sessions before sign-in, or 'kept' as with file sessions
 *   carried   the session data an earlier run of the same visitor reported
 *   race      another request stores its secret between this request's read and write
 *   external  'missing' when $path_csrf_secret names a file that does not exist
 *   pending   whether an installation or upgrade is pending
 *   visitor   'other' to check the token under another session id
 *   post      'refused' to send the next request as a form post whose token
 *             does not check out, through csrf-magic's own check
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';

$repo    = dirname(__DIR__, 3);
$options = json_decode($argv[1] ?? '{}', true, 512, JSON_THROW_ON_ERROR) + array(
	'stored'   => 'none',
	'writable' => true,
	'session'  => 'lost',
	'carried'  => array(),
	'race'     => false,
	'external' => 'none',
	'pending'  => false,
	'visitor'  => 'same',
	'post'     => 'none',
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
$database = null;
$writes   = 0;
$log      = array();
$done     = false;
$misses   = $options['race'] ? 2 : 0;

/* a refused startup or a refused form post ends the request: report what it left behind */
register_shutdown_function(function () use (&$writes, &$log, &$done) {
	if (!$done) {
		$text = '';

		while (ob_get_level()) {
			$text = ob_get_clean() . $text;
		}

		print json_encode(array(
			'backend' => getenv('SIGNIN_DB_HOST') ? 'MariaDB' : 'array',
			'refused' => strpos($text, 'external Cacti CSRF secret is unavailable or invalid') !== false,
			'timeout' => isset($_SESSION['sess_messages']['csrf_timeout']),
			'writes'  => $writes,
			'stored'  => probe_stored() !== '',
			'log'     => $log,
			'session' => $_SESSION,
		)) . PHP_EOL;
	}
});

if (getenv('SIGNIN_DB_HOST')) {
	$database = new PDO('mysql:host=' . getenv('SIGNIN_DB_HOST') . ';port=' . (getenv('SIGNIN_DB_PORT') ?: '3306') . ';charset=utf8mb4', getenv('SIGNIN_DB_USER') ?: 'root', getenv('SIGNIN_DB_PASSWORD') ?: '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
	$name     = 'cacti_signin_' . bin2hex(random_bytes(8));

	$database->exec("CREATE DATABASE `$name`"); // NOSONAR the name is a fixed prefix and random hex digits made on the line above, not input

	register_shutdown_function(static function () use ($database, $name) : void {
		$database->exec("DROP DATABASE `$name`"); // NOSONAR the name is a fixed prefix and random hex digits made on the line above, not input
	});

	$database->exec("USE `$name`"); // NOSONAR the name is a fixed prefix and random hex digits made on the line above, not input

	/* the installation table, so the probe has no schema of its own */
	if (!preg_match('/CREATE TABLE settings \(.*?;\n/s', file_get_contents($repo . '/cacti.sql'), $match)) {
		throw new RuntimeException('Missing installation table settings');
	}

	$database->exec($match[0]);
}

/**
 * Returns the stored secret.
 *
 * @return string The value of the csrf_secret row, empty without one.
 */
function probe_stored() {
	global $settings, $database;

	if ($database === null) {
		return isset($settings['csrf_secret']) ? $settings['csrf_secret'] : '';
	}

	$query = $database->prepare('SELECT value FROM settings WHERE name = ?');
	$query->execute(array('csrf_secret'));

	return (string) $query->fetchColumn();
}

/* the lengths are in bytes; the characters of the wide values take two and four */
$values = array(
	'valid'    => $other,
	'short'    => str_repeat('s', 31),
	'shortest' => str_repeat("\u{e9}", 16),
	'longest'  => str_repeat("\u{1f512}", 1024),
	'long'     => str_repeat("\u{1f512}", 1024) . 'l',
);

$before = $options['race'] ? $other : (isset($values[$options['stored']]) ? $values[$options['stored']] : '');

if ($before !== '') {
	if ($database === null) {
		$settings['csrf_secret'] = $before;
	} else {
		$database->prepare('INSERT INTO settings (name, value) VALUES (?, ?)')->execute(array('csrf_secret', $before));
	}
}

if (!$options['writable'] && $database !== null) {
	$database->exec("CREATE TRIGGER settings_refused BEFORE INSERT ON settings FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'");
}

if ($options['external'] === 'missing') {
	$outside = sys_get_temp_dir() . '/cacti-probe-' . bin2hex(random_bytes(6));
	mkdir($outside, 0700);
	register_shutdown_function('rmdir', $outside);

	$config['path_csrf_secret'] = $outside . '/csrf-secret.php';
}

function read_config_option($name, $force = false) {
	global $misses;

	/* the row another request is about to store is not there yet when this
	   request looks for it */
	if ($misses > 0) {
		$misses--;

		return '';
	}

	return $name === 'csrf_secret' ? probe_stored() : '';
}

/* Allows the one statement the startup may issue, unlogged, and applies it:
 * to the MariaDB table as it is, or to the array the way MySQL would.  The
 * row is created, and an existing value is replaced only when it is too
 * short or too long to be a secret. */
function db_execute_prepared($sql, $params = array(), $log = true) {
	global $settings, $database, $writes, $options;

	if (!preg_match('/^INSERT INTO settings\s+\(name, value\)\s+VALUES \(\?, \?\)\s+ON DUPLICATE KEY UPDATE value = IF\(LENGTH\(value\) BETWEEN 32 AND 4096, value, VALUES\(value\)\)$/', trim($sql))) {
		throw new RuntimeException('Unexpected statement: ' . $sql);
	}

	if ($log !== false) {
		throw new RuntimeException('A failure of the statement would be logged with its values');
	}

	if ($database !== null) {
		try {
			$database->prepare($sql)->execute($params);
		} catch (PDOException $e) {
			return false;
		}

		$writes++;

		return true;
	}

	if (!$options['writable']) {
		return false;
	}

	$writes++;

	if (!isset($settings[$params[0]]) || strlen($settings[$params[0]]) < 32 || strlen($settings[$params[0]]) > 4096) {
		$settings[$params[0]] = $params[1];
	}

	return true;
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') {
	global $log;

	$log[] = $environ . ' ' . $message;
}

function raise_message($message_id, $message = '', $message_level = 0) {
	$_SESSION['sess_messages'][$message_id] = true;
}

function validate_redirect_url($url, $fallback = '') {
	return $url;
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function probe_report($report) {
	while (ob_get_level()) {
		ob_end_clean();
	}

	print json_encode($report) . PHP_EOL;
}

$_SERVER['REMOTE_ADDR'] = '192.0.2.10';
$_COOKIE                = array('Cacti' => 'visitorsession');
$_SESSION               = $options['carried'];

ob_start();

/* first request: the page with the form */
session_id('visitorsession'); // NOSONAR a fixed session id for the test, so two requests of the probe share or do not share a session
require_once($repo . '/include/csrf.php');
$token = csrf_get_tokens();
$first = csrf_get_secret();

/* next request of the same visitor: the post of that form */
if ($options['session'] === 'lost') {
	$_SESSION = array();
}

if ($options['visitor'] === 'other') {
	session_id('othervisitorsession'); // NOSONAR a fixed session id for the test, so two requests of the probe share or do not share a session
}

csrf_startup();

if ($options['post'] === 'none') {
	$valid = csrf_check_tokens($token);
} else {
	/* csrf-magic's own check of a form post: a refused token ends the request */
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_SERVER['REQUEST_URI']    = '/cacti/index.php';
	$_POST['__csrf_magic']     = $options['post'] === 'invalid' ? 'sid:0,0' : $token;

	$valid = csrf_check();
}

$second = csrf_get_secret();
$stored = probe_stored();
$done   = true;

probe_report(array(
	'backend'      => $database === null ? 'array' : 'MariaDB',
	'valid'        => $valid,
	'same_secret'  => $first !== '' && hash_equals($first, $second),
	'writes'       => $writes,
	'stored'       => $stored !== '',
	'stored_valid' => (bool) preg_match('/^[a-f0-9]{64}$/', $stored),
	'stored_used'  => $stored !== '' && hash_equals($stored, $second),
	'kept_stored'  => $before !== '' && hash_equals($before, $stored),
	'in_session'   => !empty($_SESSION['cacti_bootstrap_csrf_secret']),
	'fingerprint'  => $stored !== '' ? hash('sha256', $stored) : '',
	'log'          => $log,
));
