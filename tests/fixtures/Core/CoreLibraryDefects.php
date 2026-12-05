<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\CoreLibraryDefects;

use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * Loads unchanged production code with its boundaries stubbed and checks the
 * library defects fixed together: the consolidation function fallback, the
 * browser time zone split, a missing data source name, the scheduler check
 * for a schedule with no start time, a malformed translation and the
 * non-deprecated LDAP connect form.
 */

const SESS_PHP_TZ                         = 'sess_php_tz';
const SESS_SYSTEM_TZ                      = 'sess_system_tz';
const SESS_BROWSER_SYSTEM_TZ              = 'sess_browser_system_tz';
const SESS_BROWSER_PHP_TZ                 = 'sess_browser_php_tz';
const SCHEDULE_MANUAL                     = 1;
const SCHEDULE_DAILY                      = 2;
const SCHEDULE_WEEKLY                     = 3;
const SCHEDULE_MONTHLY                    = 4;
const SCHEDULE_MONTHLY_ON_DAY             = 5;
const SCHEDULE_HOURLY                     = 6;
const CACTI_LANGUAGE_HANDLER_PHPGETTEXT   = 1;
const CACTI_LANGUAGE_HANDLER_MOTRANSLATOR = 3;
const CACTI_LANGUAGE_HANDLER              = CACTI_LANGUAGE_HANDLER_PHPGETTEXT;

$GLOBALS['cld_cfs']      = [];
$GLOBALS['cld_row']      = [];
$GLOBALS['cld_executed'] = [];
$GLOBALS['cld_connect']  = [];

function get_rrd_cfs(int $local_data_id) : array {
	return $GLOBALS['cld_cfs'][$local_data_id];
}
function cacti_sizeof(mixed $array) : int {
	return is_array($array) ? count($array) : 0;
}
function cacti_browser_zone_enabled() : bool {
	return true;
}
function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return $GLOBALS['cld_row'];
}
function db_execute_prepared(string $sql, array $params = []) : bool {
	$GLOBALS['cld_executed'][] = $params;

	return true;
}
function substitute_data_input_data($name, $host, $id) {
	return $name;
}
function expand_title($host_id, $query_id, $index, $name) {
	return $name;
}
function __uf(string $text) : string {
	return str_replace('%%', '%', $text);
}
function i18n_text_debug(string $text, int $flags = 0) : void {
}
function ldap_connect(string $uri) : string {
	$GLOBALS['cld_connect'][] = $uri;

	return $uri;
}
function cacti_log($message, $output = false, $environ = '', $level = '') : bool {
	return true;
}
// The clock the code under test reads; a fixed moment pins daylight saving time.
function time() : int {
	return $GLOBALS['cld_now'] ?? \time();
}

$functions = dirname(__DIR__, 3) . '/lib/functions.php';

\cacti_fixture_source_function($functions, 'generate_graph_best_cf', __NAMESPACE__);
\cacti_fixture_source_function($functions, 'cacti_time_zone_set', __NAMESPACE__);
\cacti_fixture_source_function($functions, 'get_data_source_title', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/api_scheduler.php', 'api_scheduler_is_time_to_start', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 3) . '/include/global_languages.php', '__gettext', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 3) . '/include/global_languages.php', '__', __NAMESPACE__);

$failures = [];
$passed   = 0;

function cld_check(string $label, mixed $actual, mixed $expected) : void {
	global $failures, $passed;

	if ($actual === $expected) {
		$passed++;
	} else {
		$failures[] = $label . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true);
	}
}

/** Run a callable and return the PHP diagnostics it raised. */
function cld_diagnostics(callable $work) : array {
	$raised = [];

	set_error_handler(static function (int $no, string $text) use (&$raised) : bool {
		$raised[] = $text;

		return true;
	});

	try {
		$work();
	} finally {
		restore_error_handler();
	}

	return $raised;
}

// Consolidation function ids: 1 AVERAGE, 2 MIN, 3 MAX, 4 LAST.
$GLOBALS['cld_cfs'] = [101 => [1, 3], 102 => [4], 103 => [3, 2], 104 => []];
cld_check('held cf is used', (int) generate_graph_best_cf(101, 3), 3);
cld_check('last only rrd', (int) generate_graph_best_cf(102, 1), 4);
cld_check('first held cf', (int) generate_graph_best_cf(103, 4), 3);
cld_check('first held cf cached', (int) generate_graph_best_cf(103, 4), 3);
cld_check('unknown rrd', (int) generate_graph_best_cf(104, 3), 1);
cld_check('no data source', (int) generate_graph_best_cf(0, 3), 1);

// POSIX TZ counts hours west of UTC, so Newfoundland (-210 minutes) is GMT+3:30.
$tz_env = getenv('TZ');
$tz_ini = ini_get('date.timezone');

foreach (['330' => 'GMT-5:30', '-210' => 'GMT+3:30', '-570' => 'GMT+9:30', '120' => 'GMT-2', '-300' => 'GMT+5'] as $cookie => $expected) {
	$_SESSION = [];
	cacti_time_zone_set($cookie);
	cld_check('time zone ' . $cookie, getenv('TZ'), $expected);
}

// For a browser offset that is not a whole hour, PHP gets a zone whose offset at
// that moment is the browser offset, whenever any zone has that offset then.
// The browser sends minutes east of UTC. January and July cover both seasons.
$offsets  = [-570, -210, -150, 210, 270, 330, 345, 390, 525, 570, 630, 765, 825];
$moments  = ['january' => gmmktime(12, 0, 0, 1, 15, 2026), 'july' => gmmktime(12, 0, 0, 7, 15, 2026)];
$zones    = \DateTimeZone::listIdentifiers();

