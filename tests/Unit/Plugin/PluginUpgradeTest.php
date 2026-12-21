<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A Load that changes an installed plugin's version leaves it awaiting
 * upgrade; the upgrade runs the plugin's step and rolls the files and
 * plugin_config row back if it fails.
 */

use Cacti\Plugin\PluginInstaller;
use Cacti\Plugin\PluginUpgradePlan;

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 3) . '/include/global.php';
require_once dirname(__DIR__, 3) . '/lib/plugins.php';
require_once dirname(__DIR__, 2) . '/Helpers/PluginServiceHarness.php';

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('upgrade_calls', 'upgrade_schema');
});

beforeEach(function () {
	$this->harness            = new PluginServiceHarness();
	$this->name               = 'upg_' . bin2hex(random_bytes(5));
	$this->schema             = new ArrayObject(['value' => 'before', 'after_hook' => 'before']);
	$schema                   = $this->schema;
	$this->installer          = new PluginInstaller(CACTI_PATH_PLUGINS, fn (string $plugin) => $this->harness->lock($plugin), $this->harness->logger, null, Cacti\Plugin\PluginArchive::MAX_SOURCE_BYTES, Cacti\Plugin\PluginArchive::MAX_ARCHIVE_BYTES, static fn () : string => $schema['value']);
	$GLOBALS['upgrade_calls'] = [];
});

afterEach(function () {
	PluginServiceHarness::removeTree(CACTI_PATH_PLUGINS . '/' . $this->name);
	PluginServiceHarness::removeTree(CACTI_PATH_PLUGINS . '/.staging');
	$this->harness->close();
});

/**
 * Returns a setup.php for a fixture plugin.
 *
 * @param string $name    The plugin name.
 * @param string $version The version.
 * @param string $upgrade The upgrade function, or an empty string for none.
 *
 * @return string The PHP source.
 */
function upgrade_fixture_setup(string $name, string $version, string $upgrade) : string {
	return '<?php // ' . $version . "\n" . 'function plugin_' . $name . '_version() { return ["name" => "' . $name . '", "longname" => "Fixture", "author" => "Cacti tests", "version" => "' . $version . '"]; } ' . str_replace('NAME', $name, $upgrade);
}

/**
 * Installs version 1.0 of a fixture plugin and loads version 2.0 over it.
 *
 * @param object $test    The test case.
 * @param string $upgrade The 2.0 upgrade function source, NAME for the plugin name.
 *
 * @return Cacti\Plugin\PluginResult The load result.
 */
function upgrade_fixture_load(object $test, string $upgrade, string $version = '2.0') : Cacti\Plugin\PluginResult {
	$name = $test->name;
	$dir  = CACTI_PATH_PLUGINS . '/' . $name;
	mkdir($dir);
	file_put_contents($dir . '/INFO', PluginServiceHarness::info($name, '1.0'));
	file_put_contents($dir . '/setup.php', upgrade_fixture_setup($name, '1.0', ''));
	$test->harness->db->prepare('INSERT INTO plugin_config (directory, name, author, webpage, version, status) VALUES (?, ?, ?, ?, ?, 1)')->execute([$name, 'Fixture', 'Cacti tests', '', '1.0']);
	$test->harness->db->prepare('INSERT INTO plugin_hooks (name, hook, file, function, status) VALUES (?, ?, ?, ?, 1)')->execute([$name, 'config_arrays', 'setup.php', 'plugin_' . $name . '_config_arrays']);

	return $test->installer->deploy($name, PluginServiceHarness::repository([
		'INFO'      => PluginServiceHarness::info($name, $version),
		'setup.php' => upgrade_fixture_setup($name, $version, $upgrade),
	]), 'test', true);
}

/**
 * Reads the fixture plugin's plugin_config row and hook status.
 *
 * @param object $test The test case.
 *
 * @return array{version: string, status: int, hooks: int} The state.
 */
function upgrade_fixture_state(object $test) : array {
	$row = $test->harness->db->query("SELECT version, status FROM plugin_config WHERE directory = '" . $test->name . "'")->fetch();

	return [
		'version' => (string) $row['version'],
		'status'  => (int) $row['status'],
		'hooks'   => (int) $test->harness->db->query("SELECT status FROM plugin_hooks WHERE name = '" . $test->name . "'")->fetchColumn(),
	];
}

test('a version-changing load leaves the plugin awaiting upgrade with its hooks off', function () {
	$result = upgrade_fixture_load($this, '');

	expect($result->ok)->toBeTrue($result->message)
		->and($result->message)->toContain('Run Upgrade')
		->and(upgrade_fixture_state($this))->toBe(['version' => '1.0', 'status' => 3, 'hooks' => 0])
		->and(PluginUpgradePlan::load($this->name))->toEqual(new PluginUpgradePlan($this->name, '1.0', '2.0', $result->archiveId, 1))
		->and($result->archiveId)->toBeGreaterThan(0);
});

test('a plugin with the two-argument upgrade step upgrades and its version is refreshed', function () {
	upgrade_fixture_load($this, 'function plugin_NAME_upgrade(string $old_version, string $new_version) : bool { $GLOBALS["upgrade_calls"][] = [$old_version, $new_version]; return true; }');

	$result = $this->installer->upgrade($this->name);

	expect($result->ok)->toBeTrue($result->message)
		->and($result->message)->toContain('upgraded from 1.0 to 2.0')
		->and($GLOBALS['upgrade_calls'])->toBe([['1.0', '2.0']])
		->and(upgrade_fixture_state($this))->toBe(['version' => '2.0', 'status' => 1, 'hooks' => 1])
		->and(PluginUpgradePlan::load($this->name))->toBeNull();
});

