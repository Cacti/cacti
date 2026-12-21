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

use Cacti\Console\Command\AddDataQueryCommand;
use Cacti\Console\Command\AddDatasourceCommand;
use Cacti\Console\Command\AddGraphTemplateCommand;
use Cacti\Console\Command\AddGroupCommand;
use Cacti\Console\Command\AddGroupPermsCommand;
use Cacti\Console\Command\AddPermsCommand;
use Cacti\Console\Command\AddSiteCommand;
use Cacti\Console\Command\AddTreeCommand;
use Cacti\Console\Command\AnalyzeDatabaseCommand;
use Cacti\Console\Command\ApplyAutomationRulesCommand;
use Cacti\Console\Command\AuditGraphTemplateInputsCommand;
use Cacti\Console\Command\ChangeDeviceCommand;
use Cacti\Console\Command\ConvertTablesCommand;
use Cacti\Console\Command\CopyUserCommand;
use Cacti\Console\Command\FixMediumintCommand;
use Cacti\Console\Command\HostUpdateTemplateCommand;
use Cacti\Console\Command\ImportPackageCommand;
use Cacti\Console\Command\ImportTemplateCommand;
use Cacti\Console\Command\InstallCactiCommand;
use Cacti\Console\Command\RefreshCsrfCommand;
use Cacti\Console\Command\RemoveBrokenGraphsCommand;
use Cacti\Console\Command\RemoveDeviceCommand;
use Cacti\Console\Command\RepairTemplatesCommand;
use Cacti\Console\Command\ShowPermsCommand;
use Cacti\Console\Command\SqlTableToPhpCommand;
use Cacti\Console\Command\UpgradeDatabaseCommand;
use Cacti\Console\Command\VersionCommand;
use Cacti\Console\LegacyCommandMap;
use Cacti\Console\Testing\ConsoleTester;

require_once __DIR__ . '/../../Helpers/NativeCommands.php';

describe('native RefreshCsrfCommand', function (): void {
	it('runs natively and prints the deprecation notice', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = native_console_tester($root);

		expect($app->find('security:refresh-csrf'))->toBeInstanceOf(RefreshCsrfCommand::class);

		$run = $app->run(['security:refresh-csrf']);

		expect($run->status)->toBe(0)
			->and($run->output)->toContain('NOTE: CSRF tokens are now session-bound');
	});

	it('prints its command version with -v', function (): void {
		$root = dirname(__DIR__, 3);
		$run  = native_console_tester($root)->run(['refresh_csrf', '-v']);

		expect($run->status)->toBe(0)
			->and($run->output)->toContain('Cacti Refresh CSRF Secret Utility, Version');
	});

	it('rejects unknown arguments with usage', function (): void {
		$root = dirname(__DIR__, 3);
		$run  = native_console_tester($root)->run(['security:refresh-csrf', '--bogus']);

		expect($run->status)->toBe(1)
			->and($run->errors)->toContain("unrecognized option '--bogus'");
	});
});

describe('native VersionCommand', function (): void {
	$makeApp = static function (): ConsoleTester {
		$app = new ConsoleTester();
		$app->add(new VersionCommand('', static fn (): array => [
			'cli'            => '1.3.0',
			'copyright'      => 'Copyright (C) 2004-2026 The Cacti Group',
			'version'        => '1.3.0',
			'full'           => '1.3.0-dev',
			'text'           => 'Version 1.3.0',
			'text_full'      => 'Version 1.3.0-dev',
			'db_version'     => '1.3.0',
			'install_needed' => false,
			'text_false'     => '1.3.0',
			'text_true'      => '1.3.0-dev',
		]));

		return $app;
	};

	it('is registered by name and script under system:version and version', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = native_console_tester($root);

		expect($app->find('system:version'))->toBeInstanceOf(VersionCommand::class)
			->and($app->find('version'))->toBe($app->find('system:version'));
	});

	it('prints default, quiet, dev, version, and debug outputs', function () use ($makeApp): void {
		$tester = $makeApp();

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
			->and($debug->output)->toContain('CACTI_VERSION_TEXT = Version 1.3.0', 'CACTI_VERSION_TEXT_FULL', 'CACTI_VERSION_TEXT_CLI')
			->and($debug->output)->toMatch('/=>\s+Fresh = Not Required/')
			->and($debug->output)->toMatch('/0\.8\.8h \(Rel 1, Dev  ?\) => .*\n(?:.*\n)*?\s+=>\s+1\.3 Dev 328 = Upgrade/')
			->and($debug->output)->toMatch('/^  a b c $/m')
			->and($debug->output)->toMatch('/^c \S \+ \. 0\.8\.8h$/m');
	});
});

