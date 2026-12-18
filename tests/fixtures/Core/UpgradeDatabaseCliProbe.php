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
 * Runs the unchanged version check (mode "check") or upgrade loop (mode
 * "loop") of cli/upgrade_database.php against recorded database calls. The
 * script ends with its own exit status, and prints what it printed and the
 * versions it recorded as JSON.
 *
 *   php UpgradeDatabaseCliProbe.php '{"mode":"check","old":"9.9.9"}'
 *   php UpgradeDatabaseCliProbe.php '{"mode":"check","db":"9.9.9","force":"1.2.31"}'
 *   php UpgradeDatabaseCliProbe.php '{"mode":"loop","old":"7.0.0","db":"7.0.0","statuses":{"7.0.3":1}}'
 */

namespace UpgradeDatabaseCliProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

require $root . '/include/global_constants.php';

define('CACTI_VERSION', '1.2.32');

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
$stamps   = array();

function cacti_version_compare($version1, $version2, $operator = '>') {
	return version_compare((string) $version1, (string) $version2, $operator);
}

function get_cacti_version() {
	$GLOBALS['calls'][] = 'version';

	/* the check reads the database at "old" unless a --forcever "force" is given with its own "db" */
	return $GLOBALS['scenario']['db'] ?? ($GLOBALS['scenario']['mode'] != 'loop' ? $GLOBALS['scenario']['old'] : '');
}

function register_process_start($tasktype, $taskname, $taskid = 0, $timeout = 300) {
	$GLOBALS['calls'][] = "register $tasktype $taskname";

	return empty($GLOBALS['scenario']['held']);
}

/* the script releases its lock at shutdown; the probe's own shutdown work still runs */
function register_shutdown_function($callback, ...$args) {
	if ($callback === 'unregister_process') {
		$GLOBALS['calls'][] = 'unregister at shutdown ' . implode(' ', $args);

		return;
	}

	\register_shutdown_function($callback, ...$args);
}

function db_install_errors($version) {
	return $GLOBALS['scenario']['statuses'][$version] ?? DB_STATUS_SUCCESS;
}

function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['stamps'][] = $params[0];

	return true;
}

$script = $root . '/cli/upgrade_database.php';

\cacti_fixture_source_function($script, 'upgrade_database_version_problem', __NAMESPACE__);

/* the upgrade steps of four made up releases, which do nothing */
$base = $root . '/tests/.cli-upgrade-fixture-' . getmypid();

mkdir($base . '/install/upgrades', 0700, true);

foreach (array('7_0_2', '7_0_3') as $version) {
	file_put_contents($base . "/install/upgrades/$version.php", "<?php function upgrade_to_$version() {}");
}

ob_start();

register_shutdown_function(static function () use ($base) : void {
	foreach (glob($base . '/install/upgrades/*.php') as $file) {
		unlink($file);
	}

	rmdir($base . '/install/upgrades');
	rmdir($base . '/install');
	rmdir($base);

	print json_encode(array('output' => ob_get_clean(), 'stamps' => $GLOBALS['stamps'], 'calls' => $GLOBALS['calls'] ?? array()));
});

if ($scenario['mode'] == 'lock') {
	/* the lock is taken, and released at shutdown, before the version is read */
	$GLOBALS['calls'] = array();

	\cacti_fixture_source_block($script, __NAMESPACE__, '/^(if \(!register_process_start\(\'install\'.*?^if \(\$problem !== false\) \{\n.*?\n\}\n)/ms', array(
		'forcever'            => $scenario['force'] ?? '',
		'clear_registration'  => false,
		'cacti_version_codes' => array('1.2.31' => '', '1.2.32' => ''),
	));

	print 'the upgrade can proceed';
} elseif ($scenario['mode'] == 'check') {
	\cacti_fixture_source_block($script, __NAMESPACE__, '/^(\$old_cacti_version = get_cacti_version\(\);\n.*?^if \(\$problem !== false\) \{\n.*?\n\}\n)/ms', array(
		'forcever'            => $scenario['force'] ?? '',
		'cacti_version_codes' => array('1.2.31' => '', '1.2.32' => ''),
	));

	print 'the upgrade can proceed';
} else {
	\cacti_fixture_source_block($script, __NAMESPACE__, '/^(\$prev_cacti_version = \$old_cacti_version;.*?^if \(\$failed_version != \'\'\) \{\n.*?\n\}\n)/ms', array(
		'old_cacti_version'   => $scenario['old'],
		'config'              => array('base_path' => $base),
		'cacti_version_codes' => array('7.0.0' => '', '7.0.1' => '', '7.0.2' => '', '7.0.3' => ''),
	));
}
