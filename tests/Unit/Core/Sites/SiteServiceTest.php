<?php
// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.

use Cacti\Sites\DatabaseSiteRepository;
use Cacti\Sites\SiteRepository;
use Cacti\Sites\SiteService;

require_once dirname(__DIR__, 4) . '/lib/sites.php';
require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';

class SiteTestRepository implements SiteRepository {
	public array $rows        = [1 => ['id' => 1, 'name' => 'Main', 'disabled' => 'on', 'notes' => 'Keep notes']];
	public array $results     = [];
	public array $devices     = [];
	public array $branchRows  = [];
	public bool $deleteResult = true;
	public function __construct(public readonly ArrayObject $events) {
	}
	public function find(mixed $id) : array|bool {
		$this->events[] = ['find', $id];

		return $this->rows[$id] ?? false;
	}
	public function save(array $values) : mixed {
		$this->events[] = ['save', $values];

		return $this->results ? array_shift($this->results) : 10;
	}
	public function setDisabled(mixed $id, bool $disabled) : void {
		$this->events[] = ['disabled', $id, $disabled];
	}
	public function name(mixed $id) : mixed {
		$this->events[] = ['name', $id];

		return $this->rows[$id]['name'] ?? false;
	}
	public function activeDevices(array $ids) : array {
		$this->events[] = ['devices', $ids];

		return $this->devices;
	}
	public function branches(array $ids) : array {
		$this->events[] = ['branches', $ids];

		return $this->branchRows;
	}
	public function delete(array $ids) : bool {
		$this->events[] = ['delete', $ids];

		return $this->deleteResult;
	}
	public function detach(array $ids) : void {
		$this->events[] = ['detach', $ids];
	}
}

beforeEach(function () : void {
	$this->events     = new ArrayObject();
	$this->repository = new SiteTestRepository($this->events);
	$events           = $this->events;
	$this->service    = new SiteService($this->repository, static function () use ($events) : void {
		$events[] = ['changed'];
	}, static function (int $message) use ($events) : void {
		$events[] = ['message', $message];
	}, static function (int $host) use ($events) : void {
		$events[] = ['titles', $host];
	}, static function (int $tree, string $node) use ($events) : void {
		$events[] = ['node', $tree, $node];
	});
	$this->savedGlobals = [];

	foreach (['database_sessions', 'database_hostname', 'database_port', 'database_default', 'config', '_SESSION', 'no_http_headers'] as $key) {
		$this->savedGlobals[$key] = [array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null];
	}
});

afterEach(function () : void {
	foreach ($this->savedGlobals as $key => [$exists, $value]) {
		if ($exists) {
			$GLOBALS[$key] = $value;
		} else {
			unset($GLOBALS[$key]);
		}
	}
});

test('site creation, update, and failure preserve notification and timestamp ordering', function () : void {
	$new = ['id' => 0, 'name' => 'New'];
	expect($this->service->save($new))->toBe(10)
		->and($this->events->getArrayCopy())->toBe([['name', 0], ['save', $new], ['message', 1], ['devices', [10]], ['changed']]);
	$this->events->exchangeArray([]);
	$this->repository->devices = [['id' => '5'], ['id' => 6]];
	$existing                  = ['id' => 1, 'name' => 'Renamed'];
	expect($this->service->save($existing))->toBe(10)
		->and($this->events->getArrayCopy())->toBe([['name', 1], ['save', $existing], ['message', 1], ['devices', [10]], ['titles', 5], ['titles', 6], ['changed']]);
	$this->events->exchangeArray([]);
	$unchanged = ['id' => 1, 'name' => 'Main'];
	expect($this->service->save($unchanged))->toBe(10)
		->and($this->events->getArrayCopy())->toBe([['name', 1], ['save', $unchanged], ['message', 1], ['changed']]);
	$this->events->exchangeArray([]);
	$this->repository->results = [false];
	expect($this->service->save($new))->toBeFalse()
		->and($this->events->getArrayCopy())->toBe([['name', 0], ['save', $new], ['message', 2]]);
});

test('site toggles preserve IDs and touch timestamps once per nonempty operation', function () : void {
	$this->service->enable([]);
	$this->service->disable([]);
	expect($this->events->getArrayCopy())->toBe([]);
	$this->service->disable([1, '2']);
	$this->service->enable([1]);
	expect($this->events->getArrayCopy())->toBe([
		['disabled', 1, true], ['disabled', '2', true], ['changed'], ['disabled', 1, false], ['changed']
	]);
});