test('a plugin with the older upgrade hook or only check_config keeps working unchanged', function (string $upgrade, string $style) {
	upgrade_fixture_load($this, $upgrade);

	$result = $this->installer->upgrade($this->name);

	expect($result->ok)->toBeTrue($result->message)
		->and($GLOBALS['upgrade_calls'])->toBe([$style])
		->and(upgrade_fixture_state($this))->toBe(['version' => '2.0', 'status' => 1, 'hooks' => 1])
		->and(implode("\n", array_column($this->harness->logger->lines, 1)))->toContain('hook:' . $style);
})->with([
	// The older hook records its own version and returns false on success.
	'legacy hook'  => ['function plugin_NAME_upgrade(?int $php_version_id = null) { $GLOBALS["upgrade_calls"][] = "legacy"; db_execute_prepared("UPDATE plugin_config SET version = ? WHERE directory = ?", ["2.0", "NAME"]); return false; }', 'legacy'],
	'check_config' => ['function plugin_NAME_check_config() { $GLOBALS["upgrade_calls"][] = "check_config"; db_execute_prepared("UPDATE plugin_config SET version = ? WHERE directory = ?", ["2.0", "NAME"]); return true; }', 'check_config'],
]);

test('an older upgrade step that did not record the new version is not reported as upgraded', function (string $upgrade) {
	upgrade_fixture_load($this, $upgrade);

	$result = $this->installer->upgrade($this->name);

	expect($result->ok)->toBeTrue($result->message)
		->and($result->message)->toContain('files are at version 2.0')
		->and($result->message)->toContain('still records version 1.0')
		->and($result->message)->not->toContain('was upgraded')
		->and(upgrade_fixture_state($this))->toBe(['version' => '1.0', 'status' => 1, 'hooks' => 1]);
})->with([
	'legacy hook'  => ['function plugin_NAME_upgrade() { }'],
	'check_config' => ['function plugin_NAME_check_config() { return false; }'],
]);

test('an upgrade that needs a missing plugin is refused before its step runs', function () {
	$name = $this->name;
	upgrade_fixture_load($this, 'function plugin_NAME_upgrade(string $old_version, string $new_version) : bool { $GLOBALS["upgrade_calls"][] = "ran"; return true; }');
	file_put_contents(CACTI_PATH_PLUGINS . '/' . $name . '/INFO', PluginServiceHarness::info($name, '2.0', "requires = notinstalled:1.0\n"));

	$result = $this->installer->upgrade($name);

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('cannot be upgraded')
		->and($result->message)->toContain('notinstalled')
		->and($GLOBALS['upgrade_calls'])->toBe([])
		->and(upgrade_fixture_state($this))->toBe(['version' => '1.0', 'status' => 3, 'hooks' => 0])
		->and(PluginUpgradePlan::load($name))->not->toBeNull();

	// With the plugin in place the same upgrade goes through.
	$this->harness->db->prepare('INSERT INTO plugin_config (directory, name, version, status) VALUES (?, ?, ?, 1)')->execute(['notinstalled', 'Needed', '1.0']);

	expect($this->installer->upgrade($name)->ok)->toBeTrue()
		->and(upgrade_fixture_state($this))->toBe(['version' => '2.0', 'status' => 1, 'hooks' => 1]);
});

test('a plugin with no upgrade step has its version refreshed', function () {
	upgrade_fixture_load($this, '');

	expect($this->installer->upgrade($this->name)->ok)->toBeTrue()
		->and(upgrade_fixture_state($this))->toBe(['version' => '2.0', 'status' => 1, 'hooks' => 1]);
});

test('a step that refuses before changing anything restores the previous files, version and status', function () {
	upgrade_fixture_load($this, 'function plugin_NAME_upgrade(string $old_version, string $new_version) : bool { return false; }');

	$result = $this->installer->upgrade($this->name);

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain("failed at step 'hook'")
		->and($result->message)->toContain('reported a failure')
		->and($result->message)->toContain('previous files and status were restored')
		->and($result->message)->toContain('Files added since the upgrade was scheduled are in archive ' . $this->harness->db->query('SELECT MAX(id) FROM plugin_archive')->fetchColumn() . '.')
		->and(file_get_contents(CACTI_PATH_PLUGINS . '/' . $this->name . '/setup.php'))->toStartWith('<?php // 1.0')
		->and(upgrade_fixture_state($this))->toBe(['version' => '1.0', 'status' => 1, 'hooks' => 1])
		->and(PluginUpgradePlan::load($this->name))->toBeNull()
		->and(implode("\n", array_column($this->harness->logger->lines, 1)))->toContain('state=rolled back');
});

test('a step that fails once the plugin code ran is treated as partial and left disabled', function (string $upgrade) {
	upgrade_fixture_load($this, $upgrade);

	$result = $this->installer->upgrade($this->name);

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('left disabled')
		->and($result->message)->toContain('previous files were restored')
		->and(file_get_contents(CACTI_PATH_PLUGINS . '/' . $this->name . '/setup.php'))->toStartWith('<?php // 1.0')
		->and(upgrade_fixture_state($this))->toBe(['version' => '1.0', 'status' => 7, 'hooks' => 0])
		->and(implode("\n", array_column($this->harness->logger->lines, 1)))->toContain('state=database partially upgraded');
})->with([
	'an exception' => ['function plugin_NAME_upgrade(string $old_version, string $new_version) : bool { throw new RuntimeException("boom"); }'],
	'legacy throw' => ['function plugin_NAME_upgrade() { throw new RuntimeException("boom"); }'],
]);

test('an unknown schema fingerprint counts as a partial upgrade', function () {
	upgrade_fixture_load($this, 'function plugin_NAME_upgrade(string $old_version, string $new_version) : bool { return false; }');
	$installer = new PluginInstaller(CACTI_PATH_PLUGINS, fn (string $plugin) => $this->harness->lock($plugin), $this->harness->logger, null, Cacti\Plugin\PluginArchive::MAX_SOURCE_BYTES, Cacti\Plugin\PluginArchive::MAX_ARCHIVE_BYTES, static fn () : string => throw new RuntimeException('no information_schema'));

	$result = $installer->upgrade($this->name);

	expect($result->message)->toContain('partially upgraded')
		->and(upgrade_fixture_state($this)['status'])->toBe(7);
});

