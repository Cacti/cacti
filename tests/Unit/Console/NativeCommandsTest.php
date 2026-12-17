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

use Cacti\Console\Application;
use Cacti\Console\NativeApplication;
use Cacti\Console\Command\AddDataQueryCommand;
use Cacti\Console\Command\AddDatasourceCommand;
use Cacti\Console\Command\AddDeviceCommand;
use Cacti\Console\Command\AddGraphsCommand;
use Cacti\Console\Command\AddGraphTemplateCommand;
use Cacti\Console\Command\AddGroupCommand;
use Cacti\Console\Command\AddGroupPermsCommand;
use Cacti\Console\Command\AddPermsCommand;
use Cacti\Console\Command\AddSiteCommand;
use Cacti\Console\Command\AddTreeCommand;
use Cacti\Console\Command\AnalyzeDatabaseCommand;
use Cacti\Console\Command\ApplyAutomationRulesCommand;
use Cacti\Console\Command\AuditDatabaseCommand;
use Cacti\Console\Command\AuditGraphTemplateInputsCommand;
use Cacti\Console\Command\BatchGapFixCommand;
use Cacti\Console\Command\ChangeDeviceCommand;
use Cacti\Console\Command\CloneDeviceTemplateCommand;
use Cacti\Console\Command\Command;
use Cacti\Console\Command\ConvertTablesCommand;
use Cacti\Console\Command\CopyUserCommand;
use Cacti\Console\Command\FetchPluginsCommand;
use Cacti\Console\Command\FixMediumintCommand;
use Cacti\Console\Command\FloatRrdfilesCommand;
use Cacti\Console\Command\GenerateKeyCommand;
use Cacti\Console\Command\GenManifestCommand;
use Cacti\Console\Command\HostUpdateTemplateCommand;
use Cacti\Console\Command\ImportPackageCommand;
use Cacti\Console\Command\ImportTemplateCommand;
use Cacti\Console\Command\InputWhitelistCommand;
use Cacti\Console\Command\InstallCactiCommand;
use Cacti\Console\Command\Md5SumCommand;
use Cacti\Console\Command\MigratePollerCommand;
use Cacti\Console\Command\PluginManageCommand;
use Cacti\Console\Command\PollerDataSourcesReapplyNamesCommand;
use Cacti\Console\Command\PollerGraphsReapplyNamesCommand;
use Cacti\Console\Command\PollerOutputEmptyCommand;
use Cacti\Console\Command\PollerReindexHostsCommand;
use Cacti\Console\Command\PollerReplicateCommand;
use Cacti\Console\Command\PushOutHostsCommand;
use Cacti\Console\Command\RebuildPollerCacheCommand;
use Cacti\Console\Command\RefreshCsrfCommand;
use Cacti\Console\Command\RemoveBrokenGraphsCommand;
use Cacti\Console\Command\RemoveDeviceCommand;
use Cacti\Console\Command\RemoveGraphsCommand;
use Cacti\Console\Command\RemoveSpikesCommand;
use Cacti\Console\Command\ReorderDataQueryCommand;
use Cacti\Console\Command\RepairDatabaseCommand;
use Cacti\Console\Command\RepairGraphsCommand;
use Cacti\Console\Command\RepairTemplatesCommand;
use Cacti\Console\Command\RrdresizeCommand;
use Cacti\Console\Command\ShowPermsCommand;
use Cacti\Console\Command\SpliceRrdCommand;
use Cacti\Console\Command\SqlTableToPhpCommand;
use Cacti\Console\Command\StructureRraPathsCommand;
use Cacti\Console\Command\UpdateHeartbeatCommand;
use Cacti\Console\Command\UpdateTrafficLegendsCommand;
use Cacti\Console\Command\UpgradeDatabaseCommand;
use Cacti\Console\Command\VersionCommand;
use Cacti\Console\LegacyCommandMap;
use Cacti\Console\Testing\ConsoleTester;

