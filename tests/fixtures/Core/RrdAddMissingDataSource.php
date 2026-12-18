<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\RrdAddMissingDataSource;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * 'Add Missing Data Sources' adds the Data Sources an update template names but the RRDfile lacks,
 * when Cacti defines them, with 'rrdtool tune' and retries the update, on both the poller and the
 * Boost update paths.  The production functions run against a simulated RRDtool that tracks the
 * Data Sources in each RRDfile.
 */

$root = dirname(__DIR__, 3);
require_once $root . '/include/global_constants.php';

$GLOBALS['data_source_types'] = [1 => 'GAUGE', 2 => 'COUNTER', 3 => 'DERIVE', 4 => 'ABSOLUTE', 5 => 'COMPUTE', 6 => 'DCOUNTER', 7 => 'DDERIVE'];

function check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new \RuntimeException($message);
	}
}

function cacti_escapeshellarg(string $value) : string {
	return "'" . $value . "'";
}

function unquote(string $value) : string {
	return trim($value, "'");
}

/**
 * Simulated RRDtool: 'info' lists a file's Data Sources, 'tune ... DS:' adds one unless the file is
 * read-only, and 'update' succeeds only when every template Data Source is in the file.
 */
function rrdtool_execute(string $command, bool $log_to_stdout, int $output_flag, mixed $rrdtool_pipe = null, string $logopt = 'WEBLOG') : mixed {
	$GLOBALS['fixture_commands'][] = $command;

	if (str_starts_with($command, 'update ')) {
		$GLOBALS['fixture_updates'][] = [$command, $log_to_stdout, $logopt];
	}

	$parts                         = explode(' ', $command);
	$file                          = unquote($parts[1] ?? '');

	switch ($parts[0]) {
		case 'info':
			if (!isset($GLOBALS['fixture_files'][$file])) {
				return false;
			}

			$info = "filename = \"$file\"\n";

			foreach ($GLOBALS['fixture_files'][$file] as $ds) {
				$info .= "ds[$ds].index = 0\nds[$ds].type = \"GAUGE\"\n";
			}

			return $info;
		case 'tune':
			if (in_array($file, $GLOBALS['fixture_read_only'], true)) {
				return false;
			}

			$GLOBALS['fixture_files'][$file][] = explode(':', $parts[2])[1];

			if (isset($GLOBALS['fixture_stat'][$file])) {
				$GLOBALS['fixture_stat'][$file]['uid']  = $GLOBALS['fixture_poller']['uid'];
				$GLOBALS['fixture_stat'][$file]['gid']  = $GLOBALS['fixture_poller']['gid'];
				$GLOBALS['fixture_stat'][$file]['mode'] = $GLOBALS['fixture_poller']['mode'] ?? $GLOBALS['fixture_stat'][$file]['mode'];
			}

			return true;
		case 'update':
			$template = preg_match('/--template (\S+)/', $command, $matches) ? explode(':', $matches[1]) : $GLOBALS['fixture_files'][$file];

			return array_diff($template, $GLOBALS['fixture_files'][$file] ?? []) === [] ? '' : false;
	}

	return false;
}

function read_config_option(string $name) : mixed {
	return $GLOBALS['fixture_settings'][$name] ?? '';
}

function get_rrdtool_version() : string {
	return $GLOBALS['fixture_rrdtool_version'];
}

function cacti_version_compare(string $left, string $right, string $operator) : bool {
	return version_compare($left, $right, $operator);
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP', int $level = 0) : void {
	$GLOBALS['fixture_log'][] = $message;
}

function rrdtool_command_log_context(string $command) : string {
	return $command;
}

function rrdtool_file_exists(string $path, mixed $rrdtool_pipe = null) : bool {
	return true;
}

function file_exists(string $path) : bool {
	return true;
}

function boost_debug(string $message) : void {
}

function is_link(string $path) : bool {
	// a path in fixture_swap reports a regular file that many times, then a symbolic link
	if (($GLOBALS['fixture_swap'][$path] ?? 0) > 0) {
		$GLOBALS['fixture_swap'][$path]--;

		return false;
	}

	return isset($GLOBALS['fixture_swap'][$path]) || in_array($path, $GLOBALS['fixture_links'] ?? [], true);
}