describe('native ShowPermsCommand', function (): void {
	it('is registered by name and script and renders text, grants, and JSON', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = native_console_tester($root);
		expect($app->find('permissions:show'))->toBeInstanceOf(ShowPermsCommand::class)
			->and($app->find('show_perms'))->toBe($app->find('permissions:show'));

		$testApp = new ConsoleTester();
		$testApp->add(new ShowPermsCommand(
			$root,
			static fn (): array => ['cacti' => ['SELECT' => true, 'DELETE' => false]],
			static fn (): array => [['GRANT ALL ON cacti.* TO cactiuser@localhost']]
		));
		$tester = $testApp;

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
	it('is registered by name and script and validates --table', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = native_console_tester($root);
		expect($app->find('developer:sql-table-to-php'))->toBeInstanceOf(SqlTableToPhpCommand::class)
			->and($app->find('sqltable_to_php'))->toBe($app->find('developer:sql-table-to-php'));

		$missing = $app->run(['developer:sql-table-to-php']);
		expect($missing->status)->toBe(1)
			->and($missing->errors)->toContain('You must provide a table name');
	});
});

describe('native AnalyzeDatabaseCommand', function (): void {
	it('is registered by name and script and prints its version', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = native_console_tester($root);
		expect($app->find('database:analyze'))->toBeInstanceOf(AnalyzeDatabaseCommand::class)
			->and($app->find('analyze_database'))->toBe($app->find('database:analyze'));

		$ver = $app->run(['database:analyze', '-v']);
		expect($ver->status)->toBe(0)
			->and($ver->output)->toContain('Cacti Analyze Database Utility, Version');
	});
});

describe('native ApplyAutomationRulesCommand', function (): void {
	it('is registered by name and script and validates required filters', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = native_console_tester($root);
		expect($app->find('automation:apply-rules'))->toBeInstanceOf(ApplyAutomationRulesCommand::class)
			->and($app->find('apply_automation_rules'))->toBe($app->find('automation:apply-rules'));

		$missing = $app->run(['automation:apply-rules']);
		$badId   = $app->run(['automation:apply-rules', '--ids=abc']);

		expect($missing->status)->toBe(1)
			->and($missing->errors)->toContain('ids, a hostname or host description pattern')
			->and($badId->status)->toBe(1)
			->and($badId->errors)->toContain('not a valid device');
	});
});

describe('native CopyUserCommand', function (): void {
	it('is registered by name and script and prints its version', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = native_console_tester($root);
		expect($app->find('user:copy'))->toBeInstanceOf(CopyUserCommand::class)
			->and($app->find('copy_user'))->toBe($app->find('user:copy'));

		$ver = $app->run(['user:copy', '-v']);
		expect($ver->status)->toBe(0)
			->and($ver->output)->toContain('Cacti Copy User Utility, Version');
	});
});

describe('native AddGroupCommand', function (): void {
	it('is registered by name and script and prints its version', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = native_console_tester($root);
		expect($app->find('group:add'))->toBeInstanceOf(AddGroupCommand::class)
			->and($app->find('add_group'))->toBe($app->find('group:add'));

		$ver = $app->run(['group:add', '-v']);
		expect($ver->status)->toBe(0)
			->and($ver->output)->toContain('Cacti Add Permissions Utility, Version');
	});
});