test('a failure after database changes is reported as a partial upgrade and leaves the plugin disabled', function () {
	$schema = $this->schema;
	upgrade_fixture_load($this, 'function plugin_NAME_upgrade(string $old_version, string $new_version) : bool { $GLOBALS["upgrade_schema"]["value"] = "after"; throw new RuntimeException("half way"); }');
	$GLOBALS['upgrade_schema'] = $schema;

	$result = $this->installer->upgrade($this->name);

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('partially upgraded')
		->and($result->message)->toContain('previous files were restored')
		->and(file_get_contents(CACTI_PATH_PLUGINS . '/' . $this->name . '/setup.php'))->toStartWith('<?php // 1.0')
		->and(upgrade_fixture_state($this))->toBe(['version' => '1.0', 'status' => 7, 'hooks' => 0]);
});

test('a failure without an archive of the previous files restores only the database row', function () {
	upgrade_fixture_load($this, 'function plugin_NAME_upgrade(string $old_version, string $new_version) : bool { return false; }');
	(new PluginUpgradePlan($this->name, '1.0', '2.0', 0, 4))->save();

	$result = $this->installer->upgrade($this->name);

	// The failed version's files stay, so the plugin stays off and the plan stays for a retry.
	expect($result->message)->toContain('no archive of the previous files')
		->and($result->message)->toContain('left disabled')
		->and(upgrade_fixture_state($this))->toBe(['version' => '1.0', 'status' => 3, 'hooks' => 0])
		->and(PluginUpgradePlan::load($this->name))->not->toBeNull();
});

test('an upgrade is refused while the plugin is locked', function () {
	upgrade_fixture_load($this, 'function plugin_NAME_upgrade(string $old_version, string $new_version) : bool { $GLOBALS["upgrade_calls"][] = 1; return true; }');
	$held = $this->harness->lock($this->name);
	$held->acquire();

	try {
		$result = $this->installer->upgrade($this->name);
	} finally {
		$held->release();
	}

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('in progress')
		->and($GLOBALS['upgrade_calls'])->toBe([])
		->and(upgrade_fixture_state($this)['status'])->toBe(3);
});

test('an older release is loaded only when the downgrade is confirmed', function () {
	upgrade_fixture_load($this, '');
	$this->installer->upgrade($this->name);
	$this->harness->db->prepare('INSERT INTO plugin_available VALUES (?, ?, ?, ?, 0)')->execute([$this->name, 'v1.5', '2026-01-02 03:04:05', base64_encode(PluginServiceHarness::repository([
		'INFO'      => PluginServiceHarness::info($this->name, '1.5'),
		'setup.php' => upgrade_fixture_setup($this->name, '1.5', ''),
	]))]);

	$refused = $this->installer->load($this->name, 'v1.5');

	expect($refused->ok)->toBeFalse()
		->and($refused->message)->toContain('Confirm the downgrade')
		->and($refused->message)->toContain('not reverted')
		->and(file_get_contents(CACTI_PATH_PLUGINS . '/' . $this->name . '/setup.php'))->toStartWith('<?php // 2.0');

	$confirmed = $this->installer->load($this->name, 'v1.5', true);

	expect($confirmed->ok)->toBeTrue($confirmed->message)
		->and(PluginUpgradePlan::load($this->name)?->isDowngrade())->toBeTrue()
		->and(upgrade_fixture_state($this)['status'])->toBe(3);
});

test('upgrade reports a plugin that is not installed or already current', function () {
	expect($this->installer->upgrade($this->name)->message)->toContain('not installed');

	upgrade_fixture_load($this, '', '1.0');

	$result = $this->installer->upgrade($this->name);

	expect($result->ok)->toBeTrue()
		->and($result->message)->toContain('already at version 1.0')
		->and(upgrade_fixture_state($this)['status'])->toBe(1);
});

test('the upgrade step fails cleanly when setup.php is gone', function () {
	upgrade_fixture_load($this, '');
	unlink(CACTI_PATH_PLUGINS . '/' . $this->name . '/setup.php');

	$result = $this->installer->upgrade($this->name);

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('setup file not found');
});

test('a plugin that cannot be switched off before its files change is not changed', function () {
	$this->harness->db->exec('DROP TABLE plugin_hooks');

	$name = $this->name;
	$dir  = CACTI_PATH_PLUGINS . '/' . $name;
	mkdir($dir);
	file_put_contents($dir . '/INFO', PluginServiceHarness::info($name, '1.0'));
	file_put_contents($dir . '/setup.php', '<?php');
	$this->harness->db->prepare('INSERT INTO plugin_config (directory, name, author, webpage, version, status) VALUES (?, ?, ?, ?, ?, 1)')->execute([$name, 'Fixture', '', '', '1.0']);

	$result = $this->installer->deploy($name, PluginServiceHarness::repository(['INFO' => PluginServiceHarness::info($name, '2.0'), 'setup.php' => '<?php']), 'test', true);

	// Switching the plugin off happens before the swap, so the files stay.
	expect($result->ok)->toBeFalse()
		->and(file_get_contents($dir . '/INFO'))->toContain('version = 1.0');
});

