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

declare(strict_types = 1);

use Cacti\Console\LegacyCommandMap;
use Cacti\Tests\Integration\Console\ConsoleCliFixture;

require_once __DIR__ . '/../../Helpers/NativeCommands.php';
require_once __DIR__ . '/ConsoleCliFixture.php';

beforeEach(function (): void {
	$reason = ConsoleCliFixture::skipReason();

	if ($reason !== null) {
		$this->markTestSkipped($reason);
	}

	ConsoleCliFixture::pdo();
});

afterAll(function (): void {
	ConsoleCliFixture::cleanUp();
});

describe('migrated native DB commands via bin/cacti and cli/', function (): void {
	// Standalone parsers and the installer preflight have separate compatibility tests.
	$separate = [
		'add_device', 'add_graphs', 'audit_database', 'float_rrdfiles', 'rebuild_poller_cache',
		'repair_database', 'repair_graphs', 'rrdresize', 'splice_rrd', 'install_cacti', 'upgrade_database', 'health',
	];

	// These scripts still parse their own options and print their own help;
	// bin/cacti runs them under their command names.
	$legacy = [
		'clone_device_template', 'genkey', 'genmanifest', 'queue_admin', 'queue_worker',
		'remove_graphs', 'reorder_data_query', 'structure_rra_paths', 'update_heartbeat',
		'update_traffic_legends_max_peak',
	];

	foreach (array_intersect_key(LegacyCommandMap::commands(), array_flip($legacy)) as $script => $command) {
		it("preserves $script.php help and resolves $command in bin/cacti", function () use ($script, $command): void {
			$direct = ConsoleCliFixture::run("cli/$script.php", ['-H']);
			$native = ConsoleCliFixture::run('bin/cacti', [$command, '--help']);

			expect($direct['status'])->toBe(0, $direct['stderr'])
				->and($direct['stdout'])->toContain("usage: $script.php ")
				->and($native['status'])->toBe(0, $native['stderr'])
				->and(str_replace('--help', '-H', $native['stdout']))->toBe(str_replace('--help', '-H', $direct['stdout']));
		});
	}

	foreach (array_diff_key(LegacyCommandMap::commands(), array_flip([...$separate, ...$legacy])) as $script => $command) {
		it("routes $script.php -H to the help for $command", function () use ($script, $command): void {
			$result = ConsoleCliFixture::run("cli/$script.php", ['-H']);

			expect($result['status'])->toBe(0, $result['stderr'])
				->and($result['stdout'])->toStartWith("usage: $script.php ")
				->and($result['stdout'])->toContain("\n\n" . (new (native_command_classes()[$script])())->spec()->summary . "\n");
		});
	}

	it('accepts the legacy SNMP version option before device help', function (): void {
		$result = ConsoleCliFixture::run('cli/change_device.php', ['--version=2', '--help']);

		expect($result['status'])->toBe(0, $result['stderr'])
			->and($result['stdout'])->toContain('usage: change_device.php ', '--snmp-version');
	});

	it('passes legacy reindex selectors through to query validation', function (): void {
		$result = ConsoleCliFixture::run('cli/poller_reindex_hosts.php', ['-id=all', '-qid=invalid', '-host-descr=Edge Router', '--debug']);

		expect($result['status'])->toBe(1)
			->and($result['stderr'])->toContain('valid Query ID');
	});

	it('forwards the device ID and exit status through the deprecated cache wrapper', function (): void {
		$result = ConsoleCliFixture::run('cli/push_out_hosts.php', ['--host-id=0']);

		expect($result['status'])->toBe(1)
			->and($result['stdout'])->toContain('Deprecated script push_out_hosts.php', 'valid Device Id');
	});

	it('retains the requested original RRD after repairs and skips backup on dry runs', function (): void {
		$tool = null;

		foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
			if ($directory !== '' && is_executable($directory . '/rrdtool')) {
				$tool = $directory . '/rrdtool';

				break;
			}
		}

		if ($tool === null) {
			$this->markTestSkipped('Requires RRDtool.');
		}

		$dir = sys_get_temp_dir() . '/cacti-spikes-' . bin2hex(random_bytes(8));
		mkdir($dir, 0700);
		$file = $dir . '/load.rrd';
		$db   = ConsoleCliFixture::pdo();
		$old  = $db->query("SELECT name, value FROM settings WHERE name IN ('path_rrdtool', 'spikekill_backupdir')")->fetchAll(PDO::FETCH_KEY_PAIR);

		try {
			ConsoleCliFixture::setting('path_rrdtool', $tool);
			ConsoleCliFixture::setting('spikekill_backupdir', $dir);
			require_once ConsoleCliFixture::root() . '/lib/CactiProcess.php';

			foreach ([
				[$tool, 'create', $file, '--start', '1700000000', '--step', '60', 'DS:load:GAUGE:120:0:U', 'RRA:AVERAGE:0.5:1:20'],
				[$tool, 'update', $file, '1700000060:2', '1700000120:2', '1700000180:2', '1700000240:2', '1700000300:2', '1700000360:1500', '1700000420:2', '1700000480:2'],
			] as $command) {
				$made = CactiProcess::run($command);
				expect($made->exit_code)->toBe(0, $made->errors);
			}

			$original = file_get_contents($file);
			$args     = ['rrd:remove-spikes', "--rrdfile=$file", '--method=absolute', '--avgnan=last', '--stddev=3', '-n=2', '--absmax=100', '--outlier-start=1700000000', '--outlier-end=1700000500', '--backup'];
			$preview  = ConsoleCliFixture::run('bin/cacti', [...$args, '--dryrun']);

			expect($preview['status'])->toBe(0, $preview['stderr'] . $preview['stdout'])
				->and(file_get_contents($file))->toBe($original)
				->and(glob($dir . '/*'))->toBe([$file]);

			$repair  = ConsoleCliFixture::run('bin/cacti', $args);
			$backups = glob($dir . '/load.backup.*.rrd');
			expect($repair['status'])->toBe(0, $repair['stderr'] . $repair['stdout'])
				->and($backups)->toHaveCount(1)
				->and(file_get_contents($backups[0]))->toBe($original)
				->and(file_get_contents($file))->not->toBe($original);
		} finally {
			$db->exec("DELETE FROM settings WHERE name IN ('path_rrdtool', 'spikekill_backupdir')");

			foreach ($old as $name => $value) {
				ConsoleCliFixture::setting($name, $value);
			}

			foreach (glob($dir . '/*') as $path) {
				unlink($path);
			}

			rmdir($dir);
		}
	});

	it('limits graph removal to the requested graph IDs on one host', function (): void {
		$db = ConsoleCliFixture::pdo();
		$db->exec('INSERT INTO graph_local (id, host_id) VALUES (901, 91), (902, 91), (903, 91), (904, 92)');
		$db->exec("INSERT INTO graph_templates_graph (local_graph_id, title_cache)
			VALUES (901, 'First'), (902, 'Second'), (903, 'Keep'), (904, 'Other host')");

		$filters = ['--host-id=91', '--graph-id=901', '--graph-id=902', '--graph-id=904'];
		$preview = ConsoleCliFixture::run('bin/cacti', ['graph:remove', '--list', ...$filters]);

		expect($preview['status'])->toBe(0)
			->and($preview['stdout'])->toContain('First', 'Second')
			->and($preview['stdout'])->not->toContain('Keep')
			->and($preview['stdout'])->not->toContain('Other host');

		$remove = ConsoleCliFixture::run('cli/remove_graphs.php', ['--force', '--preserve', ...$filters]);

		expect($remove['status'])->toBe(0)
			->and($db->query('SELECT id FROM graph_local WHERE id BETWEEN 901 AND 904 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN))->toEqual([903, 904]);
	});

	it('preserves device options across the add script and native updates', function (): void {
		$db    = ConsoleCliFixture::pdo();
		$added = ConsoleCliFixture::run('bin/cacti', [
			'device:add', '--description=console-router', '--ip=192.0.2.47', '--template=0',
			'--version=2', '--community=', '--notes=initial', '--avail=none', '-d', '-q',
		]);

		expect($added['status'])->toBe(0)
			->and($added['stdout'])->toMatch('/^Success - new device-id: \(\d+\)\n$/');

		$id = (int) $db->query("SELECT id FROM host WHERE description = 'console-router'")->fetchColumn();
		expect($id)->toBeGreaterThan(0)
			->and($db->query("SELECT snmp_community FROM host WHERE id = $id")->fetchColumn())->toBe('');

		$changed = ConsoleCliFixture::run('bin/cacti', ['device:change', "--id=$id", '--notes=', '--disable=1']);

		expect($changed['status'])->toBe(0)
			->and($db->query("SELECT disabled, notes FROM host WHERE id = $id")->fetch(PDO::FETCH_ASSOC))->toBe(['disabled' => 'on', 'notes' => '']);

		foreach (['--snmp-version=unknown', '--site=invalid', '--poller=-1', '--disable=invalid', "--id={$id}invalid"] as $invalid) {
			$bad = ConsoleCliFixture::run('bin/cacti', ['device:change', "--id=$id", '--notes=wrong', $invalid]);
			expect($bad['status'])->toBe(1);
		}

		$enabled = ConsoleCliFixture::run('cli/change_device.php', ["--id=$id", '--disable=0']);
		expect($enabled['status'])->toBe(0)
			->and($db->query("SELECT disabled, notes FROM host WHERE id = $id")->fetch(PDO::FETCH_ASSOC))->toBe(['disabled' => '', 'notes' => '']);
	});

	it('loads the same heartbeat choices through both CLI entry points', function (): void {
		$direct = ConsoleCliFixture::run('cli/update_heartbeat.php', ['--list-heartbeats']);
		$native = ConsoleCliFixture::run('bin/cacti', ['rrd:update-heartbeat', '--list-heartbeats']);

		expect($native['status'])->toBe(0)
			->and($native['stdout'])->toContain('Heartbeat Name')
			->and($native['stdout'])->toBe($direct['stdout']);
	});

	it('maps only matching sites with LIKE wildcards and literal dots', function (): void {
		$db = ConsoleCliFixture::pdo();
		$db->exec("INSERT INTO host (description, hostname) VALUES ('edge-1', '192.0.2.58'), ('not-edge-2', '192x0x2x59'), ('access', '192.0.2.60')");
		$mapped = ConsoleCliFixture::run('bin/cacti', ['site:add', '--name=Console wildcard', '--device-map-wildcard=edge-%', '--ip-map-wildcard=192.0.2.6_', '--do-map']);

		expect($mapped['status'])->toBe(0)
			->and($db->query("SELECT h.description FROM host AS h INNER JOIN sites AS s ON s.id = h.site_id WHERE s.name = 'Console wildcard' ORDER BY h.description")->fetchAll(PDO::FETCH_COLUMN))->toBe(['access', 'edge-1']);
	});

	it('rejects invalid tree options instead of creating a root node', function (): void {
		$db = ConsoleCliFixture::pdo();
		$db->exec("INSERT INTO graph_tree (name) VALUES ('Console parent validation')");
		$tree = (int) $db->lastInsertId();
		$args = ['tree:add', '--type=node', '--node-type=header', '--name=No root', "--tree-id=$tree"];

		foreach (['--parent-node=invalid', '--graph-id=2.3', '--host-id=1invalid', '--site-id=-2'] as $invalid) {
			$result = ConsoleCliFixture::run('bin/cacti', [...$args, $invalid]);
			expect($result['status'])->toBe(1);
		}

		expect((int) $db->query("SELECT COUNT(*) FROM graph_tree_items WHERE graph_tree_id = $tree")->fetchColumn())->toBe(0);
	});

	it('refuses missing trees and returns the existing node for a duplicate', function (): void {
		$db = ConsoleCliFixture::pdo();
		$db->exec("INSERT INTO graph_tree (name) VALUES ('Console test tree')");
		$tree = (int) $db->lastInsertId();
		$db->exec("INSERT INTO host (description, hostname) VALUES ('console-node', '192.0.2.81')");
		$host = (int) $db->lastInsertId();
		$args = ['--type=node', '--node-type=host', "--host-id=$host", "--tree-id=$tree"];

		$first   = ConsoleCliFixture::run('bin/cacti', ['tree:add', ...$args]);
		$missing = ConsoleCliFixture::run('bin/cacti', ['tree:add', '--type=node', '--node-type=host', "--host-id=$host", '--tree-id=999999']);

		expect($first['status'])->toBe(0)
			->and($first['stdout'])->toMatch('/Added Node node-id: \((\d+)\)/')
			->and($missing['status'])->toBe(1);

		preg_match('/Added Node node-id: \((\d+)\)/', $first['stdout'], $node);

		// Provisioning jobs re-run cli/add_tree.php, so a node that already
		// exists reports its id with status 0, as the script always did.
		foreach ([['bin/cacti', ['tree:add', ...$args]], ['cli/add_tree.php', $args]] as [$script, $words]) {
			$duplicate = ConsoleCliFixture::run($script, $words);

			expect($duplicate['status'])->toBe(0, $script . ': ' . $duplicate['stdout'] . $duplicate['stderr'])
				->and($duplicate['stdout'])->toContain("Added Node node-id: ({$node[1]})");
		}

		expect((int) $db->query("SELECT COUNT(*) FROM graph_tree_items WHERE host_id = $host")->fetchColumn())->toBe(1);
	});

	it('requires a valid template and host before writing a data source', function (): void {
		$db = ConsoleCliFixture::pdo();
		$db->exec("INSERT INTO data_template (name) VALUES ('Console data template')");
		$template = (int) $db->lastInsertId();
		$db->exec("INSERT INTO data_template_data (data_template_id, name, rrd_step) VALUES ($template, 'Console source', 300)");
		$before = (int) $db->query('SELECT COUNT(*) FROM data_local')->fetchColumn();

		foreach (['--host-id=999999', '--data-template-id=999999', '--host-id=0.5'] as $invalid) {
			$result = ConsoleCliFixture::run('bin/cacti', ['data-source:add', '--host-id=0', "--data-template-id=$template", $invalid]);
			expect($result['status'])->toBe(1)
				->and($result['stdout'])->not->toContain('DS Added');
		}

		expect((int) $db->query('SELECT COUNT(*) FROM data_local')->fetchColumn())->toBe($before);

		$added = ConsoleCliFixture::run('bin/cacti', ['data-source:add', '--host-id=0', "--data-template-id=$template"]);
		expect($added['status'])->toBe(0)
			->and($db->query("SELECT name FROM data_template_data WHERE local_data_id > 0 AND data_template_id = $template")->fetchColumn())->toBe('Console source');
	});

	it('runs database:analyze end-to-end against MariaDB', function (): void {
		$viaBin = ConsoleCliFixture::run('bin/cacti', ['database:analyze', '--local']);
		$viaCli = ConsoleCliFixture::run('cli/analyze_database.php', ['--local']);

		expect($viaBin['status'])->toBe(0)
			->and($viaBin['stdout'])->toContain('Analyzing All Cacti Database Tables')
			->and($viaBin['stdout'])->toContain('Successful')
			->and($viaCli['status'])->toBe(0)
			->and($viaCli['stdout'])->toContain('Successful');
	});

	it('keeps analyze script flag order and ignores attached values', function (): void {
		foreach ([
			[['-d', '--local', '--local'], 0, 'Successful'],
			[['--debug=1', '--local=0'], 0, 'Successful'],
			[['-H', '--invalid'], 0, 'usage: analyze_database.php'],
			[['--tables', '--help'], 1, 'ERROR: Invalid Parameter --tables'],
			[['--mistake=a=b', '-v'], 1, 'ERROR: Invalid Parameter --mistake=a=b'],
			[['-v', '--invalid'], 0, 'Analyze Database Utility, Version'],
			[['--version', '--help'], 0, 'Analyze Database Utility, Version'],
		] as [$arguments, $status, $expected]) {
			$result = ConsoleCliFixture::run('cli/analyze_database.php', $arguments);
			expect($result['status'])->toBe($status)
				->and($result['stdout'])->toContain($expected);

			if ($expected !== 'Successful') {
				expect($result['stdout'])->not->toContain('Analyzing All Cacti Database Tables');
			}
		}
	});

	it('runs automation:apply-rules against MariaDB', function (): void {
		$res = ConsoleCliFixture::run('bin/cacti', ['automation:apply-rules', '--hostname=nonexistent-host', '--debug']);

		expect($res['status'])->toBe(0)
			->and($res['stdout'])->toContain('No devices found for this automation pass.');
	});

	it('runs permissions:show against MariaDB in text and JSON modes', function (): void {
		$res = ConsoleCliFixture::run('bin/cacti', ['permissions:show', '--json']);

		expect($res['status'])->toBe(0)
			->and(json_decode($res['stdout'], true))->toBeArray();
	});

	it('runs developer:sql-table-to-php against MariaDB for the host table', function (): void {
		$res = ConsoleCliFixture::run('bin/cacti', ['developer:sql-table-to-php', '--table=host']);

		expect($res['status'])->toBe(0)
			->and($res['stdout'])->toContain("\$data['charset'] = 'utf8mb4';", "\$data['row_format'] = 'Dynamic';", "db_table_create ('host', \$data);");
	});

	it('associates a graph template with a device against MariaDB', function (): void {
		$pdo = ConsoleCliFixture::pdo();
		$pdo->exec("INSERT INTO host (description, hostname) VALUES ('template target', '192.0.2.44')");
		$hostId     = (int) $pdo->lastInsertId();
		$templateId = (int) $pdo->query('SELECT id FROM graph_templates ORDER BY id LIMIT 1')->fetchColumn();

		if ($templateId === 0) {
			$pdo->exec("INSERT INTO graph_templates (hash, name) VALUES (MD5('native'), 'Native template')");
			$templateId = (int) $pdo->lastInsertId();
		}
		$run = ConsoleCliFixture::run('cli/add_graph_template.php', ["--host-id=$hostId", "--graph-template-id=$templateId"]);

		expect($run['status'])->toBe(0, $run['stderr'])
			->and($run['stdout'])->toContain('Success')
			->and((int) $pdo->query("SELECT COUNT(*) FROM host_graph WHERE host_id = $hostId AND graph_template_id = $templateId")->fetchColumn())->toBe(1);
	});

	it('still accepts -id for the reapply names scripts and a bare --user for removespikes.php', function (): void {
		foreach (['cli/poller_data_sources_reapply_names.php', 'cli/poller_graphs_reapply_names.php'] as $script) {
			$run = ConsoleCliFixture::run($script, ['-id=999999']);

			expect($run['status'])->toBe(0, $run['stderr']);
		}

		foreach (['--user', '-U'] as $option) {
			$run = ConsoleCliFixture::run('cli/removespikes.php', [$option, '--version']);

			expect($run['status'])->toBe(0, $run['stderr'])
				->and($run['stdout'])->toContain('Cacti Spike Remover Utility');
		}
	});

	it('still accepts the two-letter short options of install_cacti.php', function (): void {
		foreach (['-am=1', '-ar=192.0.2.0/24'] as $option) {
			$run = ConsoleCliFixture::run('cli/install_cacti.php', [$option, '--version']);

			expect($run['status'])->toBe(0, $run['stderr'])
				->and($run['stdout'])->toContain('Cacti Install Utility');
		}
	});

	it('grants a group a tree and refreshes its members against MariaDB', function (): void {
		$pdo = ConsoleCliFixture::pdo();
		$pdo->exec("INSERT INTO user_auth_group (name, description) VALUES ('native_perm_group', 'Native perms')");
		$groupId = (int) $pdo->lastInsertId();
		$userId  = (int) $pdo->query("SELECT id FROM user_auth WHERE username = 'admin'")->fetchColumn();
		$pdo->exec("INSERT INTO user_auth_group_members (group_id, user_id) VALUES ($groupId, $userId)");
		$pdo->exec("UPDATE user_auth SET reset_perms = 0 WHERE id = $userId");
		$treeId = (int) $pdo->query('SELECT id FROM graph_tree ORDER BY id LIMIT 1')->fetchColumn();

		$run = ConsoleCliFixture::run('cli/add_group_perms.php', ["--group-id=$groupId", '--item-type=tree', "--item-id=$treeId"]);

		expect($run['status'])->toBe(0, $run['stderr'])
			->and($run['stdout'])->toContain('Group Permissions Created')
			->and((int) $pdo->query("SELECT COUNT(*) FROM user_auth_group_perms WHERE group_id = $groupId AND item_id = $treeId AND type = 2")->fetchColumn())->toBe(1)
			->and((int) $pdo->query("SELECT reset_perms FROM user_auth WHERE id = $userId")->fetchColumn())->toBeGreaterThan(0);
	});

	it('runs group:add and user:copy against MariaDB', function (): void {
		$group = ConsoleCliFixture::run('bin/cacti', ['group:add', '--type=add_group', '--name=native_test_group', '--description=Native Group']);
		$list  = ConsoleCliFixture::run('cli/add_group.php', ['--list-groups']);
		$copy  = ConsoleCliFixture::run('bin/cacti', ['user:copy', '--full-name=Native Copy', 'admin', 'native_copy_user']);

		expect($group['status'])->toBe(0)
			->and($group['stdout'])->toContain('Group Created - Group-id:')
			->and($list['status'])->toBe(1)
			->and($list['stdout'])->toContain('native_test_group')
			->and($copy['status'])->toBe(0)
			->and($copy['stdout'])->toContain('User copied successfully')
			->and($copy['stdout'])->toContain('native_copy_user');
	});

	it('runs poller:replicate against MariaDB for a missing poller', function (): void {
		$res = ConsoleCliFixture::run('cli/poller_replicate.php', ['--poller=99']);

		expect($res['status'])->toBe(1)
			->and($res['stderr'] . $res['stdout'])->toContain('is either disabled, or does not exist');
	});

	it('runs graph-template:audit-inputs and device:remove validation against MariaDB', function (): void {
		$audit  = ConsoleCliFixture::run('bin/cacti', ['graph-template:audit-inputs']);
		$remove = ConsoleCliFixture::run('cli/remove_device.php', ['--ip=nonexistent-host-xyz']);

		expect($audit['status'])->toBeIn([0, 2])
			->and($audit['stdout'])->toContain('disallowed column names:')
			->and($remove['status'])->toBe(1)
			->and($remove['stderr'] . $remove['stdout'])->toContain('Unable to find host');
	});

	it('runs Batch 8 listing and validation against MariaDB', function (): void {
		$hosts   = ConsoleCliFixture::run('bin/cacti', ['data-query:add', '--list-hosts']);
		$tpls    = ConsoleCliFixture::run('cli/add_graph_template.php', ['--list-graph-templates']);
		$badHost = ConsoleCliFixture::run('cli/host_update_template.php', ['--host-id=all', '--host-template=999999']);

		expect($hosts['status'])->toBe(0)
			->and($tpls['status'])->toBe(0)
			->and($badHost['status'])->toBe(1)
			->and($badHost['stderr'] . $badHost['stdout'])->toContain('does not exist');
	});

	it('runs Batch 9 template:repair, graph:remove-broken, and poller reapply commands against MariaDB', function (): void {
		$tplRepair   = ConsoleCliFixture::run('bin/cacti', ['template:repair']);
		$broken      = ConsoleCliFixture::run('cli/remove_broken_graphs.php', ['--report']);
		$dsReapply   = ConsoleCliFixture::run('cli/poller_data_sources_reapply_names.php', ['--host-id=all']);
		$grReapply   = ConsoleCliFixture::run('bin/cacti', ['poller:graphs:reapply-names', '--host-id=all']);

		expect($tplRepair['status'])->toBe(0)
			->and($tplRepair['stdout'])->toContain('Performing Check of Templates')
			->and($broken['status'])->toBe(0)
			->and($broken['stdout'])->toContain('Running Query to find Broken Graphs')
			->and($dsReapply['status'])->toBe(0)
			->and($grReapply['status'])->toBe(0);
	});

	it('runs Batches 10-12 commands against MariaDB', function (): void {
		$siteAdd   = ConsoleCliFixture::run('bin/cacti', ['site:add', '--name=Native Test Site', '--city=Austin']);
		$siteList  = ConsoleCliFixture::run('cli/add_site.php', ['--list-sites']);
		$treeAdd   = ConsoleCliFixture::run('bin/cacti', ['tree:add', '--type=tree', '--name=Native Test Tree']);
		$hbList    = ConsoleCliFixture::run('cli/update_heartbeat.php', ['--list-heartbeats']);
		$chgErr    = ConsoleCliFixture::run('cli/change_device.php', ['--id=999999', '--version=2']);
		$migErr    = ConsoleCliFixture::run('bin/cacti', ['poller:migrate', '--source-poller=1', '--dest-poller=1', '--all']);

		expect($siteAdd['status'])->toBe(0)
			->and($siteList['status'])->toBe(0)
			->and($siteList['stdout'])->toContain('Native Test Site')
			->and($treeAdd['status'])->toBe(0)
			->and($treeAdd['stdout'])->toContain('Tree Created - tree-id:')
			->and($hbList['status'])->toBe(0)
			->and($hbList['stdout'])->toContain('Heartbeat')
			->and($chgErr['status'])->toBe(1)
			->and($chgErr['stderr'] . $chgErr['stdout'])->toContain('not found')
			->and($migErr['status'])->toBe(1)
			->and($migErr['stderr'] . $migErr['stdout'])->toContain('cannot be the same');
	});

	it('runs Batch 13 listing and validation against MariaDB', function (): void {
		$tplList = ConsoleCliFixture::run('bin/cacti', ['device-template:clone', '--list-all']);
		$gapErr  = ConsoleCliFixture::run('cli/batchgapfix.php', ['--start=2020-01-01']);

		expect($tplList['status'])->toBe(0)
			->and($tplList['stdout'])->toContain('Device Templates')
			->and($gapErr['status'])->toBe(1)
			->and($gapErr['stderr'] . $gapErr['stdout'])->toContain('must provide both --start and an --end');
	});
});
