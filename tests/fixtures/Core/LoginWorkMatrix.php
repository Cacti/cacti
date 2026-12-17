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

namespace CactiLoginWorkFixture;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

foreach (['cacti_password_algorithm', 'cacti_password_decoy_for', 'cacti_password_decoy_hash', 'compat_password_verify', 'cacti_password_fill_login_work', 'cacti_password_login_forms', 'cacti_password_matching_form', 'cacti_password_verify_login'] as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/auth.php', $function, __NAMESPACE__);
}

function password_verify(string $password, string $hash) : bool {
	$info = \password_get_info($hash);
	$GLOBALS['work'] += $info['algo'] === PASSWORD_BCRYPT ? 2 ** $info['options']['cost'] : 0;

	return \password_verify($password, $hash);
}

/**
 * Stored hash lookup for auth_login_withhold(); only the password query is expected.
 */
function db_fetch_cell_prepared(string $sql, array $params = [], string $col = '', bool $log = true) : string {
	return $GLOBALS['stored'];
}

function __(string $text) : string {
	return $text;
}

function auth_login_record_failure(string $username, int $dropdown, int $realm) : void {
}

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/auth.php', 'auth_login_withhold', __NAMESPACE__);

$passed = 0;

foreach ([4, 10, 11, 12] as $cost) {
	$stored          = \password_hash('stored secret', PASSWORD_BCRYPT, ['cost' => $cost]);
	$GLOBALS['work'] = 0;

	if (cacti_password_verify_login('wrong secret', $stored) || $GLOBALS['work'] !== 2 ** 12) {
		throw new \RuntimeException('Failed login work does not match policy');
	}
	$passed++;
}

$GLOBALS['work'] = 0;

if (cacti_password_verify_login('wrong secret', cacti_password_decoy_hash()) || $GLOBALS['work'] !== 2 ** 12) {
	throw new \RuntimeException('Decoy work does not match policy');
}
$passed++;

$legacy          = 'c5af7d393bbc916cec4e8a7bd4d82050';
$GLOBALS['work'] = 0;

if (cacti_password_verify_login('wrong secret', $legacy) || $GLOBALS['work'] !== 2 ** 12) {
	throw new \RuntimeException('Legacy failure work does not match policy');
}
$passed++;

if (compat_password_verify('legacy secret', $legacy) !== function_exists('md5')) {
	throw new \RuntimeException('Legacy verification did not respect runtime availability');
}
$passed++;

// A withheld attempt discards the result, so a matching password must cost
// what a wrong one does: the current bcrypt work, whatever the stored hash.
$withheld = [
	'bcrypt cost 10' => \password_hash('stored secret', PASSWORD_BCRYPT, ['cost' => 10]),
	'bcrypt cost 11' => \password_hash('stored secret', PASSWORD_BCRYPT, ['cost' => 11]),
	'legacy digest'  => \hash('sha256', 'stored secret'),
	'no stored hash' => '',
];

foreach ($withheld as $name => $stored) {
	foreach (['stored secret', 'wrong secret'] as $typed) {
		$GLOBALS['stored'] = $stored;
		$GLOBALS['work']   = 0;

		auth_login_withhold('alice', $typed, 0, 0);

		if ($GLOBALS['work'] !== 2 ** 12) {
			throw new \RuntimeException("Withheld work for $name with '$typed' does not match policy");
		}
	}
	$passed++;
}

// A password longer than 25 characters is checked in two forms. Every refusal
// does the work of both, or the time would tell which accounts exist.
$long = str_repeat('a', 25) . 'the rest';

foreach (['known account' => \password_hash('stored secret', PASSWORD_BCRYPT, ['cost' => 10]), 'unknown account' => cacti_password_decoy_hash()] as $name => $stored) {
	$GLOBALS['work'] = 0;

	if (cacti_password_verify_login($long, $stored) || $GLOBALS['work'] !== 2 * 2 ** 12) {
		throw new \RuntimeException("Work for a long password of a $name does not match policy");
	}
	$passed++;
}

foreach (['cut' => str_repeat('a', 25), 'whole' => $long, 'other' => 'stored secret'] as $name => $password) {
	$GLOBALS['stored'] = \password_hash($password, PASSWORD_BCRYPT, ['cost' => 11]);
	$GLOBALS['work']   = 0;

	auth_login_withhold('alice', $long, 0, 0);

	if ($GLOBALS['work'] !== 2 * 2 ** 12) {
		throw new \RuntimeException("Withheld work for a long password against the $name one does not match policy");
	}
	$passed++;
}

print json_encode(['passed' => $passed], JSON_THROW_ON_ERROR);