test('a stored plan survives a round trip and an unreadable one is ignored', function () {
	$plan = new PluginUpgradePlan($this->name, '2.0', '1.0', 3, 1);
	$plan->save();

	expect(PluginUpgradePlan::load($this->name))->toEqual($plan)
		->and($plan->isDowngrade())->toBeTrue()
		->and((new PluginUpgradePlan($this->name, '', '1.0', 0, 1))->isDowngrade())->toBeFalse();

	set_config_option(PluginUpgradePlan::SETTING . $this->name, '{"from":"1.0"}');

	expect(PluginUpgradePlan::load($this->name))->toBeNull();

	PluginUpgradePlan::clear($this->name);

	expect(PluginUpgradePlan::load($this->name))->toBeNull();
});

test('the upgrade report records steps and the first failure', function () {
	$report = new Cacti\Plugin\PluginUpgradeReport();
	$report->record('hook:contract', true);
	$report->record('register', false);
	$report->record('restore files', false);
	$report->finish(Cacti\Plugin\PluginUpgradeReport::ROLLED_BACK);

	expect($report->summary())->toBe('hook:contract:ok,register:failed,restore files:failed')
		->and($report->failedStep())->toBe('register')
		->and($report->state())->toBe('rolled back');
});

test('an upgrade whose new version is not recorded is rolled back', function () {
	// The step rewrites INFO, so the version Cacti records is not the one placed.
	upgrade_fixture_load($this, 'function plugin_NAME_upgrade(string $old_version, string $new_version) : bool { file_put_contents(__DIR__ . "/INFO", str_replace("version = 2.0", "version = 9.9", file_get_contents(__DIR__ . "/INFO"))); return true; }');

	$result = $this->installer->upgrade($this->name);

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('new version was not recorded')
		->and($result->message)->toContain("failed at step 'register'")
		->and(upgrade_fixture_state($this))->toBe(['version' => '1.0', 'status' => 7, 'hooks' => 0]);
});

test('restoring the recorded version cancels a pending upgrade', function () {
	$loaded = upgrade_fixture_load($this, '');

	$result = $this->installer->restore($this->name, $loaded->archiveId);

	expect($result->ok)->toBeTrue($result->message)
		->and(PluginUpgradePlan::load($this->name))->toBeNull()
		->and(upgrade_fixture_state($this))->toBe(['version' => '1.0', 'status' => 1, 'hooks' => 1]);
});

test('a rollback whose archive cannot be restored says so', function () {
	$loaded = upgrade_fixture_load($this, 'function plugin_NAME_upgrade(string $old_version, string $new_version) : bool { return false; }');
	$this->harness->db->prepare('UPDATE plugin_archive SET archive = ? WHERE id = ?')->execute([base64_encode('not an archive'), $loaded->archiveId]);

	$result = $this->installer->upgrade($this->name);

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('could not be restored from archive ' . $loaded->archiveId)
		->and($result->message)->toContain('left disabled')
		->and(file_get_contents(CACTI_PATH_PLUGINS . '/' . $this->name . '/setup.php'))->toStartWith('<?php // 2.0')
		->and(upgrade_fixture_state($this))->toBe(['version' => '1.0', 'status' => 3, 'hooks' => 0])
		->and(PluginUpgradePlan::load($this->name))->not->toBeNull();
});

test('a stale plan is discarded when the plugin is no longer awaiting upgrade or its version moved', function (int $status, string $version) {
	upgrade_fixture_load($this, '');
	$this->harness->db->prepare('UPDATE plugin_config SET status = ?, version = ? WHERE directory = ?')->execute([$status, $version, $this->name]);

	$result = $this->installer->upgrade($this->name);

	expect($result->ok)->toBeTrue($result->message)
		->and(PluginUpgradePlan::load($this->name))->toBeNull()
		->and(upgrade_fixture_state($this)['status'])->toBe($status === 3 ? 4 : $status);
})->with(['status changed' => [4, '1.0'], 'version moved' => [3, '1.5']]);

test('install and uninstall clear a pending plan', function () {
	(new PluginUpgradePlan($this->name, '1.0', '2.0', 5, 1))->save();
	$this->harness->db->exec('CREATE TABLE plugin_realms (id INTEGER PRIMARY KEY, plugin TEXT, file TEXT, display TEXT)');
	$this->harness->db->exec('CREATE TABLE plugin_db_changes (id INTEGER PRIMARY KEY, plugin TEXT, `table` TEXT, `column` TEXT, method TEXT)');

	$dir = CACTI_PATH_PLUGINS . '/' . $this->name;
	mkdir($dir);
	file_put_contents($dir . '/INFO', PluginServiceHarness::info($this->name, '2.0'));
	file_put_contents($dir . '/setup.php', '<?php function plugin_' . $this->name . '_version() { return ["longname" => "Fixture", "author" => "Cacti tests", "version" => "2.0"]; } function plugin_' . $this->name . '_install() { return true; } function plugin_' . $this->name . '_check_config() { return true; }');

	expect($this->installer->install($this->name)->ok)->toBeTrue()
		->and(PluginUpgradePlan::load($this->name))->toBeNull();

	(new PluginUpgradePlan($this->name, '2.0', '3.0', 5, 1))->save();

	expect($this->installer->uninstall($this->name)->ok)->toBeTrue()
		->and(PluginUpgradePlan::load($this->name))->toBeNull();
});

test('a rollback restores exactly the archived tree, without the failed version\'s files', function () {
	upgrade_fixture_load($this, 'function plugin_NAME_upgrade(string $old_version, string $new_version) : bool { return false; }');
	file_put_contents(CACTI_PATH_PLUGINS . '/' . $this->name . '/only_in_2.php', '<?php');

	$this->installer->upgrade($this->name);

	expect(CACTI_PATH_PLUGINS . '/' . $this->name . '/only_in_2.php')->not->toBeFile()
		->and(file_get_contents(CACTI_PATH_PLUGINS . '/' . $this->name . '/setup.php'))->toStartWith('<?php // 1.0');
});