describe('native RefreshCsrfCommand', function (): void {
	it('runs in-process via NativeApplication and prints the deprecation notice', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = NativeApplication::create($root);

		expect($app->find('security:refresh-csrf'))->toBeInstanceOf(RefreshCsrfCommand::class);

		$run = (new ConsoleTester($app))->run(['security:refresh-csrf']);

		expect($run->status)->toBe(0)
			->and($run->output)->toContain('NOTE: CSRF tokens are now session-bound');
	});

	it('prints its command version with -v', function (): void {
		$root = dirname(__DIR__, 3);
		$run  = (new ConsoleTester(NativeApplication::create($root)))->run(['refresh_csrf', '-v']);

		expect($run->status)->toBe(0)
			->and($run->output)->toContain('Cacti Refresh CSRF Secret Utility, Version');
	});

	it('rejects unknown arguments with usage', function (): void {
		$root = dirname(__DIR__, 3);
		$run  = (new ConsoleTester(NativeApplication::create($root)))->run(['security:refresh-csrf', '--bogus']);

		expect($run->status)->toBe(1)
			->and($run->errors)->toContain("unrecognized option '--bogus'");
	});
});

describe('native VersionCommand', function (): void {
	$makeApp = static function (): Application {
		$app = new Application('Cacti', '1.3.0');
		$app->add(new VersionCommand('', static fn (): array => [
			'cli'            => '1.3.0',
			'copyright'      => 'Copyright (C) 2004-2026 The Cacti Group',
			'version'        => '1.3.0',
			'full'           => '1.3.0-dev',
			'text_full'      => 'Version 1.3.0-dev',
			'db_version'     => '1.3.0',
			'install_needed' => false,
			'text_false'     => '1.3.0',
			'text_true'      => '1.3.0-dev',
		]));

		return $app;
	};

	it('is registered in NativeApplication under system:version and version', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = NativeApplication::create($root);

		expect($app->find('system:version'))->toBeInstanceOf(VersionCommand::class)
			->and($app->find('version'))->toBe($app->find('system:version'));
	});

	it('prints default, quiet, dev, version, and debug outputs', function () use ($makeApp): void {
		$tester = new ConsoleTester($makeApp());

		$default = $tester->run(['system:version']);
		$quiet   = $tester->run(['system:version', '-q']);
		$dev     = $tester->run(['system:version', '--dev']);
		$ver     = $tester->run(['system:version', '-V']);
		$debug   = $tester->run(['system:version', '--debug']);

		expect($default->status)->toBe(0)
			->and($default->output)->toContain('Full: Version 1.3.0-dev')
			->and($default->output)->toContain('Code: 1.3.0-dev')
			->and($quiet->status)->toBe(0)
			->and(trim($quiet->output))->toBe('1.3.0-dev')
			->and($dev->status)->toBe(0)
			->and(trim($dev->output))->toStartWith('1.3.0.99.')
			->and($ver->status)->toBe(0)
			->and(trim($ver->output))->toBe('Cacti Version Utility, Version 1.3.0, Copyright (C) 2004-2026 The Cacti Group')
			->and($debug->status)->toBe(0)
			->and($debug->output)->toContain('CACTI_VERSION_TEXT_FULL');
	});
});

describe('native GenerateKeyCommand', function (): void {
	it('is registered in NativeApplication under security:generate-key and genkey', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = NativeApplication::create($root);

		expect($app->find('security:generate-key'))->toBeInstanceOf(GenerateKeyCommand::class)
			->and($app->find('genkey'))->toBe($app->find('security:generate-key'));
	});

	it('generates and replaces a package keypair in a temp directory', function (): void {
		$root   = dirname(__DIR__, 3);
		$tmpDir = sys_get_temp_dir() . '/cacti-genkey-' . uniqid();
		$app    = new Application('Cacti', '1.3.0');
		$app->add(new GenerateKeyCommand($root, $tmpDir));
		$tester = new ConsoleTester($app);

		try {
			$missingMode = $tester->run(['security:generate-key']);
			expect($missingMode->status)->toBe(1)
				->and($missingMode->errors)->toContain('--replace or --generate');

			$created = $tester->run([
				'security:generate-key',
				'--generate',
				'--author=Test Author',
				'--homepage=https://example.test',
				'--email=test@example.test',
			]);
			expect($created->status)->toBe(0)
				->and($created->output)->toContain('SUCCESS!!')
				->and(is_file($tmpDir . '/package.pem'))->toBeTrue()
				->and(is_file($tmpDir . '/package.key'))->toBeTrue()
				->and(is_file($tmpDir . '/package.pub'))->toBeTrue()
				->and(is_file($tmpDir . '/package.info'))->toBeTrue();

			$exists = $tester->run([
				'security:generate-key',
				'--generate',
				'--author=Test Author',
				'--homepage=https://example.test',
				'--email=test@example.test',
			]);
			expect($exists->status)->toBe(1)
				->and($exists->errors)->toContain('--replace');
		} finally {
			foreach (['package.pem', 'package.key', 'package.pub', 'package.info'] as $file) {
				@unlink($tmpDir . '/' . $file);
			}
			@rmdir($tmpDir);
		}
	});
});

