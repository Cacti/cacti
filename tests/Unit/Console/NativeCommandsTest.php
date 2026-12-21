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

use Cacti\Console\Command\AddGroupCommand;
use Cacti\Console\Command\AddGroupPermsCommand;
use Cacti\Console\Command\AddPermsCommand;
use Cacti\Console\Command\AddSiteCommand;
use Cacti\Console\Command\AddTreeCommand;
use Cacti\Console\Command\ChangeDeviceCommand;
use Cacti\Console\Command\CopyUserCommand;
use Cacti\Console\Command\HostUpdateTemplateCommand;
use Cacti\Console\Command\RemoveDeviceCommand;
use Cacti\Console\Command\ShowPermsCommand;
use Cacti\Console\LegacyCommandMap;
use Cacti\Console\Testing\ConsoleTester;

require_once __DIR__ . '/../../Helpers/NativeCommands.php';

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
			['tree:add', 'add_tree', AddTreeCommand::class, 'Cacti Add Tree Utility, Version'],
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

it('shows the help when given no options, as the old scripts did', function (string $class, string $name): void {
	$run = ConsoleTester::of(new $class())->run([$name]);

	expect($run->status)->toBe(0, $run->errors)
		->and($run->output)->toStartWith("usage: cacti $name ")
		->and($run->errors)->toBe('');
})->with([
	'add_tree.php'      => [AddTreeCommand::class, 'tree:add'],
	'change_device.php' => [ChangeDeviceCommand::class, 'device:change'],
	'remove_device.php' => [RemoveDeviceCommand::class, 'device:remove'],
]);
