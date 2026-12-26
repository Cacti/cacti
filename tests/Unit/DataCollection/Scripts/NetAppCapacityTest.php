<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);

$called_by_script_server = true;
require_once dirname(__DIR__, 4) . '/scripts/ss_netapp_capacity.php';

function netapp_capacity_fixture(array $overrides = []): callable {
	$rows = array_replace([1 => ['7' => '7'], 2 => ['7' => '/vol/ai'], 34 => ['7' => 'svm-a'], 35 => ['7' => '1'], 36 => ['7' => '1'], 29 => ['7' => '18446744073709551614'], 30 => ['7' => '0'], 31 => ['7' => '1024']], $overrides);

	return static fn (string $oid): array => $rows[(int)substr($oid, strrpos($oid, '.') + 1)] ?? [];
}

function netapp_capacity_index(string $physical = '7', string $svm = 'svm-a', string $name = '/vol/ai'): string {
	return $physical . '-' . hash('sha256', $svm . "\0" . $name);
}

test('NetApp discovery exposes capacity with SVM scoped identity and exact gauge values', function () {
	$reader = netapp_capacity_fixture();
	$index  = netapp_capacity_index();
	ob_start();
	ss_netapp_capacity(0,'index','','',$reader);
	expect(ob_get_clean())->toBe($index . "\n");
	expect(ss_netapp_capacity(0,'num_indexes','','',$reader))->toBe(1);
	expect(ss_netapp_capacity(0,'get','total',$index,$reader))->toBe('18446744073709551614');
	expect(ss_netapp_capacity(0,'get','used',$index,$reader))->toBe('0');
	expect(ss_netapp_capacity(0,'get','free',$index,$reader))->toBe('1024');
});

test('NetApp offline partial inaccessible and missing rows never report fabricated capacity zeros', function () {
	foreach ([[35=>['7'=>'2']], [36=>['7'=>'2']], [35=>[]], [36=>[]], [29=>[]], [29=>['7'=>'-1']], [29=>['7'=>'NaN']]] as $overrides) {
		expect(ss_netapp_capacity(0,'get','total',netapp_capacity_index(),netapp_capacity_fixture($overrides)))->toBe('U');
	}
});

test('NetApp index reuse cannot silently attach old history to a different filesystem', function () {
	$reader = netapp_capacity_fixture([2=>['7'=>'/vol/new']]);
	expect(ss_netapp_capacity(0,'get','total',netapp_capacity_index(),$reader))->toBe('U');
});

test('NetApp reindex retains identity after numeric index changes and distinguishes identical names across SVMs', function () {
	$reader = netapp_capacity_fixture([1=>['9'=>'9'], 2=>['9'=>'/vol/ai'], 34=>['9'=>'svm-a'], 35=>['9'=>'1'], 36=>['9'=>'1'], 29=>['9'=>'1234']]);
	expect(ss_netapp_capacity(0,'get','total',netapp_capacity_index('9'),$reader))->toBe('1234');
	ob_start();
	ss_netapp_capacity(0,'query','identity','',$reader);
	expect(ob_get_clean())->toBe(netapp_capacity_index('9') . '!' . substr(netapp_capacity_index(),2) . "\n");
	expect(netapp_capacity_index('9','svm-b'))->not->toBe(netapp_capacity_index('9'));
});

test('NetApp duplicate identities are excluded and index count agrees with discovery', function () {
	$reader = netapp_capacity_fixture([1=>['7'=>'7', '8'=>'8'], 2=>['7'=>'/vol/ai', '8'=>'/vol/ai'], 34=>['7'=>'svm-a', '8'=>'svm-a'], 35=>['7'=>'1', '8'=>'1'], 36=>['7'=>'1', '8'=>'1']]);
	expect(ss_netapp_capacity(0,'num_indexes','','',$reader))->toBe(0);
	ob_start();
	ss_netapp_capacity(0,'index','','',$reader);
	expect(ob_get_clean())->toBe('');
});

test('NetApp bad indices and fields perform no network reads', function () {
	$calls  = 0;
	$reader = static function (string $oid) use (&$calls): array {
		$calls++;

		return [];
	};

	foreach (['7', '07-' . str_repeat('a',64), '7;bad', '0-' . str_repeat('a',64), '2147483648-' . str_repeat('a',64)] as $index) {
		expect(ss_netapp_capacity(0,'get','total',$index,$reader))->toBe('U');
	}
	expect(ss_netapp_capacity(0,'get','bad',netapp_capacity_index(),$reader))->toBe('U');
	expect($calls)->toBe(0);
});

test('NetApp one indexed sample batches validity identity and capacity without walking', function () {
	$session = new class {
		public array $info     = ['hostname'=>'fixture'];
		public array $requests = [];
		public function get(array $oids): array {
			$this->requests[] = $oids;

			return array_combine($oids,['/vol/ai', 'svm-a', '1', '1', '1024']);
		}
	};
	$reader = ss_netapp_capacity_reader([],'7',31,$session);
	expect(ss_netapp_capacity(0,'get','free',netapp_capacity_index(),$reader))->toBe('1024');
	expect($session->requests)->toBe([['.1.3.6.1.4.1.789.1.5.4.1.2.7', '.1.3.6.1.4.1.789.1.5.4.1.34.7', '.1.3.6.1.4.1.789.1.5.4.1.35.7', '.1.3.6.1.4.1.789.1.5.4.1.36.7', '.1.3.6.1.4.1.789.1.5.4.1.31.7']]);
});

test('NetApp inaccessible SVM identity and timeouts fail closed and metadata cannot inject output', function () {
	expect(ss_netapp_capacity(0,'get','total',netapp_capacity_index(),netapp_capacity_fixture([34=>[]])))->toBe('U');
	expect(ss_netapp_capacity(0,'get','total',netapp_capacity_index()))->toBe('U');
	ob_start();
	ss_netapp_capacity(0,'query','label','',netapp_capacity_fixture([2=>['7'=>"ai!volume\ninjected"]]));
	expect(ob_get_clean())->toBe(netapp_capacity_index('7','svm-a',"ai!volume\ninjected") . "!svm-a / ai volume injected\n");
});