describe('native Md5SumCommand', function (): void {
	it('is registered in NativeApplication under integrity:md5 and md5sum', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = NativeApplication::create($root);

		expect($app->find('integrity:md5'))->toBeInstanceOf(Md5SumCommand::class)
			->and($app->find('md5sum'))->toBe($app->find('integrity:md5'));
	});

	it('creates and verifies checksums on a temp Cacti tree and detects mismatches', function (): void {
		$root   = dirname(__DIR__, 3);
		$tmpDir = sys_get_temp_dir() . '/cacti-md5-' . uniqid();
		mkdir($tmpDir . '/include', 0755, true);
		file_put_contents($tmpDir . '/include/config.php.dist', "<?php\n");
		file_put_contents($tmpDir . '/sample.php', "<?php echo 1;\n");

		$app = new Application('Cacti', '1.3.0');
		$app->add(new Md5SumCommand($root));
		$tester = new ConsoleTester($app);

		try {
			$badRoot = $tester->run(['integrity:md5', '--basedir=' . $tmpDir . '/include']);
			expect($badRoot->status)->toBe(2);

			$created = $tester->run(['integrity:md5', '--create', '--basedir=' . $tmpDir]);
			expect($created->status)->toBe(0)
				->and(is_file($tmpDir . '/.md5sum'))->toBeTrue();

			$verified = $tester->run(['integrity:md5', '--basedir=' . $tmpDir]);
			expect($verified->status)->toBe(0)
				->and($verified->output)->toBe('');

			file_put_contents($tmpDir . '/sample.php', "<?php echo 2;\n");

			$mismatch = $tester->run(['integrity:md5', '--show', '--basedir=' . $tmpDir]);
			expect($mismatch->status)->toBe(0)
				->and($mismatch->output)->toContain('sample.php: FAILED')
				->and($mismatch->output)->toContain('Read:');

			$quietMismatch = $tester->run(['integrity:md5', '-q', '--basedir=' . $tmpDir]);
			expect($quietMismatch->status)->toBe(8);
		} finally {
			@unlink($tmpDir . '/.md5sum');
			@unlink($tmpDir . '/sample.php');
			@unlink($tmpDir . '/include/config.php.dist');
			@rmdir($tmpDir . '/include');
			@rmdir($tmpDir);
		}
	});
});

describe('native PollerOutputEmptyCommand', function (): void {
	it('is registered in NativeApplication and prints processed RRD count', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = NativeApplication::create($root);
		expect($app->find('poller:clear-empty-output'))->toBeInstanceOf(PollerOutputEmptyCommand::class)
			->and($app->find('poller_output_empty'))->toBe($app->find('poller:clear-empty-output'));

		$testApp = new Application('Cacti', '1.3.0');
		$testApp->add(new PollerOutputEmptyCommand($root, static fn (): int => 42));
		$run = (new ConsoleTester($testApp))->run(['poller:clear-empty-output']);

		expect($run->status)->toBe(0)
			->and(trim($run->output))->toBe('There were 42 RRD updates made this pass');
	});
});