function is_file(string $path) : bool {
	return isset($GLOBALS['fixture_stat'][$path]);
}

function stat(string $path) : array|false {
	return $GLOBALS['fixture_stat'][$path] ?? false;
}

function lstat(string $path) : array|false {
	return isset($GLOBALS['fixture_stat'][$path]) ? $GLOBALS['fixture_stat'][$path] + ['nlink' => $GLOBALS['fixture_nlink'][$path] ?? 1] : false;
}

function clearstatcache(bool $clear_realpath_cache = false, string $filename = '') : void {
}

function posix_getuid() : int {
	return $GLOBALS['fixture_poller']['root'] ? 0 : $GLOBALS['fixture_poller']['uid'];
}

function fileowner(string $path) : int|false {
	return $GLOBALS['fixture_stat'][$path]['uid'] ?? false;
}

function filegroup(string $path) : int|false {
	return $GLOBALS['fixture_stat'][$path]['gid'] ?? false;
}

function fileperms(string $path) : int|false {
	return $GLOBALS['fixture_stat'][$path]['mode'] ?? false;
}

function chown(string $path, int $uid) : bool {
	throw new \RuntimeException('chown() follows a symbolic link');
}

function chgrp(string $path, int $gid) : bool {
	throw new \RuntimeException('chgrp() follows a symbolic link');
}

function lchown(string $path, int $uid) : bool {
	if (!$GLOBALS['fixture_poller']['root']) {
		return false;
	}

	$GLOBALS['fixture_stat'][$path]['uid'] = $uid;

	return true;
}

function lchgrp(string $path, int $gid) : bool {
	if (!$GLOBALS['fixture_poller']['root'] && !in_array($gid, $GLOBALS['fixture_poller']['groups'], true)) {
		return false;
	}

	$GLOBALS['fixture_stat'][$path]['gid'] = $gid;

	return true;
}

function chmod(string $path, int $mode) : bool {
	$GLOBALS['fixture_chmod'][]             = $path;
	$GLOBALS['fixture_stat'][$path]['mode'] = 0100000 | $mode;

	return true;
}
function db_fetch_row_prepared(string $sql, array $params = []) : array {
	if (str_contains($sql, 'FROM data_local')) {
		return $GLOBALS['fixture_no_data_local'] ? [] : ['host_id' => 3, 'snmp_query_id' => 4, 'snmp_index' => '5'];
	}

	return $GLOBALS['fixture_ds_rows'][$params[1] ?? ''] ?? [];
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	return false;
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return str_contains($sql, 'host_snmp_cache') ? [['field_name' => 'ifHighSpeed', 'field_value' => '10']] : [];
}

function array_rekey(array $array, string $key, string $value) : array {
	return array_column($array, $value, $key);
}

function substitute_snmp_query_data(string $string, int $host_id, int $snmp_query_id, string $snmp_index) : string {
	return $string === '|query_ifMaxValue|' ? '5000' : ($string === '|query_ifZero|' ? '0' : $string);
}

function rrd_is_realtime_cache_file(string $path) : bool {
	return false;
}

function rrd_path_is_writable_location(string $path, string $logopt = 'POLLER') : bool {
	return true;
}

foreach (['rrdtool_valid_ds_name', 'rrdtool_update_values', 'rrdtool_function_update', 'rrdtool_file_ds_names', 'rrdtool_missing_ds_spec', 'rrdtool_restore_file_ownership', 'rrdtool_add_missing_ds', 'rrdtool_tune_ds_add_spec', 'rrdtool_function_interface_speed'] as $function) {
	\cacti_fixture_source_function($root . '/lib/rrd.php', $function, __NAMESPACE__);
}

\cacti_fixture_source_function($root . '/lib/boost.php', 'boost_rrdtool_function_update', __NAMESPACE__);

$gauge = ['data_source_type_id' => 1, 'rrd_heartbeat' => 600, 'rrd_minimum' => '0', 'rrd_maximum' => 'U'];