test('site duplication copies all fields and preserves missing-template and failure notifications', function () : void {
	$events  = $this->events;
	$missing = static function () use ($events) : void { $events[] = ['missing']; };
	$this->service->duplicate(1, '<site> Copy', $missing);
	expect($events->getArrayCopy())->toBe([
		['find', 1], ['save', ['id' => 0, 'name' => 'Main Copy', 'disabled' => 'on', 'notes' => 'Keep notes']],
		['message', 1], ['changed']
	]);
	$events->exchangeArray([]);
	$this->repository->results = [false];
	$this->service->duplicate([999, 1], 'Fixed name', $missing);
	expect($events->getArrayCopy())->toBe([
		['find', 999], ['missing'], ['find', 1],
		['save', ['id' => 0, 'name' => 'Fixed name', 'disabled' => 'on', 'notes' => 'Keep notes']],
		['message', 2], ['changed']
	]);
	$events->exchangeArray([]);
	$this->service->duplicate([], 'Nothing', $missing);
	expect($events->getArrayCopy())->toBe([['changed']]);
});

test('site deletion removes branches, detaches devices, refreshes titles, and notes one change', function () : void {
	expect($this->service->delete([]))->toBeTrue()
		->and($this->events->getArrayCopy())->toBe([]);
	$this->repository->devices    = [['id' => '11']];
	$this->repository->branchRows = [['id' => 4, 'graph_tree_id' => '2', 'site_id' => 1]];
	expect($this->service->delete([1, 2]))->toBeTrue()
		->and($this->events->getArrayCopy())->toBe([
			['devices', [1, 2]], ['branches', [1, 2]], ['delete', [1, 2]], ['node', 2, 'tbranch:4_tsite:1'],
			['detach', [1, 2]], ['titles', 11], ['changed']
		]);
});

test('a rejected site delete raises the failure message and changes nothing else', function () : void {
	$this->repository->deleteResult = false;
	expect($this->service->delete([1]))->toBeFalse()
		->and($this->events->getArrayCopy())->toBe([['devices', [1]], ['branches', [1]], ['delete', [1]], ['message', 2]]);
});

test('production site storage and factory preserve settings and active-device associations', function () : void {
	$conn = new FakeMySQLPDO();
	$conn->exec("CREATE TABLE sites (id INTEGER PRIMARY KEY, name TEXT, disabled TEXT DEFAULT '', notes TEXT)");
	$conn->exec("CREATE TABLE host (id INTEGER PRIMARY KEY, site_id INTEGER, deleted TEXT DEFAULT '')");
	$conn->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$conn->exec('CREATE TABLE automation_networks (id INTEGER PRIMARY KEY, site_id INTEGER)');
	$conn->exec('CREATE TABLE graph_tree_items (id INTEGER PRIMARY KEY, graph_tree_id INTEGER, site_id INTEGER)');
	$conn->exec("INSERT INTO sites VALUES (1,'Main','','Notes'),(2,'Other','','Other notes')");
	$conn->exec("INSERT INTO host VALUES (11,1,''),(12,1,'on'),(13,2,'')");
	$conn->exec('INSERT INTO automation_networks VALUES (21,1),(22,2)');
	$conn->exec('INSERT INTO graph_tree_items VALUES (31,5,1),(32,5,0),(33,6,2)');
	$GLOBALS['database_hostname']                                  = 'sites_fixture';
	$GLOBALS['database_port']                                      = '0';
	$GLOBALS['database_default']                                   = 'sites_fixture';
	$GLOBALS['database_sessions']['sites_fixture:0:sites_fixture'] = $conn;
	$GLOBALS['no_http_headers']                                    = true;
	$repo                                                          = new DatabaseSiteRepository();
	expect($repo->find(1)['name'])->toBe('Main')->and($repo->find(999))->toBe([]);
	$repo->setDisabled(1, true);
	expect($repo->find(1)['disabled'])->toBe('on');
	$repo->setDisabled(1, false);
	expect($repo->find(1)['disabled'])->toBe('');
	expect(site_service()->save(['id' => 1, 'name' => 'Main', 'disabled' => '', 'notes' => 'Edited']))->not->toBeFalse();
	expect($repo->find(1)['notes'])->toBe('Edited');
	site_service()->disable([1]);
	expect($conn->query('SELECT COUNT(*) FROM settings WHERE name IN (\'time_last_change_site\',\'time_last_change_site_device\')')->fetchColumn())->toBe(2);
	expect($repo->name(1))->toBe('Main')->and($repo->name(999))->toBeFalse();
	expect(array_column($repo->activeDevices([1, 2]), 'id'))->toBe([11, 13])
		->and($repo->activeDevices([]))->toBe([])
		->and($repo->branches([]))->toBe([])
		->and(array_column($repo->branches([1, 2]), 'id'))->toBe([31, 33]);
	expect($repo->delete([1]))->toBeTrue()
		->and($repo->find(1))->toBe([]);
	$repo->detach([1]);
	expect((int) $conn->query('SELECT site_id FROM host WHERE id=11')->fetchColumn())->toBe(0)
		->and((int) $conn->query('SELECT site_id FROM host WHERE id=12')->fetchColumn())->toBe(0)
		->and((int) $conn->query('SELECT site_id FROM host WHERE id=13')->fetchColumn())->toBe(2)
		->and((int) $conn->query('SELECT site_id FROM automation_networks WHERE id=21')->fetchColumn())->toBe(0)
		->and((int) $conn->query('SELECT site_id FROM automation_networks WHERE id=22')->fetchColumn())->toBe(2);

	// Ids are bound, so a crafted value matches nothing instead of widening the WHERE clause.
	expect($repo->delete([]))->toBeTrue();
	$repo->detach([]);
	$repo->delete(['2 OR 1=1']);
	$repo->detach(['2 OR 1=1']);
	expect($repo->find(2)['name'])->toBe('Other')
		->and((int) $conn->query('SELECT site_id FROM host WHERE id=13')->fetchColumn())->toBe(2);
	expect($repo->delete(['2']))->toBeTrue();
	$repo->detach(['2']);
	expect($repo->find(2))->toBe([])
		->and((int) $conn->query('SELECT site_id FROM host WHERE id=13')->fetchColumn())->toBe(0);
});