describe('native ShowPermsCommand', function (): void {
	it('is registered in NativeApplication and renders text, grants, and JSON', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = NativeApplication::create($root);
		expect($app->find('permissions:show'))->toBeInstanceOf(ShowPermsCommand::class)
			->and($app->find('show_perms'))->toBe($app->find('permissions:show'));

		$testApp = new Application('Cacti', '1.3.0');
		$testApp->add(new ShowPermsCommand(
			$root,
			static fn (): array => ['cacti' => ['SELECT' => true, 'DELETE' => false]],
			static fn (): array => [['GRANT ALL ON cacti.* TO cactiuser@localhost']]
		));
		$tester = new ConsoleTester($testApp);

		$text   = $tester->run(['permissions:show']);
		$grants = $tester->run(['permissions:show', '--grant']);
		$json   = $tester->run(['permissions:show', '--json']);

		expect($text->status)->toBe(0)
			->and($text->output)->toContain('cacti')
			->and($text->output)->toContain('SELECT   Yes')
			->and($grants->status)->toBe(0)
			->and($grants->output)->toContain('GRANT ALL ON cacti.*')
			->and($json->status)->toBe(0)
			->and($json->output)->toContain('"select": true');
	});
});

describe('native SqlTableToPhpCommand', function (): void {
	it('is registered in NativeApplication and validates --table', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = NativeApplication::create($root);
		expect($app->find('developer:sql-table-to-php'))->toBeInstanceOf(SqlTableToPhpCommand::class)
			->and($app->find('sqltable_to_php'))->toBe($app->find('developer:sql-table-to-php'));

		$missing = (new ConsoleTester($app))->run(['developer:sql-table-to-php']);
		expect($missing->status)->toBe(1)
			->and($missing->errors)->toContain('You must provide a table name');
	});
});

describe('native GenManifestCommand', function (): void {
	it('is registered in NativeApplication and validates --directory', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = NativeApplication::create($root);
		expect($app->find('package:generate-manifest'))->toBeInstanceOf(GenManifestCommand::class)
			->and($app->find('genmanifest'))->toBe($app->find('package:generate-manifest'));

		$help    = (new ConsoleTester($app))->run(['package:generate-manifest']);
		$missing = (new ConsoleTester($app))->run(['package:generate-manifest', '--list']);

		expect($help->status)->toBe(0)
			->and($help->output)->toContain('usage: cacti package:generate-manifest')
			->and($missing->status)->toBe(1)
			->and($missing->errors)->toContain('Package Directory is a mandatory option');
	});
});

describe('native InputWhitelistCommand', function (): void {
	it('is registered in NativeApplication and prints its version', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = NativeApplication::create($root);
		expect($app->find('security:input-whitelist'))->toBeInstanceOf(InputWhitelistCommand::class)
			->and($app->find('input_whitelist'))->toBe($app->find('security:input-whitelist'));

		$ver = (new ConsoleTester($app))->run(['security:input-whitelist', '-v']);
		expect($ver->status)->toBe(0)
			->and($ver->output)->toContain('Cacti Data Input Whitelist Utility, Version');
	});
});

describe('native AnalyzeDatabaseCommand', function (): void {
	it('is registered in NativeApplication and prints its version', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = NativeApplication::create($root);
		expect($app->find('database:analyze'))->toBeInstanceOf(AnalyzeDatabaseCommand::class)
			->and($app->find('analyze_database'))->toBe($app->find('database:analyze'));

		$ver = (new ConsoleTester($app))->run(['database:analyze', '-v']);
		expect($ver->status)->toBe(0)
			->and($ver->output)->toContain('Cacti Analyze Database Utility, Version');
	});
});

describe('native ApplyAutomationRulesCommand', function (): void {
	it('is registered in NativeApplication and validates required filters', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = NativeApplication::create($root);
		expect($app->find('automation:apply-rules'))->toBeInstanceOf(ApplyAutomationRulesCommand::class)
			->and($app->find('apply_automation_rules'))->toBe($app->find('automation:apply-rules'));

		$missing = (new ConsoleTester($app))->run(['automation:apply-rules']);
		$badId   = (new ConsoleTester($app))->run(['automation:apply-rules', '--ids=abc']);

		expect($missing->status)->toBe(1)
			->and($missing->errors)->toContain('ids, a hostname or host description pattern')
			->and($badId->status)->toBe(1)
			->and($badId->errors)->toContain('not a valid device');
	});
});