$GLOBALS['fixture_ds_rows'] = [
	'extra'   => $gauge,
	'extra2'  => $gauge,
	'123'     => $gauge,
	'qzero'   => ['data_source_type_id' => 2, 'rrd_heartbeat' => 600, 'rrd_minimum' => '0', 'rrd_maximum' => '|query_ifZero|'],
	'spaced'  => ['data_source_type_id' => 1, 'rrd_heartbeat' => ' 300 ', 'rrd_minimum' => ' 5 ', 'rrd_maximum' => ' 10 '],
	'badhb'   => ['data_source_type_id' => 1, 'rrd_heartbeat' => '6e2', 'rrd_minimum' => '0', 'rrd_maximum' => 'U'],
	'compute' => ['data_source_type_id' => 5, 'rrd_heartbeat' => 600, 'rrd_minimum' => '0', 'rrd_maximum' => 'U'],
	'sci'     => ['data_source_type_id' => 1, 'rrd_heartbeat' => 600, 'rrd_minimum' => '-1e3', 'rrd_maximum' => '1e12'],
	'half'    => ['data_source_type_id' => 1, 'rrd_heartbeat' => 600, 'rrd_minimum' => '.5', 'rrd_maximum' => '5.'],
	'speed'   => ['data_source_type_id' => 2, 'rrd_heartbeat' => 600, 'rrd_minimum' => '0', 'rrd_maximum' => '|query_ifSpeed|'],
	'field'   => ['data_source_type_id' => 3, 'rrd_heartbeat' => 600, 'rrd_minimum' => '0', 'rrd_maximum' => '|query_ifMaxValue|'],
	'gauge'   => ['data_source_type_id' => 1, 'rrd_heartbeat' => 300, 'rrd_minimum' => '10', 'rrd_maximum' => '5'],
	'counter' => ['data_source_type_id' => 2, 'rrd_heartbeat' => 300, 'rrd_minimum' => '10', 'rrd_maximum' => '5'],
	'badtype' => ['data_source_type_id' => 99, 'rrd_heartbeat' => 300, 'rrd_minimum' => '0', 'rrd_maximum' => 'U'],
];
$GLOBALS['fixture_ds_rows'] += array_fill_keys(['extra-ds', '-' . str_repeat('a', 18), str_repeat('b', 20), 'extra.ds'], $gauge);
$GLOBALS['fixture_no_data_local']   = false;
$GLOBALS['fixture_stat']            = [];
$GLOBALS['fixture_poller']          = ['root' => false, 'uid' => 1000, 'gid' => 1000, 'groups' => [1000, 48]];
$GLOBALS['fixture_read_only']       = [];
$GLOBALS['fixture_rrdtool_version'] = '1.7.2';

function reset_fixture(string $setting, array $files, string $storage = '') : void {
	$GLOBALS['fixture_settings'] = ['rrd_add_missing_ds' => $setting, 'storage_location' => $storage];
	$GLOBALS['fixture_files']    = $files;
	$GLOBALS['fixture_commands'] = [];
	$GLOBALS['fixture_log']      = [];
}

function tunes() : array {
	return array_values(preg_grep('/^tune /', $GLOBALS['fixture_commands']));
}

function poller_update(string $file, array $fields) : int {
	return rrdtool_function_update([$file => ['local_data_id' => 7, 'times' => [1700000010 => $fields]]], null);
}

// Setting off: the update fails and nothing is tuned.
reset_fixture('', ['/rra/off.rrd' => ['traffic_in']]);
check(poller_update('/rra/off.rrd', ['traffic_in' => 1, 'extra' => 1]) === 0, 'the poller update fails while the setting is off');
check(tunes() === [], 'nothing is tuned while the setting is off');

// Setting on, poller path: both missing Data Sources are added before the single retry.
reset_fixture('on', ['/rra/poller.rrd' => ['traffic_in']]);
check(poller_update('/rra/poller.rrd', ['traffic_in' => 1, 'extra' => 1, 'extra2' => 1]) === 1, 'the poller update succeeds after the repair');
check(tunes() === ["tune '/rra/poller.rrd' DS:extra:GAUGE:600:0:U", "tune '/rra/poller.rrd' DS:extra2:GAUGE:600:0:U"], 'both missing Data Sources are tuned in');
check(count(preg_grep('/was automatically added/', $GLOBALS['fixture_log'])) === 2, 'each added Data Source is logged');

