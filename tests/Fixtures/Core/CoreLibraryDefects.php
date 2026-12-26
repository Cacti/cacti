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
	$GLOBALS['cld_log'][] = $message;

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

// Where zones share an offset but not their history, the zone of the larger
// population is used: India rather than Sri Lanka, and Darwin all year
// rather than Adelaide, which only shares the offset outside daylight saving.
foreach ([[330, 'january', 'Asia/Kolkata'], [330, 'july', 'Asia/Kolkata'], [570, 'january', 'Australia/Darwin'], [570, 'july', 'Australia/Darwin']] as [$offset, $season, $expected]) {
	$_SESSION           = [];
	$GLOBALS['cld_now'] = $moments[$season];
	ini_set('date.timezone', 'UTC');
	cacti_time_zone_set((string) $offset);
	unset($GLOBALS['cld_now']);
	cld_check('preferred zone for ' . $offset . ' in ' . $season, ini_get('date.timezone'), $expected);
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

// A schedule that never recorded a start time is not due, and reading it raises no diagnostics.
$due = null;
cld_check('null start_at raises nothing', cld_diagnostics(static function () use (&$due) : void {
	$due = api_scheduler_is_time_to_start(['id' => 1, 'sched_type' => SCHEDULE_DAILY, 'start_at' => null, 'next_start' => '', 'recur_every' => 1]);
}), []);
cld_check('null start_at is not due', $due, false);
cld_check('null start_at writes no next_start', count($GLOBALS['cld_executed']), 0);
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

// The Ldap class with the directory calls answered by the fixture. A NULL
// answer in cld_ldap['answers'] stands for the directory returning false.
const POLLER_VERBOSITY_HIGH = 4;
const LDAP_OPT_X_TLS_DEMAND = 2;
const LDAP_ESCAPE_FILTER    = 1;
const LDAP_ESCAPE_DN        = 2;
eval('namespace Cacti\Test\CoreLibraryDefects\LDAP; final class Result {}');
eval('function CactiErrorHandler(...$arguments) { return false; }');

function cld_ldap(string $call, array $arguments) : mixed {
	$GLOBALS['cld_ldap']['calls'][] = [$call, $arguments];

	$answer = array_key_exists($call, $GLOBALS['cld_ldap']['answers']) ? ($GLOBALS['cld_ldap']['answers'][$call] ?? false) : true;

	return $answer instanceof \Closure ? ($answer() ?? false) : $answer;
}
function ldap_close(...$arguments) : bool {
	return cld_ldap('close', $arguments);
}
function ldap_bind(...$arguments) : bool {
	return cld_ldap('bind', $arguments);
}
function ldap_search(...$arguments) : mixed {
	return cld_ldap('search', $arguments);
}
function ldap_first_entry(...$arguments) : mixed {
	return cld_ldap('first_entry', $arguments);
}
function ldap_count_entries(...$arguments) : int {
	// one match unless a case says otherwise
	$answer = cld_ldap('count_entries', $arguments);

	return is_int($answer) ? $answer : 1;
}
function ldap_get_dn(...$arguments) : mixed {
	return cld_ldap('get_dn', $arguments);
}
function ldap_compare(...$arguments) : mixed {
	$answer = cld_ldap('compare', $arguments);

	return is_array($answer) ? ($answer[$arguments[3]] ?? false) : $answer;
}
function ldap_get_entries(...$arguments) : mixed {
	return cld_ldap('get_entries', $arguments);
}
function ldap_errno(...$arguments) : int {
	// the answer to a refused bind, unless a case ran a search
	$answer = $GLOBALS['cld_ldap']['answers']['errno'] ?? 0x31;

	return $answer instanceof \Closure ? $answer() : $answer;
}
function ldap_exop_whoami(...$arguments) : string|false {
	// servers without the operation answer false
	$GLOBALS['cld_ldap']['calls'][] = ['whoami', $arguments];

	return $GLOBALS['cld_ldap']['answers']['whoami'] ?? false;
}
function ldap_read(...$arguments) : mixed {
	return cld_ldap('read', $arguments);
}
// PHP without ldap_exop_whoami(), when a case asks for it
function function_exists(string $name) : bool {
	return !($name === 'ldap_exop_whoami' && !empty($GLOBALS['cld_no_whoami'])) && \function_exists($name);
}
function ldap_explode_dn(string $dn, int $with_attrib) : array|false {
	return \ldap_explode_dn($dn, $with_attrib);
}
function ldap_error(...$arguments) : string {
	return 'Invalid credentials';
}
function ldap_escape(string $value, string $ignore = '', int $flags = 0) : string {
	return \ldap_escape($value, $ignore, $flags);
}
function cacti_debug_backtrace(...$arguments) : string {
	return '';
}
function cacti_session_close() : void {
}
function cacti_session_start() : void {
}

$ldap_file = dirname(__DIR__, 3) . '/lib/ldap.php';
\cacti_fixture_source_function($ldap_file, 'cacti_ldap_filter', __NAMESPACE__);
require \cacti_fixture_source_region($ldap_file, '/^(abstract class LdapError \{\n.*?^\}\n)/ms', __NAMESPACE__);
require \cacti_fixture_source_region($ldap_file, '/^(class Ldap \{\n.*?^\}\n)/ms', __NAMESPACE__);

/** Run one Ldap method against a connected directory and return its result and the calls it made. */
function cld_ldap_run(string $method, array $properties, array $answers) : array {
	$GLOBALS['cld_ldap'] = ['calls' => [], 'answers' => $answers];
	$ldap                = new Ldap();

	foreach ($properties as $name => $value) {
		$ldap->{$name} = $value;
	}

	(function () : void {
		$this->connection = ['ldap_conn' => new \stdClass(), 'output' => []];
	})->call($ldap);

	$result = $ldap->{$method}();
	$left   = (fn () => $this->connection)->call($ldap);
	$calls  = array_column($GLOBALS['cld_ldap']['calls'], 0);
	restore_error_handler();

	return [$result, $calls, $left, $GLOBALS['cld_ldap']['calls']];
}

// Group membership of a user who bound with a DN: that DN is compared, so what
// a search would return, or fail to return, has no part in the answer.
$group = ['dn' => 'uid=<username>,dc=example', 'username' => 'jane', 'password' => 'secret', 'group_require' => true, 'group_member_type' => 2, 'group_dn' => 'cn=ops', 'group_attrib' => 'member'];
$other = ['search' => new LDAP\Result(), 'errno' => 0, 'first_entry' => 'entry', 'get_dn' => 'uid=other,dc=example'];

[$result, $calls, , $raw] = cld_ldap_run('Authenticate', $group, $other + ['compare' => true]);
cld_check('group check compares the DN of the bind', [$result['error_num'], $calls, $raw[1][1][3]], [0, ['bind', 'compare', 'close'], 'uid=jane,dc=example']);

foreach ([
	'membership of the bound entry' => [['uid=jane,dc=example' => true], 0, 1],
	'membership of another entry'   => [['uid=other,dc=example' => true], 8, 2],
	'listed username'               => [['jane' => true], 0, 2],
	'unlisted username'             => [['alex' => true], 8, 2],
	'username refused as a DN'      => [['jane' => -1], 8, 2],
	'directory error on the DN'     => [-1, 12, 1],
] as $label => [$answers, $expected_error, $compared]) {
	[$result, $calls] = cld_ldap_run('Authenticate', $group, $other + ['compare' => $answers]);
	cld_check($label, [$result['error_num'], count(array_keys($calls, 'compare', true))], [$expected_error, $compared]);
}

// A user@domain or DOMAIN\user name is looked up as it was bound. One entry with
// that userPrincipalName is the user. A uid or cn counts only when the search
// completed and found one entry. Each step answers [matches, LDAP error].
$entry = ['cn=Jane Doe,dc=example' => true];
$both  = $entry + ['jane' => true];

foreach (['<username>@example.test', 'CORP\<username>'] as $name) {
	foreach ([
		'one principal name'                       => [[1, 0], null, $entry, 0, '', 1],
		'one principal name from a partial search' => [[1, 4], null, $entry, 0, '', 1],
		'a principal name outside the group'       => [[1, 0], null, ['cn=ops' => true], 8, '', 1],
		'a principal name and a listed username'   => [[1, 0], null, ['jane' => true], 0, '', 1],
		'several principal names'                  => [[2, 0], [1, 0], $both, 8, 'more than one directory entry matches', 1],
		'a search that stopped early'              => [[0, 4], [1, 0], $both, 8, 'the search did not complete', 1],
		'a failed search'                          => [[null, 32], [1, 0], $both, 8, 'the search did not complete', 1],
		'one name'                                 => [[0, 0], [1, 0], $entry, 0, '', 2],
		'several names'                            => [[0, 0], [2, 0], $both, 8, 'more than one directory entry matches', 2],
		'one name from a partial search'           => [[0, 0], [1, 4], $both, 8, 'the search did not complete', 2],
		'no match and a listed username'           => [[0, 0], [0, 0], ['jane' => true], 0, '', 2],
		'no match and no listed username'          => [[0, 0], [0, 0], $entry, 8, 'no directory entry was found for the bind name', 2],
		'no match and no such group'               => [[0, 0], [0, 0], -1, 12, 'no directory entry was found for the bind name', 2],
	] as $label => [$principal, $names, $answers, $expected_error, $reason, $searches]) {
		$GLOBALS['cld_log']   = [];
		$step                 = static fn () : ?array => count(array_keys(array_column($GLOBALS['cld_ldap']['calls'], 0), 'search', true)) === 1 ? $principal : $names;
		[$result, , , $calls] = cld_ldap_run('Authenticate', ['dn' => $name] + $group, [
			'search'        => static fn () : ?object => $step()[0] === null ? null : new LDAP\Result(),
			'count_entries' => static fn () : int => (int) $step()[0],
			'errno'         => static fn () : int => $step()[1],
			'first_entry'   => 'entry',
			'get_dn'        => 'cn=Jane Doe,dc=example',
			'compare'       => $answers,
		]);
		$logged               = implode("\n", preg_grep('/group membership/', $GLOBALS['cld_log']));
		$bound                = str_replace(['<username>', '\\'], ['jane', '\\5c'], $name);
		$filters              = array_column(array_column(array_values(array_filter($calls, static fn (array $call) : bool => $call[0] === 'search')), 1), 2);
		cld_check($name . ' with ' . $label, [$result['error_num'], $reason === '' ? $logged === '' : str_contains($logged, $reason)], [$expected_error, true]);
		cld_check($name . ' filters with ' . $label, $filters, array_slice(["(userPrincipalName=$bound)", "(|(uid=$bound)(cn=$bound))"], 0, $searches));
	}
}

$GLOBALS['cld_log'] = [];
[$result, $calls]   = cld_ldap_run('Authenticate', ['dn' => '<username>@example.test'] + $group, [
	'get_dn'  => null,
	'compare' => $both,
] + $other);
cld_check('an unreadable principal entry stops the lookup even for a listed name', [
	$result['error_num'],
	count(array_keys($calls, 'search', true)),
	in_array('compare', $calls, true),
	str_contains(implode("\n", $GLOBALS['cld_log']), 'the entry has no readable DN'),
], [8, 1, false, true]);

// Active Directory answers DOMAIN\account when asked who is bound. That account
// decides, in its own domain: an account name can exist once in every domain of
// a forest. Each case is the answer, the DNs found for the account name, the
// group members, the expected error and the logged reason.
$jane    = 'CN=jane,OU=People,DC=corp,DC=test';
$away    = 'CN=jane,OU=People,DC=other,DC=corp,DC=test';
$nothing = 'no directory entry was found for the bind name';

[$result, , , $raw] = cld_ldap_run('Authenticate', ['dn' => '<username>@example.test'] + $group, [
	'whoami'      => 'u:CORP\jane',
	'read'        => new LDAP\Result(),
	'get_entries' => ['count' => 1, 0 => ['count' => 0]],
	'get_dn'      => $jane,
	'compare'     => [$jane => true],
] + $other);
$searches = array_filter($raw, static fn (array $call) : bool => $call[0] === 'search');
cld_check('without a configuration context the lookup requires both principal and account', [
	$result['error_num'],
	array_column(array_column($searches, 1), 2),
], [0, ['(&(userPrincipalName=jane@example.test)(sAMAccountName=jane))']]);

/**
 * Sign in against a forest with the domains CORP and OTHER. $own and $taken are
 * the attributes in which the bound entry and another entry hold the user name,
 * and $failed is the LDAP error of the search for that other entry.
 */
$forest = static function (string $name, string|false $identity, array $accounts, array $members, int $errno = 0, array $principals = [], array $own = [], array $taken = [], int $failed = 0, string $user = 'jane') use ($group) : array {
	$GLOBALS['cld_log']   = [];
	$filters              = static fn () : array => array_column(array_column(array_values(array_filter($GLOBALS['cld_ldap']['calls'], static fn (array $call) : bool => $call[0] === 'search')), 1), 2);
	$last                 = static fn () : string => (string) (array_slice($filters(), -1)[0] ?? '');
	$step                 = static fn () : array => array_slice(array_values(array_filter($GLOBALS['cld_ldap']['calls'], static fn (array $call) : bool => $call[0] === 'read' || $call[0] === 'search')), -1)[0];
	// the bound entry is read before the search for another entry with the user name
	$checked                  = static fn () : bool => array_filter(array_column(array_column(array_filter($GLOBALS['cld_ldap']['calls'], static fn (array $call) : bool => $call[0] === 'read'), 1), 1)) !== [];
	[$result, $calls, , $raw] = cld_ldap_run('Authenticate', ['dn' => $name, 'username' => $user] + $group, [
		'whoami'        => $identity,
		'read'          => new LDAP\Result(),
		'search'        => static fn () : ?object => ($checked() ? $failed === 1 : $errno === 1 && str_starts_with($last(), '(sAMAccountName')) ? null : new LDAP\Result(),
		'errno'         => static fn () : int => $checked() ? $failed : (str_starts_with($last(), '(sAMAccountName') ? $errno : 0),
		'get_entries'   => static function () use ($last, $accounts) : array {
			if ($last() === '') {
				return ['count' => 1, 0 => ['configurationnamingcontext' => ['count' => 1, 0 => 'CN=Configuration,DC=corp,DC=test']]];
			}

			if (preg_match('/nETBIOSName=(\w+)/', $last(), $matches) === 1) {
				$domain = ['CORP' => 'DC=corp,DC=test', 'OTHER' => 'DC=other,DC=corp,DC=test'][$matches[1]] ?? null;

				return $domain === null ? ['count' => 0] : ['count' => 1, 0 => ['ncname' => ['count' => 1, 0 => $domain]]];
			}

			return ['count' => count($accounts)] + array_map(static fn (string $dn) : array => ['dn' => $dn], $accounts);
		},
		'count_entries' => static fn () : int => $checked() ? preg_match('/\((' . implode('|', $step()[0] === 'read' ? $own : $taken) . ')=jane\)/', $step()[1][2]) : count($principals),
		'first_entry'   => 'entry',
		'get_dn'        => $principals[0] ?? null,
		'compare'       => $members,
	]);

	return [$result['error_num'], implode("\n", preg_grep('/group membership/', $GLOBALS['cld_log'])), $filters(), $calls, array_column(array_column(array_filter($raw, static fn (array $call) : bool => $call[0] === 'read'), 1), 2)];
};

foreach (['<username>@example.test', 'CORP\<username>', '<username>'] as $name) {
	foreach ([
		'a member'                                  => [['u:CORP\jane', [$jane], [$jane => true]], 0, ''],
		'not a member'                              => [['u:CORP\jane', [$jane], []], 8, ''],
		'the same name in another domain'           => [['u:CORP\jane', [$away, $jane], [$away => true]], 8, ''],
		'a member beside another domain'            => [['u:CORP\jane', [$away, $jane], [$jane => true]], 0, ''],
		'only the other domain is found'            => [['u:CORP\jane', [$away], [$away => true]], 8, $nothing],
		'bound in the other domain'                 => [['u:OTHER\jane', [$jane], [$jane => true]], 8, $nothing],
		'one entry from a partial search'           => [['u:CORP\jane', [$jane], [$jane => true], 4], 0, ''],
		'two entries in the domain'                 => [['u:CORP\jane', [$jane, 'CN=x,DC=corp,DC=test'], [$jane => true]], 8, 'more than one directory entry matches'],
		'a failed account search'                   => [['u:CORP\jane', [], [$jane => true], 1], 8, 'the search did not complete, LDAP error 1'],
		'a failed account search and a listed name' => [['u:CORP\jane', [], ['jane' => true], 1], 0, ''],
		'no entry and a listed name'                => [['u:CORP\jane', [], ['jane' => true]], 0, ''],
		'an unknown domain'                         => [['u:FAR\jane', [$jane], [$jane => true]], 8, $nothing],
		'an unknown domain and a principal name'    => [['u:FAR\jane', [$away], [$jane => true], 0, [$jane]], 0, ''],
		'a DN'                                      => [['dn:' . $jane, [], [$jane => true], 0, [], ['sAMAccountName']], 0, ''],
		'a DN outside the group'                    => [['dn:' . $away, [$jane], [$jane => true], 0, [], ['sAMAccountName']], 8, ''],
		'an empty answer and a principal name'      => [['', [], [$jane => true], 0, [$jane]], 0, ''],
		'an empty DN and a principal name'          => [['dn:', [], [$jane => true], 0, [$jane]], 0, ''],
		'a name without a domain'                   => [['u:jane', [$jane], [$jane => true]], 8, $nothing],
		'the operation is refused'                  => [[false, [$jane], [$jane => true]], 8, $nothing],
	] as $label => [$arguments, $expected_error, $reason]) {
		[$error_num, $logged, , $calls] = $forest($name, ...$arguments);
		cld_check($name . ' bound as ' . $label, [$error_num, $reason === '' ? $logged === '' : str_contains($logged, $reason), $calls[1]], [$expected_error, true, 'whoami']);
	}
}

// A bare name that belongs to another account, such as its display name.
foreach ([
	'the entry of the other account' => [['CN=mallory,DC=corp,DC=test'], 'the user name is not a name of the entry that signed in'],
	'no entry'                       => [[], $nothing],
] as $label => [$accounts, $reason]) {
	[$error_num, $logged] = $forest('<username>', 'u:CORP\mallory', $accounts, ['jane' => true]);
	cld_check('a listed name used by another account with ' . $label, [$error_num, str_contains($logged, $reason)], [8, true]);
}

// A bare name of another account counts only when it is the account name, uid or cn
// of the bound entry. An account name of another entry wins over the uid and cn.
$bound  = 'CN=mallory,DC=corp,DC=test';
$entry  = [$bound => true];
$reason = 'the user name is not a name of the entry that signed in';

foreach (['u:CORP\mallory', 'dn:' . $bound] as $identity) {
	foreach ([
		'another attribute, such as a display name'       => [[], [], 0, $entry + ['jane' => true], 8],
		'its account name in another spelling'            => [['sAMAccountName'], ['sAMAccountName'], 0, $entry, 0],
		'its uid'                                         => [['uid'], ['uid'], 0, $entry, 0],
		'its uid, the account name of another entry'      => [['uid'], ['sAMAccountName'], 0, $entry, 8],
		'its cn'                                          => [['cn'], ['cn'], 0, $entry, 0],
		'its cn, with the group listing the user name'    => [['cn'], [], 0, ['jane' => true], 0],
		'its cn, the account name of another entry'       => [['cn'], ['sAMAccountName'], 0, $entry, 8],
		'its cn, the uid of another entry'                => [['cn'], ['uid'], 0, $entry, 8],
		'its cn, with a partial search for another entry' => [['cn'], [], 4, $entry, 8],
		'its cn, with a failed search for another entry'  => [['cn'], [], 1, $entry, 8],
	] as $label => [$own, $taken, $failed, $members, $expected_error]) {
		[$error_num, $logged, , $calls] = $forest('<username>', $identity, [$bound], $members, 0, [], $own, $taken, $failed);
		cld_check($identity . ' with ' . $label, [$error_num, $expected_error === 0 ? $logged === '' : str_contains($logged, $reason) && !in_array('compare', $calls, true)], [$expected_error, true]);
	}
}

// The bind name holds the user name escaped, which can add a backslash.
foreach (['Doe, Jane', 'jane ', ' jane', 'ja(ne)*'] as $user) {
	[$error_num, $logged, , , $reads] = $forest('<username>', 'u:CORP\mallory', [$bound], $entry, 0, [], [], [], 0, $user);
	cld_check('the bare name "' . $user . '"', [$error_num, str_contains($logged, $reason)], [8, true]);
}

cld_check('the user name is escaped when it is compared with the entry', $reads, ['(objectClass=*)', '(sAMAccountName=ja\28ne\29\2a)', '(uid=ja\28ne\29\2a)', '(cn=ja\28ne\29\2a)']);

foreach ([['<username>', 'jane@example.test'], ['<username>', 'CORP\jane'], ['<username>@example.test', 'jane'], ['CORP\<username>', 'jane']] as [$name, $user]) {
	[$error_num, , , , $reads] = $forest($name, 'u:CORP\mallory', [$bound], $entry, 0, [], [], [], 0, $user);
	cld_check($name . ' is not compared with the entry for ' . $user, [$error_num, $reads], [0, ['(objectClass=*)']]);
}

[$error_num] = $forest('<username>@example.test', 'u:CORP\jdoe', ['CN=jdoe,DC=corp,DC=test'], ['CN=jdoe,DC=corp,DC=test' => true]);
cld_check('the principal name of an account with another name', $error_num, 0);

$GLOBALS['cld_no_whoami'] = true;
[$error_num, , , $calls]  = $forest('<username>@example.test', 'u:CORP\other', [], [$jane => true], 0, [$jane]);
unset($GLOBALS['cld_no_whoami']);
cld_check('the bind name is looked up when PHP cannot ask who is bound', [$error_num, in_array('whoami', $calls, true)], [0, false]);

// Search closes the connection on the bind-only and missing-credential returns.
[$result, $calls, $left] = cld_ldap_run('Search', ['dn' => 'uid=<username>,dc=example', 'username' => 'jane', 'mode' => 0], []);
cld_check('bind-only search closes the connection', [$result['error_num'], $result['dn'], $calls, $left], [0, 'uid=jane,dc=example', ['close'], []]);

[$result, $calls, $left] = cld_ldap_run('Search', ['username' => 'jane', 'mode' => 2], []);
cld_check('specific search without credentials closes the connection', [$result['error_num'], $calls, $left], [16, ['close'], []]);

// Search reads the entry count only when the directory returned one. A search
// that could not run is a directory error that notifies the administrator; a
// search that ran and found nobody is an ordinary failed login (#7458).
\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/auth.php', 'auth_ldap_directory_failed', __NAMESPACE__);

foreach ([
	'one user'      => [new LDAP\Result(), ['count' => 1, '0' => ['dn' => 'uid=jane,dc=example']], 0, 'uid=jane,dc=example', false],
	'two users'     => [new LDAP\Result(), ['count' => 2], 13, '', false],
	'no entries'    => [new LDAP\Result(), ['count' => 0], 15, '', false],
	'no count'      => [new LDAP\Result(), [], 15, '', false],
	'failed entry'  => [new LDAP\Result(), null, 18, '', true],
	'failed search' => [null, null, 18, '', true],
] as $label => [$search, $entries, $error, $dn, $directory]) {
	[$result] = cld_ldap_run('Search', ['username' => 'jane', 'mode' => 1, 'search_filter' => '(uid=<username>)'], ['search' => $search, 'get_entries' => $entries]);
	cld_check('search ' . $label, [$result['error_num'], $result['dn'], auth_ldap_directory_failed($result)], [$error, $dn, $directory]);
}

// Getcn returns each requested attribute that has a name, matched case-insensitively.
$entry = ['count' => 1, 0 => ['displayname' => [0 => 'Jane Doe']]];

foreach ([
	'name and missing mail' => [['displayName', 'mail'], ['displayName' => 'Jane Doe', 'mail' => '']],
	'no name attribute'     => [['', 'mail'], ['mail' => '']],
	'no attributes'         => [[], []],
] as $label => [$cn, $expected]) {
	[$result] = cld_ldap_run('Getcn', ['username' => 'jane', 'mode' => 1, 'cn' => $cn], ['search' => new LDAP\Result(), 'get_entries' => $entry]);
	cld_check('getcn ' . $label, [$result['error_num'], $result['cn']], [0, $expected]);
}

if ($failures) {
	throw new RuntimeException(implode("\n", $failures));
}

print json_encode(['passed' => $passed], JSON_THROW_ON_ERROR) . "\n";