describe('native PollerReplicateCommand', function (): void {
	it('is registered in NativeApplication and prints its version', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = NativeApplication::create($root);
		expect($app->find('poller:replicate'))->toBeInstanceOf(PollerReplicateCommand::class)
			->and($app->find('poller_replicate'))->toBe($app->find('poller:replicate'));

		$ver = (new ConsoleTester($app))->run(['poller:replicate', '-v']);
		expect($ver->status)->toBe(0)
			->and($ver->output)->toContain('Cacti Poller Full Sync Utility, Version');
	});
});

describe('native CopyUserCommand', function (): void {
	it('is registered in NativeApplication and prints its version', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = NativeApplication::create($root);
		expect($app->find('user:copy'))->toBeInstanceOf(CopyUserCommand::class)
			->and($app->find('copy_user'))->toBe($app->find('user:copy'));

		$ver = (new ConsoleTester($app))->run(['user:copy', '-v']);
		expect($ver->status)->toBe(0)
			->and($ver->output)->toContain('Cacti Copy User Utility, Version');
	});
});

describe('native AddGroupCommand', function (): void {
	it('is registered in NativeApplication and prints its version', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = NativeApplication::create($root);
		expect($app->find('group:add'))->toBeInstanceOf(AddGroupCommand::class)
			->and($app->find('add_group'))->toBe($app->find('group:add'));

		$ver = (new ConsoleTester($app))->run(['group:add', '-v']);
		expect($ver->status)->toBe(0)
			->and($ver->output)->toContain('Cacti Add Permissions Utility, Version');
	});
});

describe('native Batch 7 commands', function (): void {
	it('registers audit_graph_template_inputs, add_group_perms, add_perms, remove_device, and push_out_hosts', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = NativeApplication::create($root);

		expect($app->find('graph-template:audit-inputs'))->toBeInstanceOf(AuditGraphTemplateInputsCommand::class)
			->and($app->find('audit_graph_template_inputs'))->toBe($app->find('graph-template:audit-inputs'))
			->and($app->find('group:permissions:add'))->toBeInstanceOf(AddGroupPermsCommand::class)
			->and($app->find('add_group_perms'))->toBe($app->find('group:permissions:add'))
			->and($app->find('permissions:add'))->toBeInstanceOf(AddPermsCommand::class)
			->and($app->find('add_perms'))->toBe($app->find('permissions:add'))
			->and($app->find('device:remove'))->toBeInstanceOf(RemoveDeviceCommand::class)
			->and($app->find('remove_device'))->toBe($app->find('device:remove'))
			->and($app->find('poller:push-hosts'))->toBeInstanceOf(PushOutHostsCommand::class)
			->and($app->find('push_out_hosts'))->toBe($app->find('poller:push-hosts'));

		$tester = new ConsoleTester($app);
		expect($tester->run(['graph-template:audit-inputs', '-v'])->output)->toContain('Cacti Graph Template Input Audit, Version')
			->and($tester->run(['group:permissions:add', '-v'])->output)->toContain('Cacti Add Group Permissions Utility, Version')
			->and($tester->run(['permissions:add', '-v'])->output)->toContain('Cacti Add Permissions Utility, Version')
			->and($tester->run(['device:remove', '-v'])->output)->toContain('Cacti Remove Device Utility, Version')
			->and($tester->run(['poller:push-hosts', '-v'])->output)->toContain('Cacti Repopulate poller cache Tool, Version');
	});
});