check(array_column($GLOBALS['fixture_updates'], 2) === ['POLLER', 'POLLER', 'POLLER'], 'poller retains its logging context across repair');

// Setting on, Boost path with a template, then without one.
$GLOBALS['fixture_updates'] = [];
reset_fixture('on', ['/rra/boost.rrd' => ['traffic_in']]);
$values = '1700000010:1:1';
check(boost_rrdtool_function_update(7, '/rra/boost.rrd', 'traffic_in:extra', $values) === 'OK', 'the Boost update succeeds after the repair');
check(tunes() === ["tune '/rra/boost.rrd' DS:extra:GAUGE:600:0:U"], 'Boost tunes in the missing Data Source');
$values = '1700000020:2:2';
check(boost_rrdtool_function_update(7, '/rra/boost.rrd', '', $values) === 'OK', 'a Boost update without a template still runs');

$retry = ["update '/rra/boost.rrd' --skip-past-updates --template traffic_in:extra 1700000010:1:1", false, 'BOOST'];
check($GLOBALS['fixture_updates'] === [$retry, $retry, ["update '/rra/boost.rrd' --skip-past-updates 1700000020:2:2", false, 'BOOST']], 'Boost retries the same command once and omits empty templates');

// A Data Source Cacti does not define is reported and not added.
reset_fixture('on', ['/rra/undefined.rrd' => ['traffic_in']]);
$values = '1700000010:1:1';
check(boost_rrdtool_function_update(7, '/rra/undefined.rrd', 'traffic_in:unknown', $values) !== 'OK', 'an undefined Data Source still fails the update');
check(tunes() === [], 'an undefined Data Source is not tuned in');
check(preg_grep('/Cacti does not define that Data Source/', $GLOBALS['fixture_log']) !== [], 'an undefined Data Source is logged');

// No retry for an unreadable RRDfile, an empty template, nothing missing, or a failed tune.
reset_fixture('on', ['/rra/complete.rrd' => ['traffic_in'], '/rra/readonly.rrd' => ['traffic_in']]);
$GLOBALS['fixture_read_only'] = ['/rra/readonly.rrd'];
check(rrdtool_add_missing_ds(7, '/rra/absent.rrd', 'traffic_in:extra') === false, 'an unreadable RRDfile is not repaired');
check(rrdtool_add_missing_ds(7, '/rra/complete.rrd', '') === false, 'an update without a template is not repaired');
check(rrdtool_add_missing_ds(7, '/rra/complete.rrd', 'traffic_in') === false, 'an RRDfile with every Data Source is not repaired');
check(rrdtool_add_missing_ds(7, '/rra/readonly.rrd', 'traffic_in:extra') === false, 'a failed tune does not trigger a retry');
check(preg_grep("/ERROR: Unable to add missing Data Source 'extra'/", $GLOBALS['fixture_log']) !== [], 'a failed tune is logged');

// The stored RRDtool version does not gate the repair; every supported release can tune a Data Source in.
reset_fixture('on', ['/rra/old.rrd' => ['traffic_in']]);
$GLOBALS['fixture_rrdtool_version'] = '1.4.9';
check(rrdtool_add_missing_ds(7, '/rra/old.rrd', 'traffic_in:extra') === true, 'the repair does not depend on the stored RRDtool version');
check(preg_grep('/requires RRDtool 1.5 or later/', $GLOBALS['fixture_log']) === [], 'no RRDtool version limit is logged');
$GLOBALS['fixture_rrdtool_version'] = '1.7.2';

// The Data Source definition resolves its maximum as RRDfile creation does.
check(rrdtool_missing_ds_spec(7, 'speed') === 'DS:speed:COUNTER:600:0:10000000', 'an interface speed maximum is resolved');
check(rrdtool_missing_ds_spec(7, 'field') === 'DS:field:DERIVE:600:0:5000', 'a data query field maximum is resolved');
check(rrdtool_missing_ds_spec(7, 'gauge') === 'DS:gauge:GAUGE:300:10:U', 'a GAUGE maximum below its minimum becomes U');
check(rrdtool_missing_ds_spec(7, 'counter') === 'DS:counter:COUNTER:300:10:11', 'a COUNTER maximum below its minimum becomes minimum plus one');
check(rrdtool_missing_ds_spec(7, 'badtype') === false, 'an unknown Data Source type is not used');
check(rrdtool_missing_ds_spec(7, 'nothing') === false, 'a Data Source Cacti does not define has no definition');

