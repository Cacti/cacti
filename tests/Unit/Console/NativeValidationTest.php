<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

use Cacti\Console\NativeApplication;
use Cacti\Console\Testing\ConsoleTester;

require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';

describe('native command validation', function (): void {
	beforeEach(function (): void {
		global $database_sessions, $database_hostname, $database_port, $database_default;

		$this->key                     = "$database_hostname:$database_port:$database_default";
		$this->previous                = $database_sessions[$this->key] ?? null;
		$this->db                      = new FakeMySQLPDO();
		$database_sessions[$this->key] = $this->db;
		$this->tester                  = new ConsoleTester(NativeApplication::create(dirname(__DIR__, 3)));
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

		if ($args[0] === 'graph:remove' && str_contains($reason, 'Regex')) {
			expect($run->errors)->toStartWith('ERROR: Regex specified');
		}
	})->with([
		'empty host'                       => [['data-query:add'], 'valid host-id'],
		'missing query'                    => [['data-query:add', '--host-id=7'], 'valid data-query-id'],
		'missing reindex strategy'         => [['data-query:add', '--host-id=7', '--data-query-id=4'], 'valid reindex method'],
		'unknown strategy'                 => [['data-query:add', '--host-id=7', '--data-query-id=4', '--reindex-method=invalid'], 'valid reindex method'],
		'strategy outside range'           => [['data-query:add', '--host-id=7', '--data-query-id=4', '--reindex-method=4'], 'valid reindex method'],
		'graph template host'              => [['graph-template:add', '--host-id=bad'], 'valid host-id'],
		'graph template id'                => [['graph-template:add', '--host-id=1'], 'valid graph-template-id'],
		'negative host'                    => [['data-source:add', '--host-id=-1'], 'valid host-id'],
		'hostless data source'             => [['data-source:add', '--host-id=0'], 'valid data-template-id'],
		'group type'                       => [['group:add'], "--type='add_group'"],
		'group name'                       => [['group:add', '--type=add_group', '--name=  '], 'supply a name'],
		'group description'                => [['group:add', '--type=add_group', '--name=test'], 'supply a description'],
		'no user item'                     => [['permissions:add'], '--item-type missing'],
		'no group item'                    => [['group:permissions:add'], '--item-type missing'],
		'unknown permission type'          => [['permissions:add', '--item-type=bad'], 'Invalid Item Type'],
		'missing permission target'        => [['permissions:add', '--item-type=tree'], '--item-id missing'],
		'no host for graph list'           => [['group:permissions:add', '--list-graphs'], 'Try --list-hosts'],
		'no device'                        => [['device:change'], '--id is mandatory'],
		'fractional device'                => [['device:change', '--id=1.5'], '--id is mandatory'],
		'empty removal'                    => [['device:remove'], 'Supply an IP'],
		'unsafe removal list'              => [['device:remove', '--id=1,0'], 'positive device IDs'],
		'invalid graph pattern'            => [['graph:remove', '--graph-regex=^Traffic .*$', '--graph-regex=('], "Regex specified '(', is not a valid Regex"],
		'graph id'                         => [['graph:remove', '--graph-id=1.5'], 'Graph ID 1.5 is invalid'],
		'graph host id'                    => [['graph:remove', '--host-id=-1'], 'Host ID -1 is invalid'],
		'graph template'                   => [['graph:remove', '--graph-template-id=0'], 'Graph Template ID 0 is invalid'],
		'host template'                    => [['graph:remove', '--host-template-id=0'], 'Host Template ID 0 is invalid'],
		'graph list without host'          => [['tree:add', '--list-graphs'], 'supply a host_id'],
		'unnamed tree'                     => [['tree:add', '--type=tree'], 'supply a name'],
		'tree sort order'                  => [['tree:add', '--type=tree', '--name=Campus', '--sort-method=bad'], 'Invalid sort-method'],
		'unknown node type'                => [['tree:add', '--type=node', '--node-type=bad'], 'Invalid node-type'],
		'node without tree'                => [['tree:add', '--type=node', '--node-type=graph'], 'Invalid tree ID'],
		'unknown tree action'              => [['tree:add', '--type=invalid'], 'Unknown type'],
		'no automation target'             => [['automation:apply-rules'], 'specify either ids'],
		'invalid automation target'        => [['automation:apply-rules', '--ids=1 2 bad'], 'Device id bad'],
		'graph action conflict'            => [['graph:remove', '--list', '--force'], 'mutually exclusive'],
		'tree id'                          => [['tree:add', '--tree-id=-1'], 'non-negative integers'],
		'list tree nodes'                  => [['tree:add', '--list-nodes'], 'supply a tree_id'],
		'plugin enabled and disabled'      => [['plugin:manage', '--enable', '--disable'], '--enable and --disable'],
		'plugin installed and uninstalled' => [['plugin:manage', '--install', '--uninstall'], '--install and --uninstall'],
		'plugin install and disable'       => [['plugin:manage', '--install', '--disable'], '--install and --disable'],
		'plugin uninstall and enable'      => [['plugin:manage', '--uninstall', '--enable'], '--uninstall and --enable'],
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

	it('checks both ends of a graph template association and detects duplicates', function (): void {
		$this->db->exec('CREATE TABLE host (id INTEGER, hostname TEXT)');
		$this->db->exec('CREATE TABLE graph_templates (id INTEGER, name TEXT)');
		$this->db->exec('CREATE TABLE host_graph (host_id INTEGER, graph_template_id INTEGER)');
		$args = ['graph-template:add', '--host-id=7', '--graph-template-id=4'];
		expect($this->tester->run($args)->errors)->toContain('Unknown Host Id (7)');
		$this->db->exec("INSERT INTO host VALUES (7, 'router')");
		expect($this->tester->run($args)->errors)->toContain('Unknown Graph Template Id (4)');
		$this->db->exec("INSERT INTO graph_templates VALUES (4, 'traffic')");
		$this->db->exec('INSERT INTO host_graph VALUES (7, 4)');
		$duplicate = $this->tester->run($args);
		expect($duplicate->status)->toBe(1)
			->and($duplicate->errors)->toContain('already associated', 'router', 'traffic')
			->and($this->db->query('SELECT COUNT(*) FROM host_graph')->fetchColumn())->toBe(1);
	});

	it('recognizes an existing query association by strategy', function (string $strategy, int $id): void {
		$this->db->exec('CREATE TABLE host (id INTEGER, hostname TEXT)');
		$this->db->exec('CREATE TABLE snmp_query (id INTEGER, name TEXT)');
		$this->db->exec('CREATE TABLE host_snmp_query (host_id INTEGER, snmp_query_id INTEGER, reindex_method INTEGER)');
		$args = ['data-query:add', '--host-id=7', '--data-query-id=4', '--reindex-method=' . $strategy];
		expect($this->tester->run($args)->errors)->toContain('Unknown Host Id (7)');
		$this->db->exec("INSERT INTO host VALUES (7, 'router')");
		expect($this->tester->run($args)->errors)->toContain('Unknown Data Query Id (4)');
		$this->db->exec("INSERT INTO snmp_query VALUES (4, 'interfaces')");
		$this->db->prepare('INSERT INTO host_snmp_query VALUES (7, 4, ?)')->execute([$id]);
		$duplicate = $this->tester->run($args);
		expect($duplicate->status)->toBe(1)
			->and($duplicate->errors)->toContain('already associated', 'router', 'interfaces')
			->and($this->db->query('SELECT reindex_method FROM host_snmp_query')->fetchColumn())->toBe($id);
	})->with([['NONE', 0], ['uptime', 1], ['index', 2], ['fields', 3], ['0', 0], ['3', 3]]);
});