test('a later release keeps local files but drops files only the replaced release shipped', function () {
	upgrade_fixture_load($this, '');
	$dir = CACTI_PATH_PLUGINS . '/' . $this->name;

	expect(file_get_contents($dir . '/' . PluginInstaller::MANIFEST))->toContain('setup.php');

	$this->installer->upgrade($this->name);
	file_put_contents($dir . '/local.txt', 'mine');

	// 2.0 shipped extra.php; 1.5 does not, so a downgrade must not keep it.
	$this->installer->deploy($this->name, PluginServiceHarness::repository([
		'INFO'      => PluginServiceHarness::info($this->name, '2.1'),
		'setup.php' => upgrade_fixture_setup($this->name, '2.1', ''),
		'extra.php' => '<?php',
	]), 'test', true);
	$this->installer->upgrade($this->name);

	$result = $this->installer->deploy($this->name, PluginServiceHarness::repository([
		'INFO'      => PluginServiceHarness::info($this->name, '1.5'),
		'setup.php' => upgrade_fixture_setup($this->name, '1.5', ''),
	]), 'test', true);

	expect($result->ok)->toBeTrue($result->message)
		->and($dir . '/extra.php')->not->toBeFile()
		->and(file_get_contents($dir . '/local.txt'))->toBe('mine');
});

test('an exact restore whose final tree differs from its archive is reported', function () {
	upgrade_fixture_load($this, 'function plugin_NAME_upgrade(string $old_version, string $new_version) : bool { return false; }');

	// Something writes into the plugin as the restored copy moves into place.
	$rename = static function (string $from, string $to) : bool {
		$moved = rename($from, $to);

		if ($moved && !str_ends_with($to, '.old')) {
			file_put_contents($to . '/intruder.php', '<?php');
		}

		return $moved;
	};
	$installer = new PluginInstaller(CACTI_PATH_PLUGINS, fn (string $plugin) => $this->harness->lock($plugin), $this->harness->logger, $rename, Cacti\Plugin\PluginArchive::MAX_SOURCE_BYTES, Cacti\Plugin\PluginArchive::MAX_ARCHIVE_BYTES, fn () : string => $this->schema['value']);

	$result = $installer->upgrade($this->name);

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('does not match its archive')
		->and($result->message)->toContain('check its directory')
		->and(upgrade_fixture_state($this))->toBe(['version' => '1.0', 'status' => 7, 'hooks' => 0]);
});

test('an exact rollback restores the recorded permissions', function () {
	$name = $this->name;
	$dir  = CACTI_PATH_PLUGINS . '/' . $name;
	mkdir($dir);
	mkdir($dir . '/private');
	file_put_contents($dir . '/INFO', PluginServiceHarness::info($name, '1.0'));
	file_put_contents($dir . '/setup.php', upgrade_fixture_setup($name, '1.0', ''));
	file_put_contents($dir . '/config.php', '<?php // secret');
	chmod($dir . '/config.php', 0600);
	chmod($dir . '/setup.php', 0640);
	chmod($dir . '/private', 0700);
	$this->harness->db->prepare('INSERT INTO plugin_config (directory, name, author, webpage, version, status) VALUES (?, ?, ?, ?, ?, 1)')->execute([$name, 'Fixture', '', '', '1.0']);

	$this->installer->deploy($name, PluginServiceHarness::repository([
		'INFO'      => PluginServiceHarness::info($name, '2.0'),
		'setup.php' => upgrade_fixture_setup($name, '2.0', 'function plugin_NAME_upgrade(string $old_version, string $new_version) : bool { return false; }'),
	]), 'test', true);
	chmod($dir . '/config.php', 0644);

	$this->installer->upgrade($name);
	clearstatcache();

	expect(file_get_contents($dir . '/setup.php'))->toStartWith('<?php // 1.0')
		->and(fileperms($dir . '/config.php') & 0777)->toBe(0600)
		->and(fileperms($dir . '/setup.php') & 0777)->toBe(0640)
		->and(fileperms($dir . '/private') & 0777)->toBe(0700);
});

test('a release keeps the live mode of a file both releases ship', function () {
	upgrade_fixture_load($this, '');
	$this->installer->upgrade($this->name);
	$dir = CACTI_PATH_PLUGINS . '/' . $this->name;
	chmod($dir . '/setup.php', 0640);

	$this->installer->deploy($this->name, PluginServiceHarness::repository([
		'INFO'      => PluginServiceHarness::info($this->name, '2.1'),
		'setup.php' => upgrade_fixture_setup($this->name, '2.1', ''),
	]), 'test', true);
	clearstatcache();

	expect(file_get_contents($dir . '/setup.php'))->toStartWith('<?php // 2.1')
		->and(fileperms($dir . '/setup.php') & 0777)->toBe(0640);
});

test('restoring an archive keeps its own release list, so local files stay local', function () {
	upgrade_fixture_load($this, '');
	$this->installer->upgrade($this->name);
	$dir = CACTI_PATH_PLUGINS . '/' . $this->name;
	file_put_contents($dir . '/.htaccess', 'Require all denied');
	file_put_contents($dir . '/local.php', '<?php');
	$release = file_get_contents($dir . '/' . PluginInstaller::MANIFEST);

	$archived = $this->installer->archive($this->name);
	$id       = (int) substr($archived->toVersion, strlen('archive:'));

	expect($this->installer->restore($this->name, $id)->ok)->toBeTrue()
		->and(file_get_contents($dir . '/' . PluginInstaller::MANIFEST))->toBe($release);

	// A later release keeps the local files the restore did not mark as shipped.
	$this->installer->deploy($this->name, PluginServiceHarness::repository([
		'INFO'      => PluginServiceHarness::info($this->name, '2.1'),
		'setup.php' => upgrade_fixture_setup($this->name, '2.1', ''),
	]), 'test', true);

	expect(file_get_contents($dir . '/.htaccess'))->toBe('Require all denied')
		->and(is_file($dir . '/local.php'))->toBeTrue();
});