$GLOBALS['fixture_no_data_local'] = true;
check(rrdtool_missing_ds_spec(8, 'field') === 'DS:field:DERIVE:600:0:5000', 'a data query field maximum is resolved without a data_local row');

// A non-root poller restores the group RRDtool's replacement file lost; the mode is kept.
reset_fixture('on', ['/rra/group.rrd' => ['traffic_in']]);
$GLOBALS['fixture_stat']['/rra/group.rrd'] = ['uid' => 1000, 'gid' => 48, 'mode' => 0100660];
check(rrdtool_add_missing_ds(7, '/rra/group.rrd', 'traffic_in:extra') === true, 'the Data Source is added');
check($GLOBALS['fixture_stat']['/rra/group.rrd']['gid'] === 48 && $GLOBALS['fixture_stat']['/rra/group.rrd']['uid'] === 1000, 'the web group is restored for a non-root poller');

// A root poller restores the owner and group, and a changed mode is restored.
$GLOBALS['fixture_poller'] = ['root' => true, 'uid' => 0, 'gid' => 0, 'mode' => 0100600, 'groups' => []];
reset_fixture('on', ['/rra/root.rrd' => ['traffic_in']]);
$GLOBALS['fixture_stat']['/rra/root.rrd'] = ['uid' => 48, 'gid' => 48, 'mode' => 0100640];
check(rrdtool_add_missing_ds(7, '/rra/root.rrd', 'traffic_in:extra') === true, 'the Data Source is added as root');
check($GLOBALS['fixture_stat']['/rra/root.rrd'] === ['uid' => 48, 'gid' => 48, 'mode' => 0100640], 'root restores the owner, group and mode');

// A group the poller does not belong to cannot be restored, and that is logged.
$GLOBALS['fixture_poller'] = ['root' => false, 'uid' => 1000, 'gid' => 1000, 'groups' => [1000]];
reset_fixture('on', ['/rra/foreign.rrd' => ['traffic_in']]);
$GLOBALS['fixture_stat']['/rra/foreign.rrd'] = ['uid' => 1000, 'gid' => 999, 'mode' => 0100660];
check(rrdtool_add_missing_ds(7, '/rra/foreign.rrd', 'traffic_in:extra') === true, 'the Data Source is still added');
check(preg_grep('/previous owner, group or mode could not be restored/', $GLOBALS['fixture_log']) !== [], 'an unrestorable group is logged');

// Remote storage leaves the RRDfile ownership to the proxy.
reset_fixture('on', ['/rra/remote.rrd' => ['traffic_in']], '1');
$GLOBALS['fixture_stat']['/rra/remote.rrd'] = ['uid' => 1000, 'gid' => 48, 'mode' => 0100660];
check(rrdtool_add_missing_ds(7, '/rra/remote.rrd', 'traffic_in:extra') === true, 'the Data Source is added on remote storage');
check($GLOBALS['fixture_stat']['/rra/remote.rrd']['gid'] === 1000, 'remote storage ownership is not touched locally');

// A numeric Data Source name is compared as a string.
reset_fixture('on', ['/rra/numeric.rrd' => ['traffic_in']]);
check(rrdtool_add_missing_ds(7, '/rra/numeric.rrd', 'traffic_in:123') === true, 'a numeric Data Source name is added');
check(preg_grep("/Data Source '123' was missing/", $GLOBALS['fixture_log']) !== [], 'a numeric Data Source is logged as added');

// A repeated failure with an already checked template does not read the RRDfile again.
reset_fixture('on', ['/rra/checked.rrd' => ['traffic_in']]);
rrdtool_add_missing_ds(7, '/rra/checked.rrd', 'traffic_in');
$infos = count(preg_grep('/^info /', $GLOBALS['fixture_commands']));
check(rrdtool_add_missing_ds(7, '/rra/checked.rrd', 'traffic_in') === false, 'an already checked template is not repaired');
check(count(preg_grep('/^info /', $GLOBALS['fixture_commands'])) === $infos, 'an already checked template does not read the RRDfile');

