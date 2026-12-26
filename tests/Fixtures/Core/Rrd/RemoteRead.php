<?php
// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.

if (PHP_SAPI !== 'cli') {
	exit(1);
}

// A separate process models a remote installation, or a page, without changing the local configuration.
$web = ($argv[1] ?? '') === 'web';
define('POLLER_ID', 4);
define('CACTI_CLI', !$web);
define('CACTI_WEB', $web);
define('CACTI_SERVER_OS', 'unix');
$root = dirname(__DIR__, 4);
require_once $root . '/tests/Helpers/RequestCoverage.php';
require_once $root . '/include/vendor/autoload.php';
require_once $root . '/include/global_path.php';
require_once $root . '/include/global_constants.php';
require_once $root . '/lib/database.php';
require_once $root . '/lib/functions.php';

$database_hostname                       = 'localhost';
$database_default                        = 'cacti';
$database_port                           = 3306;
$_SESSION                                = [];
$config[OPTIONS_CLI]['storage_location'] = '';
require_once __DIR__ . '/ReadSeries.php';

if ($web) {
	cacti_rrd_read_fixture(function ($id): void {
		// a page that passes no user is refused, whether or not someone is signed in
		foreach ([null, 1] as $signed_in) {
			$_SESSION[SESS_USER_ID] = $signed_in;

			if (CactiRRD::info($id, null)->error !== 'access_denied' ||
				CactiRRD::fetch($id, null, 1704067200, 1704067260, 60)->error !== 'access_denied') {
				throw new RuntimeException('A page read a data source as the collector.');
			}
		}
	});

	exit(0);
}

cacti_rrd_read_fixture(function ($id, $path, $db): void {
	if (CactiRRD::info($id, null)->error !== 'missing_file') {
		throw new RuntimeException('The assigned collector did not check its local file.');
	}

	$db->exec('UPDATE host SET poller_id = 1');

	if (CactiRRD::info($id, null)->error !== 'wrong_collector' ||
		CactiRRD::fetch($id, null, 1704067200, 1704067260, 60)->error !== 'wrong_collector') {
		throw new RuntimeException('The source moved to another collector.');
	}
});
