<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

use Cacti\Console\Testing\ConsoleTester;

require_once __DIR__ . '/../../Helpers/NativeCommands.php';

require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';

describe('native command validation', function (): void {
	beforeEach(function (): void {
		global $database_sessions, $database_hostname, $database_port, $database_default;

		$this->key                     = "$database_hostname:$database_port:$database_default";
		$this->previous                = $database_sessions[$this->key] ?? null;
		$this->db                      = new FakeMySQLPDO();
		$database_sessions[$this->key] = $this->db;
		$this->tester                  = native_console_tester(dirname(__DIR__, 3));
	});

	afterEach(function (): void {
		global $database_sessions;

		if ($this->previous === null) {
			unset($database_sessions[$this->key]);
		} else {
			$database_sessions[$this->key] = $this->previous;
		}
	});

	it('explains invalid input before changing data', function (array $args, string $reason): void {
		if ($args[0] === 'tree:add') {
			$this->db->exec('CREATE TABLE host (id INTEGER, hostname TEXT, description TEXT, host_template_id INTEGER)');
			$this->db->exec('CREATE TABLE sites (id INTEGER)');
		}

		$run = $this->tester->run($args);

		expect($run->status)->toBe(1)
			->and($run->errors)->toContain($reason)
			->and($run->output)->toBe('');
	})->with([
		'group type'                       => [['group:add'], "--type='add_group'"],
		'group name'                       => [['group:add', '--type=add_group', '--name=  '], 'supply a name'],
		'group description'                => [['group:add', '--type=add_group', '--name=test'], 'supply a description'],
		'no user item'                     => [['permissions:add'], '--item-type missing'],
		'no group item'                    => [['group:permissions:add'], '--item-type missing'],
		'unknown permission type'          => [['permissions:add', '--item-type=bad'], 'Invalid Item Type'],
		'missing permission target'        => [['permissions:add', '--item-type=tree'], '--item-id missing'],
		'no host for graph list'           => [['group:permissions:add', '--list-graphs'], 'Try --list-hosts'],
		'no device'                        => [['device:change', '--description=edge'], '--id is mandatory'],
		'fractional device'                => [['device:change', '--id=1.5'], '--id is mandatory'],
		'empty removal'                    => [['device:remove', '--confirm'], 'Supply an IP'],
		'unsafe removal list'              => [['device:remove', '--id=1,0'], 'positive device IDs'],
		'graph list without host'          => [['tree:add', '--list-graphs'], 'supply a host_id'],
		'unnamed tree'                     => [['tree:add', '--type=tree'], 'supply a name'],
		'tree sort order'                  => [['tree:add', '--type=tree', '--name=Campus', '--sort-method=bad'], 'Invalid sort-method'],
		'unknown node type'                => [['tree:add', '--type=node', '--node-type=bad'], 'Invalid node-type'],
		'node without tree'                => [['tree:add', '--type=node', '--node-type=graph'], 'Invalid tree ID'],
		'unknown tree action'              => [['tree:add', '--type=invalid'], 'Unknown type'],
		'tree id'                          => [['tree:add', '--tree-id=-1'], 'non-negative integers'],
		'list tree nodes'                  => [['tree:add', '--list-nodes'], 'supply a tree_id'],
		'template user'                    => [['user:copy'], 'provide both'],
		'locked state'                     => [['user:copy', 'src', 'dest', '--locked=maybe'], 'Locked'],
		'blank name'                       => [['user:copy', 'src', 'dest', '-f='], "'Full Name' cannot be blank"],
		'blank email'                      => [['user:copy', 'src', 'dest', '-e='], "'Email' cannot be blank"],
		'blank secret'                     => [['user:copy', 'src', 'dest', '-t='], "'Two-Factor Secret' cannot be blank"],
		'change state'                     => [['user:copy', 'src', 'dest', '--require-change=maybe'], 'Require Change'],
	]);

	it('previews selected devices without removing them', function (): void {
		$this->db->exec('CREATE TABLE host (id INTEGER, hostname TEXT, description TEXT)');
		$this->db->exec("INSERT INTO host VALUES (1, 'router', 'A'), (2, 'switch', 'B'), (3, 'server', 'C')");
		$run = $this->tester->run(['device:remove', '--id=1,3']);

		expect($run->status)->toBe(0)
			->and($run->errors)->toContain('--confirm')
			->and($run->output)->toContain('router', 'server')->not->toContain('switch')
			->and($this->db->query('SELECT COUNT(*) FROM host')->fetchColumn())->toBe(3);
	});

	it('refuses a permission grant to a missing object', function (string $type, string $label): void {
		$this->db->exec('CREATE TABLE graph_templates_graph (local_graph_id INTEGER)');
		$this->db->exec('CREATE TABLE graph_tree (id INTEGER)');
		$this->db->exec('CREATE TABLE host (id INTEGER)');
		$this->db->exec('CREATE TABLE graph_templates (id INTEGER)');

		foreach (['permissions:add', 'group:permissions:add'] as $name) {
			$run = $this->tester->run([$name, '--item-type=' . $type, '--item-id=7']);
			expect($run->status)->toBe(1)
				->and($run->errors)->toContain("Invalid $label item id: (7)");
		}
	})->with([['graph', 'Graph'], ['tree', 'Tree'], ['host', 'Host'], ['graph_template', 'Graph Template']]);

	it('does not grant access to a missing user or group', function (): void {
		$this->db->exec('CREATE TABLE user_auth (id INTEGER)');
		$this->db->exec('CREATE TABLE user_auth_group (id INTEGER)');
		$user  = $this->tester->run(['permissions:add', '--user-id=4']);
		$group = $this->tester->run(['group:permissions:add', '--group-id=5']);

		expect($user->status)->toBe(1)
			->and($user->errors)->toContain('Invalid Userid: (4)')
			->and($group->status)->toBe(1)
			->and($group->errors)->toContain('Invalid Groupid: (5)');
	});

});