check(rrdtool_missing_ds_spec(7, 'qzero') === 'DS:qzero:COUNTER:600:0:U', 'a query maximum of 0 becomes U, as in RRDfile creation');
check(rrdtool_missing_ds_spec(7, 'spaced') === 'DS:spaced:GAUGE:300:5:10', 'surrounding whitespace is trimmed');
check(rrdtool_missing_ds_spec(7, 'badhb') === false, 'a heartbeat outside the RRDtool grammar is rejected');
check(rrdtool_missing_ds_spec(7, 'compute') === false, 'a COMPUTE Data Source is not added');
check(rrdtool_missing_ds_spec(7, 'sci') === 'DS:sci:GAUGE:600:-1e3:1e12', 'exponent bounds are accepted');
check(rrdtool_missing_ds_spec(7, 'half') === 'DS:half:GAUGE:600:.5:5.', 'bounds without a leading or trailing digit are accepted');

// A non-root poller cannot give the RRDfile back to another owner, and that is logged.
$GLOBALS['fixture_poller'] = ['root' => false, 'uid' => 1000, 'gid' => 1000, 'groups' => [1000, 48]];
reset_fixture('on', ['/rra/owner.rrd' => ['traffic_in']]);
$GLOBALS['fixture_stat']['/rra/owner.rrd'] = ['uid' => 48, 'gid' => 48, 'mode' => 0100660];
check(rrdtool_add_missing_ds(7, '/rra/owner.rrd', 'traffic_in:extra') === true, 'the Data Source is added for another owner');
check(preg_grep('/previous owner, group or mode could not be restored/', $GLOBALS['fixture_log']) !== [], 'an unrestorable owner is logged');

// An RRDfile that is no longer a regular file after the tune is not changed.
reset_fixture('on', ['/rra/gone.rrd' => ['traffic_in']]);
check(rrdtool_restore_file_ownership('/rra/gone.rrd', ['uid' => 1000, 'gid' => 48, 'mode' => 0100660]) === false, 'a missing RRDfile is not changed');
check(preg_grep('/no longer a regular file/', $GLOBALS['fixture_log']) !== [], 'a missing RRDfile is logged');
// A path replaced by a symbolic link after the first check is not given a mode, and the target keeps its own.
$GLOBALS['fixture_poller'] = ['root' => true, 'uid' => 0, 'gid' => 0, 'groups' => []];
reset_fixture('on', ['/rra/swapped.rrd' => ['traffic_in']]);
$GLOBALS['fixture_stat']['/rra/swapped.rrd'] = ['uid' => 1000, 'gid' => 1000, 'mode' => 0100600];
$GLOBALS['fixture_swap']                     = ['/rra/swapped.rrd' => 1];
$GLOBALS['fixture_chmod']                    = [];
check(rrdtool_restore_file_ownership('/rra/swapped.rrd', ['uid' => 48, 'gid' => 48, 'mode' => 0100660]) === false, 'a path replaced by a symbolic link is not restored');
check($GLOBALS['fixture_chmod'] === [] && $GLOBALS['fixture_stat']['/rra/swapped.rrd']['mode'] === 0100600, 'a symbolic link is not given a mode');
check(preg_grep('/no longer a regular file/', $GLOBALS['fixture_log']) !== [], 'a path replaced by a symbolic link is logged');
$GLOBALS['fixture_swap'] = [];

// An RRDfile that stays a regular file is given its mode.
$GLOBALS['fixture_chmod'] = [];
reset_fixture('on', ['/rra/mode.rrd' => ['traffic_in']]);
$GLOBALS['fixture_stat']['/rra/mode.rrd'] = ['uid' => 48, 'gid' => 48, 'mode' => 0100600];
check(rrdtool_restore_file_ownership('/rra/mode.rrd', ['uid' => 48, 'gid' => 48, 'mode' => 0100660]) === true, 'a regular file is given its mode');
check($GLOBALS['fixture_chmod'] === ['/rra/mode.rrd'] && $GLOBALS['fixture_stat']['/rra/mode.rrd']['mode'] === 0100660, 'the mode is restored');