test('an archive without a release list is restored without one', function () {
	$h    = $this->harness;
	$name = $this->name;
	$dir  = CACTI_PATH_PLUGINS . '/' . $name;
	mkdir($dir);
	file_put_contents($dir . '/INFO', PluginServiceHarness::info($name, '1.0'));
	file_put_contents($dir . '/setup.php', '<?php');
	file_put_contents($dir . '/.htaccess', 'Require all denied');
	$h->db->prepare('INSERT INTO plugin_config (directory, name, author, webpage, version, status) VALUES (?, ?, ?, ?, ?, 4)')->execute([$name, 'Fixture', '', '', '1.0']);
	$archived = $this->installer->archive($name);
	$id       = (int) substr($archived->toVersion, strlen('archive:'));

	// The live copy now carries a release list that the archive does not.
	file_put_contents($dir . '/' . PluginInstaller::MANIFEST, ".htaccess\n");

	expect($this->installer->restore($name, $id)->ok)->toBeTrue()
		->and($dir . '/' . PluginInstaller::MANIFEST)->not->toBeFile()
		->and(file_get_contents($dir . '/.htaccess'))->toBe('Require all denied');
});

test('enabling or disabling a plugin awaiting upgrade is refused', function () {
	upgrade_fixture_load($this, '');
	$_SESSION[SESS_MESSAGES] = [];

	api_plugin_enable($this->name);
	api_plugin_disable($this->name);

	expect(upgrade_fixture_state($this))->toBe(['version' => '1.0', 'status' => 3, 'hooks' => 0])
		->and(PluginUpgradePlan::load($this->name))->not->toBeNull()
		->and($_SESSION[SESS_MESSAGES]['plugin_awaiting_upgrade']['message'])->toContain('Run its Upgrade');
});

test('the archive a pending upgrade rolls back to cannot be removed', function () {
	$loaded = upgrade_fixture_load($this, '');

	api_plugin_archive_remove($this->name, (string) $loaded->archiveId);

	expect((int) $this->harness->db->query('SELECT COUNT(*) FROM plugin_archive WHERE id = ' . $loaded->archiveId)->fetchColumn())->toBe(1)
		->and($_SESSION[SESS_MESSAGES]['plugin_archive_pending']['message'])->toContain('pending Upgrade');
});

test('an upgrade step with an unsupported signature is refused before it runs', function () {
	upgrade_fixture_load($this, 'function plugin_NAME_upgrade(string $old_version) : bool { $GLOBALS["upgrade_calls"][] = 1; return true; }');

	$result = $this->installer->upgrade($this->name);

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('no arguments or the old and new versions')
		->and($GLOBALS['upgrade_calls'])->toBe([])
		->and(upgrade_fixture_state($this))->toBe(['version' => '1.0', 'status' => 1, 'hooks' => 1]);
});

test('a load whose swap fails gives the plugin back its status', function () {
	$name = $this->name;
	$dir  = CACTI_PATH_PLUGINS . '/' . $name;
	mkdir($dir);
	file_put_contents($dir . '/INFO', PluginServiceHarness::info($name, '1.0'));
	file_put_contents($dir . '/setup.php', upgrade_fixture_setup($name, '1.0', ''));
	$this->harness->db->prepare('INSERT INTO plugin_config (directory, name, author, webpage, version, status) VALUES (?, ?, ?, ?, ?, 1)')->execute([$name, 'Fixture', '', '', '1.0']);
	$this->harness->db->prepare('INSERT INTO plugin_hooks (name, hook, file, function, status) VALUES (?, ?, ?, ?, 1)')->execute([$name, 'config_arrays', 'setup.php', 'x']);

	$installer = new PluginInstaller(CACTI_PATH_PLUGINS, fn (string $plugin) => $this->harness->lock($plugin), $this->harness->logger, static fn () : bool => false);
	$result    = $installer->deploy($name, PluginServiceHarness::repository(['INFO' => PluginServiceHarness::info($name, '2.0'), 'setup.php' => upgrade_fixture_setup($name, '2.0', '')]), 'test', true);

	expect($result->ok)->toBeFalse()
		->and(upgrade_fixture_state($this))->toBe(['version' => '1.0', 'status' => 1, 'hooks' => 1])
		->and(PluginUpgradePlan::load($name))->toBeNull();
});

test('a partial failure whose files cannot be restored stays awaiting upgrade', function () {
	$loaded = upgrade_fixture_load($this, 'function plugin_NAME_upgrade(string $old_version, string $new_version) : bool { throw new RuntimeException("half way"); }');
	$this->harness->db->prepare('UPDATE plugin_archive SET archive = ? WHERE id = ?')->execute([base64_encode('not an archive'), $loaded->archiveId]);

	$result = $this->installer->upgrade($this->name);

	expect($result->message)->toContain('partially upgraded')
		->and($result->message)->toContain('left disabled')
		->and(upgrade_fixture_state($this))->toBe(['version' => '1.0', 'status' => 3, 'hooks' => 0])
		->and(PluginUpgradePlan::load($this->name))->not->toBeNull();
});

test('a rollback that leaves the plugin directory missing disables the plugin and says where the files are', function () {
	upgrade_fixture_load($this, 'function plugin_NAME_upgrade(string $old_version, string $new_version) : bool { return false; }');

	$calls     = 0;
	$rename    = static function (string $from, string $to) use (&$calls) : bool {
		return ++$calls === 1 && rename($from, $to);
	};
	$installer = new PluginInstaller(CACTI_PATH_PLUGINS, fn (string $plugin) => $this->harness->lock($plugin), $this->harness->logger, $rename, Cacti\Plugin\PluginArchive::MAX_SOURCE_BYTES, Cacti\Plugin\PluginArchive::MAX_ARCHIVE_BYTES, fn () : string => $this->schema['value']);

	$result = $installer->upgrade($this->name);

	expect($result->ok)->toBeFalse()
		->and($result->message)->toContain('by hand')
		->and(upgrade_fixture_state($this)['status'])->toBe(7);

	// Put the retired copy back so the test can clean up.
	foreach (glob(CACTI_PATH_PLUGINS . '/.staging/' . $this->name . '-*.old') ?: [] as $retired) {
		rename($retired, CACTI_PATH_PLUGINS . '/' . $this->name);
	}
});