describe('native Batch 8 commands', function (): void {
	it('registers host_update_template, reorder_data_query, plugin_manage, add_data_query, and add_graph_template', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = NativeApplication::create($root);

		expect($app->find('device:update-template'))->toBeInstanceOf(HostUpdateTemplateCommand::class)
			->and($app->find('host_update_template'))->toBe($app->find('device:update-template'))
			->and($app->find('data-query:reorder'))->toBeInstanceOf(ReorderDataQueryCommand::class)
			->and($app->find('reorder_data_query'))->toBe($app->find('data-query:reorder'))
			->and($app->find('plugin:manage'))->toBeInstanceOf(PluginManageCommand::class)
			->and($app->find('plugin_manage'))->toBe($app->find('plugin:manage'))
			->and($app->find('data-query:add'))->toBeInstanceOf(AddDataQueryCommand::class)
			->and($app->find('add_data_query'))->toBe($app->find('data-query:add'))
			->and($app->find('graph-template:add'))->toBeInstanceOf(AddGraphTemplateCommand::class)
			->and($app->find('add_graph_template'))->toBe($app->find('graph-template:add'));

		$tester = new ConsoleTester($app);
		expect($tester->run(['device:update-template', '-v'])->output)->toContain('Cacti Retemplate Host Utility, Version')
			->and($tester->run(['data-query:reorder', '-v'])->output)->toContain('Cacti Reorder Data Query Utility, Version')
			->and($tester->run(['plugin:manage', '-v'])->output)->toContain('Cacti Install Utility, Version')
			->and($tester->run(['plugin:manage', '--enable', '--disable'])->status)->toBe(1)
			->and($tester->run(['data-query:add', '-v'])->output)->toContain('Cacti Add Data Query Utility, Version')
			->and($tester->run(['graph-template:add', '-v'])->output)->toContain('Cacti Add Graph Template Utility, Version');
	});
});

describe('native Batch 9 commands', function (): void {
	it('registers poller_data_sources_reapply_names, poller_graphs_reapply_names, remove_broken_graphs, repair_templates, and fix_mediumint', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = NativeApplication::create($root);

		expect($app->find('poller:data-sources:reapply-names'))->toBeInstanceOf(PollerDataSourcesReapplyNamesCommand::class)
			->and($app->find('poller_data_sources_reapply_names'))->toBe($app->find('poller:data-sources:reapply-names'))
			->and($app->find('poller:graphs:reapply-names'))->toBeInstanceOf(PollerGraphsReapplyNamesCommand::class)
			->and($app->find('poller_graphs_reapply_names'))->toBe($app->find('poller:graphs:reapply-names'))
			->and($app->find('graph:remove-broken'))->toBeInstanceOf(RemoveBrokenGraphsCommand::class)
			->and($app->find('remove_broken_graphs'))->toBe($app->find('graph:remove-broken'))
			->and($app->find('template:repair'))->toBeInstanceOf(RepairTemplatesCommand::class)
			->and($app->find('repair_templates'))->toBe($app->find('template:repair'))
			->and($app->find('database:fix-mediumint'))->toBeInstanceOf(FixMediumintCommand::class)
			->and($app->find('fix_mediumint'))->toBe($app->find('database:fix-mediumint'));

		$tester = new ConsoleTester($app);
		expect($tester->run(['poller:data-sources:reapply-names', '-v'])->output)->toContain('Cacti Reapply Data Source Names Utility, Version')
			->and($tester->run(['poller:graphs:reapply-names', '-v'])->output)->toContain('Cacti Reapply graph Names Utility, Version')
			->and($tester->run(['graph:remove-broken', '-v'])->output)->toContain('Cacti Remove Broken Graphs Utility, Version')
			->and($tester->run(['graph:remove-broken', '--report', '--remove'])->status)->toBe(1)
			->and($tester->run(['template:repair', '-v'])->output)->toContain('Cacti Database Template Repair Utility, Version')
			->and($tester->run(['database:fix-mediumint', '-v'])->output)->toContain('Cacti Fix Database Range Issue, Version');
	});
});