// An RRDfile with another hard link is not changed, because the link shares its inode.
reset_fixture('on', ['/rra/hard.rrd' => ['traffic_in']]);
$GLOBALS['fixture_stat']['/rra/hard.rrd'] = ['uid' => 1000, 'gid' => 1000, 'mode' => 0100600];
$GLOBALS['fixture_nlink']                 = ['/rra/hard.rrd' => 2];
$GLOBALS['fixture_chmod']                 = [];
check(rrdtool_restore_file_ownership('/rra/hard.rrd', ['uid' => 48, 'gid' => 48, 'mode' => 0100660]) === false, 'a hard-linked RRDfile is not restored');
check($GLOBALS['fixture_chmod'] === [] && $GLOBALS['fixture_stat']['/rra/hard.rrd'] === ['uid' => 1000, 'gid' => 1000, 'mode' => 0100600], 'a hard-linked RRDfile is not changed');
check(preg_grep('/no longer a regular file/', $GLOBALS['fixture_log']) !== [], 'a hard-linked RRDfile is logged');
$GLOBALS['fixture_nlink'] = [];

// Only the permission bits are restored, never setuid, setgid or sticky.
reset_fixture('on', ['/rra/setuid.rrd' => ['traffic_in']]);
$GLOBALS['fixture_stat']['/rra/setuid.rrd'] = ['uid' => 48, 'gid' => 48, 'mode' => 0100600];
check(rrdtool_restore_file_ownership('/rra/setuid.rrd', ['uid' => 48, 'gid' => 48, 'mode' => 0107660]) === true, 'a mode with special bits is restored');
check($GLOBALS['fixture_stat']['/rra/setuid.rrd']['mode'] === 0100660, 'the setuid, setgid and sticky bits are not restored');

// A symbolic link is never tuned, so neither the link nor its target is replaced.
reset_fixture('on', ['/rra/link.rrd' => ['traffic_in']]);
$GLOBALS['fixture_links'] = ['/rra/link.rrd'];
check(rrdtool_add_missing_ds(7, '/rra/link.rrd', 'traffic_in:extra') === false, 'a symbolic link is not repaired');
check(tunes() === [], 'a symbolic link is not tuned');
check(preg_grep('/The RRDfile is a symbolic link/', $GLOBALS['fixture_log']) !== [], 'a symbolic link is logged');
$GLOBALS['fixture_links'] = [];

// A name with a trailing newline is not a Data Source name.
reset_fixture('on', ['/rra/newline.rrd' => ['traffic_in']]);
check(rrdtool_add_missing_ds(7, '/rra/newline.rrd', "extra\n") === false, 'a name with a trailing newline is not repaired');
check($GLOBALS['fixture_commands'] === [], 'a name with a trailing newline is rejected before RRDtool runs');

// A name RRDtool accepts is added, hyphens included, up to its limit of 19 characters.
$longest = '-' . str_repeat('a', 18);
reset_fixture('on', ['/rra/hyphen.rrd' => ['traffic_in']]);
check(poller_update('/rra/hyphen.rrd', ['traffic_in' => 1, 'extra-ds' => 1, $longest => 1]) === 1, 'the update succeeds after hyphenated Data Sources are added');
check(tunes() === ["tune '/rra/hyphen.rrd' DS:extra-ds:GAUGE:600:0:U", "tune '/rra/hyphen.rrd' DS:$longest:GAUGE:600:0:U"], 'hyphenated Data Sources are tuned in');

// A name RRDtool refuses is never tuned in, also when Cacti defines it.
reset_fixture('on', ['/rra/refused.rrd' => ['traffic_in']]);

foreach ([str_repeat('b', 20), 'extra.ds', ''] as $name) {
	check(rrdtool_add_missing_ds(7, '/rra/refused.rrd', $name) === false, "the name '$name' is not repaired");
	check(rrdtool_missing_ds_spec(7, $name) === false, "the name '$name' has no definition");
}

check($GLOBALS['fixture_commands'] === [], 'a name RRDtool refuses is rejected before RRDtool runs');
print json_encode(['passed' => 'rrd-add-missing-data-source'], JSON_THROW_ON_ERROR) . "\n";