describe('native Batches 10-12 commands', function (): void {
	it('registers the commands and prints their versions', function (): void {
		$root = dirname(__DIR__, 3);
		$app  = native_console_tester($root);

		$expected = [
			['package:import', 'import_package', ImportPackageCommand::class, 'Cacti Import Template Utility, Version'],
			['template:import', 'import_template', ImportTemplateCommand::class, 'Cacti Import Template Utility, Version'],
			['database:convert-tables', 'convert_tables', ConvertTablesCommand::class, 'Cacti Database Conversion Utility, Version'],
			['database:upgrade', 'upgrade_database', UpgradeDatabaseCommand::class, 'Cacti Database Upgrade Utility, Version'],
			['tree:add', 'add_tree', AddTreeCommand::class, 'Cacti Add Tree Utility, Version'],
			['data-source:add', 'add_datasource', AddDatasourceCommand::class, 'Cacti Add Data Source, Version'],
			['site:add', 'add_site', AddSiteCommand::class, 'Cacti Add Site Utility, Version'],
			['device:change', 'change_device', ChangeDeviceCommand::class, 'Cacti Change Device Utility, Version'],
		];

		$tester = $app;

		foreach ($expected as [$name, $alias, $class, $versionText]) {
			expect($app->find($name))->toBeInstanceOf($class)
				->and($app->find($alias))->toBe($app->find($name));

			$ver = $tester->run([$name, '-v']);
			expect($ver->status)->toBe(0)
				->and($ver->output)->toContain($versionText);
		}
	});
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

it('runs each native command from its cli/ script under the name bin/cacti gives it', function (string $script, string $class): void {
	$root    = dirname(__DIR__, 3);
	$spec    = (new $class($root))->spec();
	$source  = (string) file_get_contents($root . '/cli/' . $script . '.php');
	$classes = LegacyCommandMap::commands();

	expect($classes[$script] ?? null)->toBe($spec->name)
		->and($spec->aliases)->toContain($script)
		->and($source)->toContain('use ' . $class . ';')
		->and($source)->toContain('CommandRunner');
})->with(static function (): array {
	$cases = [];

	foreach (native_command_classes() as $script => $class) {
		$cases[$script] = [$script, $class];
	}

	return $cases;
});

it('shows the site:add help when given no options, as add_site.php did', function (): void {
	$run = ConsoleTester::of(new AddSiteCommand())->run(['site:add']);

	expect($run->status)->toBe(0)
		->and($run->output)->toStartWith('usage: cacti site:add ');
});

it('registers the template, data query and database commands under their names and scripts', function (): void {
	$app = native_console_tester(dirname(__DIR__, 3));

	$expected = [
		['graph-template:audit-inputs', 'audit_graph_template_inputs', AuditGraphTemplateInputsCommand::class, 'Cacti Graph Template Input Audit, Version'],
		['group:permissions:add', 'add_group_perms', AddGroupPermsCommand::class, 'Cacti Add Group Permissions Utility, Version'],
		['permissions:add', 'add_perms', AddPermsCommand::class, 'Cacti Add Permissions Utility, Version'],
		['device:remove', 'remove_device', RemoveDeviceCommand::class, 'Cacti Remove Device Utility, Version'],
		['device:update-template', 'host_update_template', HostUpdateTemplateCommand::class, 'Cacti Retemplate Host Utility, Version'],
		['data-query:add', 'add_data_query', AddDataQueryCommand::class, 'Cacti Add Data Query Utility, Version'],
		['graph-template:add', 'add_graph_template', AddGraphTemplateCommand::class, 'Cacti Add Graph Template Utility, Version'],
		['graph:remove-broken', 'remove_broken_graphs', RemoveBrokenGraphsCommand::class, 'Cacti Remove Broken Graphs Utility, Version'],
		['template:repair', 'repair_templates', RepairTemplatesCommand::class, 'Cacti Database Template Repair Utility, Version'],
		['database:fix-mediumint', 'fix_mediumint', FixMediumintCommand::class, 'Cacti Fix Database Range Issue, Version'],
		['system:install', 'install_cacti', InstallCactiCommand::class, 'Cacti Install Utility, Version'],
	];

	foreach ($expected as [$name, $alias, $class, $versionText]) {
		$ver = $app->run([$name, '-v']);

		expect($app->find($name))->toBeInstanceOf($class)
			->and($app->find($alias))->toBe($app->find($name))
			->and($ver->status)->toBe(0)
			->and($ver->output)->toContain($versionText);
	}

	expect($app->run(['graph:remove-broken', '--report', '--remove'])->status)->toBe(1);
});

it('shows the help when given no options, as the old scripts did', function (string $class, string $name): void {
	$run = ConsoleTester::of(new $class())->run([$name]);

	expect($run->status)->toBe(0, $run->errors)
		->and($run->output)->toStartWith("usage: cacti $name ")
		->and($run->errors)->toBe('');
})->with([
	'add_tree.php'           => [AddTreeCommand::class, 'tree:add'],
	'change_device.php'      => [ChangeDeviceCommand::class, 'device:change'],
	'remove_device.php'      => [RemoveDeviceCommand::class, 'device:remove'],
	'add_graph_template.php' => [AddGraphTemplateCommand::class, 'graph-template:add'],
	'add_data_query.php'     => [AddDataQueryCommand::class, 'data-query:add'],
]);