test('a release archive cannot make plugin files group or world writable, but a snapshot keeps its modes', function () {
	$h    = $this->harness;
	$tar  = gzdecode(PluginServiceHarness::repository(['INFO' => PluginServiceHarness::info('fixture'), 'setup.php' => '<?php', 'run.sh' => 'x']));
	$wide = '';

	// Rewrite every recorded mode as 0777 and fix each header checksum.
	for ($offset = 0; $offset + 512 <= strlen($tar); $offset += 512) {
		$header = substr($tar, $offset, 512);

		if (trim($header, "\0") === '' || substr($header, 257, 5) !== 'ustar') {
			$wide .= $header;

			continue;
		}

		$header = substr_replace($header, sprintf("%07o\0", 0777), 100, 8);
		$header = substr_replace($header, '        ', 148, 8);
		$header = substr_replace($header, sprintf("%06o\0 ", array_sum(array_map(ord(...), str_split($header)))), 148, 8);
		$size   = (int) octdec(trim(substr($header, 124, 12), "\0 "));
		$data   = substr($tar, $offset + 512, (int) ceil($size / 512) * 512);
		$wide .= $header . $data;
		$offset += strlen($data);
	}

	$installer = new PluginInstaller($h->plugins, fn (string $plugin) => $h->lock($plugin), $h->logger);
	$umask     = umask();

	expect($installer->deploy('fixture', (string) gzencode($wide), 'test', true)->ok)->toBeTrue();
	clearstatcache();

	expect(fileperms($h->plugins . '/fixture/setup.php') & 0777)->toBe(0644 & ~$umask)
		->and(fileperms($h->plugins . '/fixture/run.sh') & 0777)->toBe(0644 & ~$umask);

	chmod($h->plugins . '/fixture/INFO', 0600);
	$h->db->prepare('INSERT INTO plugin_config (directory, name, author, webpage, version, status) VALUES (?, ?, ?, ?, ?, 4)')->execute(['fixture', 'Fixture', '', '', '2.0']);
	$archived = $installer->archive('fixture');
	chmod($h->plugins . '/fixture/INFO', 0644);

	expect($installer->restore('fixture', (int) substr($archived->toVersion, 8))->ok)->toBeTrue();
	clearstatcache();

	expect(fileperms($h->plugins . '/fixture/INFO') & 0777)->toBe(0600);
})->skip(fn () => umask() & 0022 ? false : true, 'needs a umask that removes group and world write');

test('a release without directory entries gets readable directories', function () {
	$h         = $this->harness;
	$installer = new PluginInstaller($h->plugins, fn (string $plugin) => $h->lock($plugin), $h->logger);

	$result = $installer->deploy('fixture', PluginServiceHarness::tarball([
		['top/INFO', PluginServiceHarness::info('fixture')],
		['top/setup.php', '<?php'],
		['top/lib/deep/helper.php', '<?php'],
	]), 'test', true);
	clearstatcache();

	expect($result->ok)->toBeTrue($result->message)
		->and(fileperms($h->plugins . '/fixture/lib') & 0777)->toBe(0755 & ~umask())
		->and(fileperms($h->plugins . '/fixture/lib/deep') & 0777)->toBe(0755 & ~umask());
});

