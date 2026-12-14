<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace CactiUpgradeDatabaseCliFixture;

/*
 * cli/upgrade_database.php is used from scripts and configuration management,
 * which can only tell a failed or refused upgrade from its exit status.  The
 * version check and the upgrade loop run here unchanged against recorded
 * database calls.
 */

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 3) . '/include/global_constants.php';
require_once dirname(__DIR__, 3) . '/lib/functions.php';

if (!defined('CACTI_VERSION')) {
	define('CACTI_VERSION', '1.2.32');
}

$GLOBALS['cli_upgrade_db_version'] = '';
$GLOBALS['cli_upgrade_statuses']   = array();
$GLOBALS['cli_upgrade_stamps']     = array();

function get_cacti_version() {
	return $GLOBALS['cli_upgrade_db_version'];
}

function db_install_errors($version) {
	return $GLOBALS['cli_upgrade_statuses'][$version] ?? DB_STATUS_SUCCESS;
}

function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['cli_upgrade_stamps'][] = $params[0];

	return true;
}

$script = dirname(__DIR__, 3) . '/cli/upgrade_database.php';

cacti_fixture_source_function($script, 'upgrade_database_version_problem', __NAMESPACE__);

function run_upgrade_loop(string $old_version, string $db_version, array $statuses) : array {
	$base = dirname(__DIR__, 2) . '/.cli-upgrade-fixture-' . getmypid();

	if (!is_dir($base . '/install/upgrades')) {
		mkdir($base . '/install/upgrades', 0700, true);
	}

	foreach (array('7_0_2', '7_0_3') as $version) {
		file_put_contents($base . "/install/upgrades/$version.php", "<?php if (!function_exists('upgrade_to_$version')) { function upgrade_to_$version() {} }");
	}

	$GLOBALS['cli_upgrade_db_version'] = $db_version;
	$GLOBALS['cli_upgrade_statuses']   = $statuses;
	$GLOBALS['cli_upgrade_stamps']     = array();

	ob_start();

	try {
		$vars = cacti_fixture_source_block(
			dirname(__DIR__, 3) . '/cli/upgrade_database.php',
			__NAMESPACE__,
			'/^(\$prev_cacti_version = \$old_cacti_version;.*?)^if \(\$failed_version != \'\'\)/ms',
			array(
				'old_cacti_version'   => $old_version,
				'config'              => array('base_path' => $base),
				'cacti_version_codes' => array('7.0.0' => '', '7.0.1' => '', '7.0.2' => '', '7.0.3' => '')
			)
		);
	} finally {
		ob_end_clean();

		foreach (glob($base . '/install/upgrades/*.php') as $file) {
			unlink($file);
		}

		rmdir($base . '/install/upgrades');
		rmdir($base . '/install');
		rmdir($base);
	}

	return array($vars['failed_version'], $vars['orig_cacti_version'], $GLOBALS['cli_upgrade_stamps']);
}

test('a database the code cannot upgrade is refused with a failing exit status', function () {
	$codes = array('1.2.31' => '', '1.2.32' => '');

	expect(upgrade_database_version_problem(CACTI_VERSION, $codes)['code'])->toBe(0)
		->and(upgrade_database_version_problem('1.2.31', $codes))->toBeFalse()
		->and(upgrade_database_version_problem('', $codes)['code'])->toBe(1)
		->and(upgrade_database_version_problem('new_install', $codes)['message'])->toContain('not been installed')
		->and(upgrade_database_version_problem('0.6.8', $codes)['message'])->toContain('0.6.x database')
		->and(upgrade_database_version_problem('9.9.9', $codes)['message'])->toContain('newer than this Cacti')
		->and(upgrade_database_version_problem('9.9.9', $codes)['code'])->toBe(1)
		->and(upgrade_database_version_problem('1.2.32-beta', $codes)['message'])->toStartWith('Invalid Cacti version');
});

test('a failed upgrade step is reported and the version stops at the last good step', function () {
	[$failed, $orig, $stamps] = run_upgrade_loop('7.0.0', '7.0.0', array('7.0.3' => DB_STATUS_ERROR));

	expect($failed)->toBe('7.0.3')
		->and($orig)->toBe('7.0.2')
		->and($stamps)->toBe(array('7.0.1', '7.0.2'));
});

test('a forced rerun never records an older version than the database holds', function () {
	[$failed, $orig, $stamps] = run_upgrade_loop('7.0.0', '7.0.3', array());

	expect($failed)->toBe('')
		->and($orig)->toBe('7.0.3')
		->and($stamps)->toBe(array());
});
