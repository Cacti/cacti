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
 * Runs the unchanged second factor check of include/auth.php for one request
 * of a signed-in user, with user_auth in SQLite, and prints what the request
 * received and what the session holds afterwards.
 *
 * The scenario is a JSON object, or the name of one of the scenarios below,
 * which the coverage runner uses. Keys: verified_ago (seconds since the second
 * factor, or the stored value itself under verified), lifetime, enabled,
 * tfa_enabled (the stored flag), ajax (the Accept header of an AJAX request), auth_json, auth_text.
 */

namespace CactiSecondFactorGateProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root  = dirname(__DIR__, 3);
$named = [
	'current'    => ['verified_ago' => 10],
	'expired'    => ['verified_ago' => 90000],
	'unenrolled' => ['verified_ago' => 90000, 'tfa_enabled' => ''],
	'json'       => ['verified_ago' => 90000, 'auth_json' => true],
	'text'       => ['verified_ago' => 90000, 'auth_text' => true],
	'ajax'       => ['verified_ago' => 90000, 'ajax' => 'text/html'],
	'ajax-json'  => ['verified_ago' => 90000, 'ajax' => 'application/json, text/javascript, */*; q=0.01'],
];
$argument = $argv[1] ?? '{}';
$scenario = $named[$argument] ?? json_decode($argument, true, 8, JSON_THROW_ON_ERROR);

\define('SESS_USER_ID', 'sess_user_id');
\define('SESS_USER_2FA', 'sess_user_2fa');
\define('CACTI_PATH_URL', '/cacti/');

$GLOBALS['probe']    = $scenario;
$GLOBALS['location'] = '';
$GLOBALS['probe_db'] = new \PDO('sqlite::memory:');
$GLOBALS['probe_db']->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, tfa_enabled TEXT)');
$GLOBALS['probe_db']->prepare('INSERT INTO user_auth VALUES (7, ?)')->execute([$scenario['tfa_enabled'] ?? 'on']);

$_SESSION = [SESS_USER_ID => 7];

if (isset($scenario['verified_ago'])) {
	$_SESSION[SESS_USER_2FA] = time() - $scenario['verified_ago'];
} elseif (isset($scenario['verified'])) {
	$_SESSION[SESS_USER_2FA] = $scenario['verified'];
}

if (isset($scenario['ajax'])) {
	$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
	$_SERVER['HTTP_ACCEPT']           = $scenario['ajax'];
}

function __(string $text) : string {
	return $text;
}

function read_config_option(string $name) : string {
	return [
		'secpass_2fa_enabled' => $GLOBALS['probe']['enabled'] ?? 'on',
		'secpass_2fatime'     => $GLOBALS['probe']['lifetime'] ?? '1440',
	][$name];
}

function cacti_strtolower(string $value) : string {
	return strtolower($value);
}

function db_column_exists(string $table, string $column) : bool {
	return true;
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	$statement = $GLOBALS['probe_db']->prepare($sql);
	$statement->execute($params);

	return $statement->fetch(\PDO::FETCH_ASSOC) ?: [];
}

function header(string $header) : void {
	$GLOBALS['location'] = $header;
}

require_once $root . '/lib/Auth/SecondFactorPolicy.php';
class_alias(\Cacti\Auth\SecondFactorPolicy::class, __NAMESPACE__ . '\SecondFactorPolicy');
\cacti_fixture_source_function($root . '/lib/functions.php', 'is_page_ajax', __NAMESPACE__);

foreach (['is_2fa_enabled', 'auth_second_factor_expired', 'auth_refuse_request', 'auth_demand_second_factor'] as $function) {
	\cacti_fixture_source_function($root . '/lib/auth.php', $function, __NAMESPACE__);
}

ob_start();

// the check exits when it refuses the request, so the verdict is printed at shutdown
register_shutdown_function(static function () : void {
	$body     = (string) ob_get_clean();
	$verified = $_SESSION[SESS_USER_2FA] ?? null;

	print json_encode([
		'location'     => $GLOBALS['location'],
		'continues'    => $GLOBALS['continues'] ?? false,
		'body'         => $body,
		'code'         => http_response_code() ?: 200,
		'verified_ago' => $verified === null ? null : time() - (int) $verified,
	]);
});

\cacti_fixture_source_block($root . '/include/auth.php', __NAMESPACE__,
	'/^\texit;\n\} else \{\n(.*?)^\t\$realm_id = 0;/ms', [
		'auth_json' => $scenario['auth_json'] ?? null,
		'auth_text' => $scenario['auth_text'] ?? null,
	]);

$GLOBALS['continues'] = true;