test('a snapshot with a read-only directory restores with local files carried into it', function () {
	$h         = $this->harness;
	$installer = new PluginInstaller($h->plugins, fn (string $plugin) => $h->lock($plugin), $h->logger);
	$h->installed('fixture', ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php', 'ro/shipped.txt' => 's']);
	chmod($h->plugins . '/fixture/ro', 0555);
	$archived = $installer->archive('fixture');
	chmod($h->plugins . '/fixture/ro', 0755);
	file_put_contents($h->plugins . '/fixture/ro/local.txt', 'mine');

	try {
		$result = $installer->restore('fixture', (int) substr($archived->toVersion, 8));
		clearstatcache();

		expect($result->ok)->toBeTrue($result->message)
			->and(file_get_contents($h->plugins . '/fixture/ro/local.txt'))->toBe('mine')
			->and(fileperms($h->plugins . '/fixture/ro') & 0777)->toBe(0555);
	} finally {
		@chmod($h->plugins . '/fixture/ro', 0755);
	}
})->skip(fn () => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root ignores directory permissions');

test('a load that leaves the plugin directory missing disables the plugin', function () {
	$name = $this->name;
	$dir  = CACTI_PATH_PLUGINS . '/' . $name;
	mkdir($dir);
	file_put_contents($dir . '/INFO', PluginServiceHarness::info($name, '1.0'));
	file_put_contents($dir . '/setup.php', upgrade_fixture_setup($name, '1.0', ''));
	$this->harness->db->prepare('INSERT INTO plugin_config (directory, name, author, webpage, version, status) VALUES (?, ?, ?, ?, ?, 1)')->execute([$name, 'Fixture', '', '', '1.0']);
	$this->harness->db->prepare('INSERT INTO plugin_hooks (name, hook, file, function, status) VALUES (?, ?, ?, ?, 1)')->execute([$name, 'config_arrays', 'setup.php', 'x']);

	// The live copy moves aside, then neither copy can be moved into place.
	$calls     = 0;
	$rename    = static function (string $from, string $to) use (&$calls) : bool {
		return ++$calls === 1 && rename($from, $to);
	};
	$installer = new PluginInstaller(CACTI_PATH_PLUGINS, fn (string $plugin) => $this->harness->lock($plugin), $this->harness->logger, $rename);

	try {
		$result = $installer->deploy($name, PluginServiceHarness::repository(['INFO' => PluginServiceHarness::info($name, '2.0'), 'setup.php' => upgrade_fixture_setup($name, '2.0', '')]), 'test', true);

		expect($result->ok)->toBeFalse()
			->and($result->message)->toContain('by hand')
			->and(is_dir($dir))->toBeFalse()
			->and(upgrade_fixture_state($this))->toBe(['version' => '1.0', 'status' => 7, 'hooks' => 0]);
	} finally {
		foreach (glob(CACTI_PATH_PLUGINS . '/.staging/' . $name . '-*.old') ?: [] as $retired) {
			rename($retired, $dir);
		}
	}
});

test('a release keeps the live mode of a directory both copies have', function () {
	$h         = $this->harness;
	$installer = new PluginInstaller($h->plugins, fn (string $plugin) => $h->lock($plugin), $h->logger);
	$h->installed('fixture', ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php', 'lib/a.php' => '<?php']);
	// 0711 is never what a release's default directory mode becomes under any umask.
	chmod($h->plugins . '/fixture/lib', 0711);

	$result = $installer->deploy('fixture', PluginServiceHarness::repository(['INFO' => PluginServiceHarness::info('fixture', '2.0'), 'setup.php' => '<?php', 'lib/a.php' => '<?php // 2']), 'test', true);
	clearstatcache();

	expect($result->ok)->toBeTrue($result->message)
		->and(fileperms($h->plugins . '/fixture/lib') & 0777)->toBe(0711);
});

test('a snapshot restore keeps its own mode for a local file both copies have', function () {
	$h         = $this->harness;
	$installer = new PluginInstaller($h->plugins, fn (string $plugin) => $h->lock($plugin), $h->logger);
	$h->installed('fixture', ['INFO' => PluginServiceHarness::info('fixture', '1.0'), 'setup.php' => '<?php', 'config.php' => '<?php // archived']);
	chmod($h->plugins . '/fixture/config.php', 0600);
	$archived = $installer->archive('fixture');
	chmod($h->plugins . '/fixture/config.php', 0644);

	$result = $installer->restore('fixture', (int) substr($archived->toVersion, 8));
	clearstatcache();

	expect($result->ok)->toBeTrue($result->message)
		->and(fileperms($h->plugins . '/fixture/config.php') & 0777)->toBe(0600);
});

test('enabling, disabling, checking and removing an archive wait for the plugin lock', function () {
	upgrade_fixture_load($this, '');
	$this->installer->upgrade($this->name);

	// These run outside the service, so they take the lock from Cacti's own connection.
	$held = plugin_operation_lock($this->name);
	expect($held->acquire())->toBeTrue();
	$_SESSION[SESS_MESSAGES] = [];

	try {
		api_plugin_disable($this->name);
		api_plugin_archive_remove($this->name, '1');

		expect(plugin_check_configuration($this->name))->toBeFalse()
			->and(upgrade_fixture_state($this)['status'])->toBe(1)
			->and((int) $this->harness->db->query('SELECT COUNT(*) FROM plugin_archive WHERE id = 1')->fetchColumn())->toBe(1)
			->and($_SESSION[SESS_MESSAGES]['plugin_locked']['message'])->toContain('in progress');

		$this->harness->db->prepare('UPDATE plugin_config SET status = 4 WHERE directory = ?')->execute([$this->name]);
		api_plugin_enable($this->name);

		expect(upgrade_fixture_state($this)['status'])->toBe(4);
	} finally {
		$held->release();
	}

	api_plugin_enable($this->name);
	api_plugin_archive_remove($this->name, '1');

	expect(upgrade_fixture_state($this)['status'])->toBe(1)
		->and((int) $this->harness->db->query('SELECT COUNT(*) FROM plugin_archive WHERE id = 1')->fetchColumn())->toBe(0);

	api_plugin_disable($this->name);

	expect(upgrade_fixture_state($this)['status'])->toBe(4);
});

test('the configuration check is refused while a plugin is awaiting upgrade and runs otherwise', function () {
	upgrade_fixture_load($this, 'function plugin_NAME_check_config() { return true; }');
	$_SESSION[SESS_MESSAGES] = [];

	expect(plugin_check_configuration($this->name))->toBeFalse()
		->and($_SESSION[SESS_MESSAGES]['plugin_awaiting_upgrade']['message'])->toContain('checking it')
		->and(upgrade_fixture_state($this)['status'])->toBe(3);

	$this->installer->upgrade($this->name);
	$this->harness->db->prepare('UPDATE plugin_config SET status = 2 WHERE directory = ?')->execute([$this->name]);

	expect(plugin_check_configuration($this->name))->toBeTrue()
		->and(upgrade_fixture_state($this)['status'])->toBe(4);
});

test('a status change is refused when the plugin lock cannot be created', function () {
	upgrade_fixture_load($this, '');
	$this->installer->upgrade($this->name);
	$sessions                = $GLOBALS['database_sessions'];
	$_SESSION[SESS_MESSAGES] = [];

	// Without a database connection there is no lock to take.
	$GLOBALS['database_sessions'] = [];

	try {
		$disabled = api_plugin_disable($this->name);
	} finally {
		$GLOBALS['database_sessions'] = $sessions;
	}

	expect($disabled)->toBeFalse()
		->and($_SESSION[SESS_MESSAGES]['plugin_locked']['message'])->toContain('could not be locked')
		->and(upgrade_fixture_state($this)['status'])->toBe(1)
		->and(api_plugin_disable($this->name))->toBeTrue()
		->and(api_plugin_enable($this->name))->toBeTrue();
});

afterEach(function () : void {
	$this->restoreGlobals();
});