test('the production service removes site branches and refreshes device titles when a site is deleted', function () : void {
	require_once dirname(__DIR__, 4) . '/lib/api_tree.php';

	$conn = new FakeMySQLPDO();
	$conn->exec("CREATE TABLE sites (id INTEGER PRIMARY KEY, name TEXT, disabled TEXT DEFAULT '', notes TEXT)");
	$conn->exec("CREATE TABLE host (id INTEGER PRIMARY KEY, site_id INTEGER, deleted TEXT DEFAULT '')");
	$conn->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$conn->exec('CREATE TABLE automation_networks (id INTEGER PRIMARY KEY, site_id INTEGER)');
	$conn->exec('CREATE TABLE graph_tree_items (id INTEGER PRIMARY KEY, graph_tree_id INTEGER, parent INTEGER DEFAULT 0, site_id INTEGER, host_id INTEGER DEFAULT 0, local_graph_id INTEGER DEFAULT 0)');
	$conn->exec("INSERT INTO sites VALUES (2,'Other','','')");
	// The device has no data sources or graphs, so the title refresh queries and finds nothing to rebuild.
	$conn->exec('CREATE TABLE data_local (id INTEGER PRIMARY KEY, host_id INTEGER, snmp_query_id INTEGER)');
	$conn->exec('CREATE TABLE graph_local (id INTEGER PRIMARY KEY, host_id INTEGER, snmp_query_id INTEGER)');
	$conn->exec("INSERT INTO host VALUES (13,2,'')");
	$conn->exec('INSERT INTO graph_tree_items (id, graph_tree_id, site_id) VALUES (33,6,2),(34,6,0)');
	$GLOBALS['database_hostname']                                  = 'sites_fixture';
	$GLOBALS['database_port']                                      = '0';
	$GLOBALS['database_default']                                   = 'sites_fixture';
	$GLOBALS['database_sessions']['sites_fixture:0:sites_fixture'] = $conn;
	$GLOBALS['no_http_headers']                                    = true;

	// The signed-in user may edit tree 6, as sites.php requires before it removes a branch.
	$previousUser                 = $_SESSION[SESS_USER_ID] ?? null;
	$_SESSION[SESS_USER_ID]       = 1;
	$_SESSION[SESS_TREE_PERMS][6] = true;

	try {
		$deleted = site_service()->delete([2]);
	} finally {
		unset($_SESSION[SESS_TREE_PERMS][6]);

		if ($previousUser === null) {
			unset($_SESSION[SESS_USER_ID]);
		} else {
			$_SESSION[SESS_USER_ID] = $previousUser;
		}
	}

	expect($deleted)->toBeTrue()
		->and($conn->query('SELECT COUNT(*) FROM sites')->fetchColumn())->toBe(0)
		->and((int) $conn->query('SELECT site_id FROM host WHERE id=13')->fetchColumn())->toBe(0)
		->and(array_map('intval', $conn->query('SELECT id FROM graph_tree_items ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)))->toBe([34]);
});

test('site_service() reuses one stateless service per request', function () : void {
	expect(site_service())->toBeInstanceOf(SiteService::class)
		->and(site_service())->toBe(site_service());
});