describe('native Batches 10-12 commands (15 scripts)', function (): void {
	it('registers all 15 commands and prints their versions', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = NativeApplication::create($root);

		$expected = [
			['plugin:fetch', 'fetch_plugins', FetchPluginsCommand::class, 'Cacti Fetch Latest Plugins Utility, Version'],
			['package:import', 'import_package', ImportPackageCommand::class, 'Cacti Import Template Utility, Version'],
			['template:import', 'import_template', ImportTemplateCommand::class, 'Cacti Import Template Utility, Version'],
			['database:convert-tables', 'convert_tables', ConvertTablesCommand::class, 'Cacti Database Conversion Utility, Version'],
			['database:upgrade', 'upgrade_database', UpgradeDatabaseCommand::class, 'Cacti Database Upgrade Utility, Version'],
			['graph:remove', 'remove_graphs', RemoveGraphsCommand::class, 'Cacti Remove Graphs Utility, Version'],
			['rrd:structure-paths', 'structure_rra_paths', StructureRraPathsCommand::class, 'Cacti Structured Paths Creation Utility, Version'],
			['rrd:update-heartbeat', 'update_heartbeat', UpdateHeartbeatCommand::class, 'Cacti Update RRDfile Heartbeat Utility, Version'],
			['tree:add', 'add_tree', AddTreeCommand::class, 'Cacti Add Tree Utility, Version'],
			['rrd:remove-spikes', 'removespikes', RemoveSpikesCommand::class, 'Cacti Spike Remover Utility, Version'],
			['data-source:add', 'add_datasource', AddDatasourceCommand::class, 'Cacti Add Data Source, Version'],
			['poller:migrate', 'migrate_poller', MigratePollerCommand::class, 'Cacti Add Permissions Utility, Version'],
			['poller:reindex', 'poller_reindex_hosts', PollerReindexHostsCommand::class, 'Cacti Reindex hosts Tool, Version'],
			['site:add', 'add_site', AddSiteCommand::class, 'Cacti Add Site Utility, Version'],
			['device:change', 'change_device', ChangeDeviceCommand::class, 'Cacti Change Device Utility, Version'],
		];

		$tester = new ConsoleTester($app);

		foreach ($expected as [$name, $alias, $class, $versionText]) {
			expect($app->find($name))->toBeInstanceOf($class)
				->and($app->find($alias))->toBe($app->find($name));

			$ver = $tester->run([$name, '-v']);
			expect($ver->status)->toBe(0)
				->and($ver->output)->toContain($versionText);
		}
	});
});

describe('native Batch 13 commands', function (): void {
	it('registers clone_device_template, batchgapfix, and install_cacti', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = NativeApplication::create($root);

		$expected = [
			['device-template:clone', 'clone_device_template', CloneDeviceTemplateCommand::class, 'Cacti Device Template Cloning Utility, Version'],
			['rrd:batch-gap-fix', 'batchgapfix', BatchGapFixCommand::class, 'Cacti Batch Graph Gap Fill Utility, Version'],
			['system:install', 'install_cacti', InstallCactiCommand::class, 'Cacti Install Utility, Version'],
		];

		$tester = new ConsoleTester($app);

		foreach ($expected as [$name, $alias, $class, $versionText]) {
			expect($app->find($name))->toBeInstanceOf($class)
				->and($app->find($alias))->toBe($app->find($name));

			$ver = $tester->run([$name, '-v']);
			expect($ver->status)->toBe(0)
				->and($ver->output)->toContain($versionText);
		}
	});
});

describe('native UpdateTrafficLegendsCommand', function (): void {
	it('registers the traffic legend update natively and passes only the given options to its script', function (): void {
		$app     = NativeApplication::create(dirname(__DIR__, 3));
		$command = $app->find('graph-template:update-traffic-legends');

		expect($command)->toBeInstanceOf(UpdateTrafficLegendsCommand::class)
			->and($app->find('update_traffic_legends_max_peak'))->toBe($command);

		$ver = (new ConsoleTester($app))->run(['graph-template:update-traffic-legends', '-v']);
		expect($ver->status)->toBe(0)
			->and($ver->output)->toContain('Cacti Traffic Legend Max Peak Update Utility, Version');

		$parse = static fn (array $words): array => \Cacti\Console\Command\InvocationArgv::toArgv(\Cacti\Console\Input\ArgumentParser::parse($command->spec(), $words));

		expect($parse([]))->toBe([])
			->and($parse(['--dry-run', '--batch-size=25']))->toBe(['--dry-run', '--batch-size=25'])
			->and($parse(['--apply']))->toBe(['--apply']);
	});
});