foreach ($moments as $season => $moment) {
	$instant = new \DateTimeImmutable('@' . $moment);

	foreach ($offsets as $offset) {
		$exists = false;

		foreach ($zones as $name) {
			if ((new \DateTimeZone($name))->getOffset($instant) === $offset * 60) {
				$exists = true;

				break;
			}
		}

		$_SESSION           = [];
		$GLOBALS['cld_now'] = $moment;
		ini_set('date.timezone', 'UTC');
		cacti_time_zone_set((string) $offset);
		unset($GLOBALS['cld_now']);

		$set = ini_get('date.timezone');

		if ($exists) {
			cld_check('zone for ' . $offset . ' in ' . $season, (new \DateTimeZone($set))->getOffset($instant), $offset * 60);
			cld_check('session zone for ' . $offset . ' in ' . $season, $_SESSION[SESS_BROWSER_PHP_TZ], $set);
		} else {
			cld_check('no zone for ' . $offset . ' in ' . $season, $set, 'UTC');
		}
	}
}

// Each offset named in the report has a zone in at least one season.
foreach ([-210, 210, 270, 330, 345, 570, -570, 765] as $offset) {
	$found = false;

	foreach ($moments as $season => $moment) {
		$GLOBALS['cld_now'] = $moment;
		$_SESSION           = [];
		ini_set('date.timezone', 'UTC');
		cacti_time_zone_set((string) $offset);
		unset($GLOBALS['cld_now']);
		$found = $found || ini_get('date.timezone') !== 'UTC';
	}
	cld_check('a zone exists for ' . $offset, $found, true);
}
putenv($tz_env === false ? 'TZ' : 'TZ=' . $tz_env);
ini_set('date.timezone', (string) $tz_ini);

// A data source without a data_template_data row has a NULL name.
$GLOBALS['cld_row'] = ['host_id' => 0, 'snmp_query_id' => 0, 'snmp_index' => '', 'data_template_id' => 0, 'template_id' => 0, 'name' => null];
cld_check('null name raises nothing', cld_diagnostics(static function () use (&$title) : void {
	$title = get_data_source_title(5);
}), []);
cld_check('null name title', $title, 'Missing Datasource 5');

// A schedule that never recorded a start time keeps its due result without diagnostics.
$due = null;
cld_check('null start_at raises nothing', cld_diagnostics(static function () use (&$due) : void {
	$due = api_scheduler_is_time_to_start(['id' => 1, 'sched_type' => SCHEDULE_DAILY, 'start_at' => null, 'next_start' => '', 'recur_every' => 1]);
}), []);
cld_check('null start_at is due', $due, true);
cld_check('null start_at writes next_start', count($GLOBALS['cld_executed']), 1);
cld_check('manual null start_at', api_scheduler_is_time_to_start(['id' => 1, 'sched_type' => SCHEDULE_MANUAL, 'start_at' => null, 'next_start' => '']), false);

// A malformed translation falls back to the untranslated source.
function cld_translate(string $translation, mixed ...$args) : string {
	global $i18n;

	$i18n['cld'] = new class($translation) {
		public function __construct(private string $translation) {
		}

		public function translate(string $text) : string {
			return $this->translation;
		}
	};

	try {
		return __(...$args, ...['cld']);
	} finally {
		unset($i18n['cld']);
	}
}
$source = 'Completed in %0.2f seconds.  There were %d items updated.';
cld_check('valid translation', cld_translate('Done %0.2f s, updated: %d', $source, 1.5, 7), 'Done 1.50 s, updated: 7');
cld_check('malformed translation', cld_translate('Done %0.2f s, updated: %, pcs %d', $source, 1.5, 7), 'Completed in 1.50 seconds.  There were 7 items updated.');
cld_check('too many placeholders', cld_translate('Done %d and %d and %d', 'Done %d', 7), 'Done 7');

// The LDAP connection adds the scheme and port only to a bare host name; a
// host configured as a URI (the form that worked before) is used as given.
$ldap = new class {
	public $host       = '';
	public $port       = 389;
	public $port_ssl   = 636;
	public $debug      = 0;
	public $encryption = 0;
	public $result;
};
$region = \cacti_fixture_source_region(dirname(__DIR__, 3) . '/lib/ldap.php', '/(\t\t\/\/ Walk through ldap servers for a valid connections\n.*?)\t\tif \(\$ldap_conn\) \{/s', __NAMESPACE__);

foreach ([
	['ldap.example.test', 0, 'ldap://ldap.example.test:389'],
	['ldap.example.test', 1, 'ldaps://ldap.example.test:636'],
	['ldap.example.test', 2, 'ldap://ldap.example.test:389'],
	[' ldap.example.test ', 0, 'ldap://ldap.example.test:389'],
	['ldap://dc.example.test:3389', 0, 'ldap://dc.example.test:3389'],
	['ldaps://dc.example.test', 0, 'ldaps://dc.example.test'],
	['ldaps://dc.example.test:3269', 1, 'ldaps://dc.example.test:3269'],
	['ldap://dc.example.test:3389', 2, 'ldap://dc.example.test:3389'],
	['2001:db8::1', 0, 'ldap://[2001:db8::1]:389'],
	['[::1]', 1, 'ldaps://[::1]:636'],
] as [$host, $mode, $uri]) {
	$ldap->host             = $host;
	$ldap->encryption       = $mode;
	$GLOBALS['cld_connect'] = [];
	(function () use ($region) : void {
		require $region;
	})->call($ldap);
	cld_check('ldap uri ' . $host . ' mode ' . $mode, $GLOBALS['cld_connect'], [$uri]);
}

if ($failures) {
	throw new RuntimeException(implode("\n", $failures));
}

print json_encode(['passed' => $passed], JSON_THROW_ON_ERROR) . "\n";