describe('native remaining 8 commands and 100% LegacyCommandMap parity', function (): void {
	it('registers all remaining 8 commands and retains standalone script fallbacks', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = NativeApplication::create($root);

		$expected = [
			['graph:add', 'add_graphs', AddGraphsCommand::class, 'Cacti Add Graphs Utility, Version'],
			['rrd:float-files', 'float_rrdfiles', FloatRrdfilesCommand::class, 'Cacti RRDfile Data Float Tool, Version'],
			['rrd:resize', 'rrdresize', RrdresizeCommand::class, 'Cacti RRDfile Reassign Data Template, Version'],
			['rrd:splice', 'splice_rrd', SpliceRrdCommand::class, 'Cacti RRDfile Splicer Utility, Version'],
			['database:repair', 'repair_database', RepairDatabaseCommand::class, 'Cacti Database Repair Utility, Version'],
			['graph:repair', 'repair_graphs', RepairGraphsCommand::class, 'Cacti Graph Repair Tool, Version'],
			['database:audit', 'audit_database', AuditDatabaseCommand::class, 'Cacti Database Audit Utility, Version'],
			['device:add', 'add_device', AddDeviceCommand::class, 'Cacti Add Device Utility, Version'],
			['poller:rebuild-cache', 'rebuild_poller_cache', RebuildPollerCacheCommand::class, 'Cacti Rebuild poller cache Tool, Version'],
		];

		$tester = new ConsoleTester($app);

		foreach ($expected as [$name, $alias, $class, $versionText]) {
			expect($app->find($name))->toBeInstanceOf($class)
				->and($app->find($alias))->toBe($app->find($name));

			$ver = $tester->run([$name, '-v']);
			expect($ver->status)->toBe(0)
				->and($ver->output)->toContain($versionText);
		}

		foreach (LegacyCommandMap::commands() as $script => $name) {
			$type = in_array($script, ['health', 'queue_admin', 'queue_worker'], true) ? \Cacti\Console\Command\CapturedScriptCommand::class : Command::class;
			expect($app->find($name))->toBeInstanceOf($type)
				->and($app->find($script))->toBe($app->find($name));
		}
	});
});

it('passes only active filters to reindex workers and keeps descriptions in one argument', function (): void {
	$command = new PollerReindexHostsCommand();
	$filters = new ReflectionMethod($command, 'childFilters');

	expect($filters->invoke($command, -1, -1, '', false, false))->toBe([])
		->and($filters->invoke($command, 0, 0, '', false, false))->toBe([])
		->and($filters->invoke($command, 3, 8, 'North Campus', true, true))
		->toBe(['--debug', '--id=3', '--qid=8', '--host-descr=North Campus', '--force']);
});

it('preserves nullable mediumint columns and numeric zero defaults', function (): void {
	$command  = new FixMediumintCommand();
	$modify   = new ReflectionMethod($command, 'buildModifyColumn');
	$values   = [];
	$metadata = ['Extra' => '', 'Null' => 'YES', 'Default' => null];

	expect($modify->invokeArgs($command, ['local_data_id', $metadata, &$values]))
		->toBe('MODIFY COLUMN `local_data_id` int(10) unsigned DEFAULT NULL')
		->and($values)->toBe([]);

	$metadata['Default'] = '0';
	$metadata['Null']    = 'NO';
	expect($modify->invokeArgs($command, ['local_data_id', $metadata, &$values]))
		->toBe('MODIFY COLUMN `local_data_id` int(10) unsigned NOT NULL DEFAULT ?')
		->and($values)->toBe(['0']);
});

it('selects the same hosts for both name reapplication commands', function (array $words, ?array $expected): void {
	foreach ([new PollerGraphsReapplyNamesCommand(), new PollerDataSourcesReapplyNamesCommand()] as $command) {
		$in = \Cacti\Console\Input\ArgumentParser::parse($command->spec(), $words);

		expect(\Cacti\Console\Command\ReapplyNameFilter::hosts($in))->toBe($expected);
	}
})->with([
	'all'        => [['--host-id=ALL'], []],
	'alias'      => [['--id=7'], [7]],
	'hostless'   => [['--host-id=0'], [0]],
	'precedence' => [['--host-id=3,4', '--id=8'], [3, 4]],
	'mixed'      => [['--host-id=1,bad,0,-1,5'], [1, 5]],
	'invalid'    => [['--host-id=bad,0'], null],
	'missing'    => [[], null],
]);
