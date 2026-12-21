<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);

$called_by_script_server = true;
require_once dirname(__DIR__,4) . '/scripts/ss_nimble_capacity.php';

function nimble_capacity_fixture(array $overrides = []): callable {
	$rows = array_replace([2=>['7'=>'1001'], 3=>['7'=>'ai'], 10=>['7'=>'1'], 4=>['7'=>'500'], 5=>['7'=>'1'], 6=>['7'=>'0'], 7=>['7'=>'0'], 52=>['7'=>'1024'], 53=>['7'=>'0'], 54=>['7'=>'2048'], 55=>['7'=>'0']],$overrides);

	return static fn (string $oid):array => $rows[(int)substr($oid,strrpos($oid,'.') + 1)] ?? [];
}
function nimble_capacity_index(string $raw = '7',string $id = '1001',string $name = 'ai'):string {
	return $raw . '-' . hash('sha256',$id . "\0" . $name);
}

test('Nimble capacity is stored in bytes although configured and logical sizes arrive in MiB',function () {
	$reader = nimble_capacity_fixture();
	$index  = nimble_capacity_index();
	expect(ss_nimble_capacity(0,'get','configured',$index,$reader))->toBe('4503600151658496');
	expect(ss_nimble_capacity(0,'get','logicalUsed',$index,$reader))->toBe('0');
	expect(ss_nimble_capacity(0,'get','dataUsed',$index,$reader))->toBe('1024');
	expect(ss_nimble_capacity(0,'get','snapshotUsed',$index,$reader))->toBe('2048');
});

test('Nimble capacity combines Unsigned32 words exactly without floating point loss',function () {
	expect(ss_nimble_capacity_words('4294967295','4294967295'))->toBe('18446744073709551615');
	expect(ss_nimble_capacity_words('0','2147483648'))->toBe('9223372036854775808');

	foreach (['', false, null, '-1', '1.5', '4294967296', 'No Such Instance'] as $bad) {
		expect(ss_nimble_capacity_words($bad,'0'))->toBe('U');
		expect(ss_nimble_capacity_words('0',$bad))->toBe('U');
	}
});

test('Nimble partial words offline rows and outages remain unknown',function () {
	foreach ([[5=>[]], [4=>[]], [10=>['7'=>'2']], [10=>[]], [2=>[]], [3=>[]]] as $change) {
		expect(ss_nimble_capacity(0,'get','configured',nimble_capacity_index(),nimble_capacity_fixture($change)))->toBe('U');
	}
	expect(ss_nimble_capacity(0,'get','configured',nimble_capacity_index()))->toBe('U');
});

test('Nimble identity protects index reuse and survives raw index moves',function () {
	expect(ss_nimble_capacity(0,'get','configured',nimble_capacity_index(),nimble_capacity_fixture([2=>['7'=>'1002']])))->toBe('U');
	$reader = nimble_capacity_fixture([2=>['17'=>'1001'], 3=>['17'=>'ai'], 10=>['17'=>'1'], 4=>['17'=>'500'], 5=>['17'=>'1']]);
	expect(ss_nimble_capacity(0,'get','configured',nimble_capacity_index('17'),$reader))->toBe('4503600151658496');
	ob_start();
	ss_nimble_capacity(0,'query','identity','',$reader);
	expect(ob_get_clean())->toBe(nimble_capacity_index('17') . '!' . substr(nimble_capacity_index(),2) . "\n");
});

test('Nimble discovery counts only unique complete identities',function () {
	$reader = nimble_capacity_fixture([2=>['7'=>'1001', '9'=>'1001'], 3=>['7'=>'ai', '9'=>'ai'], 10=>['7'=>'1', '9'=>'1']]);
	expect(ss_nimble_capacity(0,'num_indexes','','',$reader))->toBe(0);
});

test('Nimble indexed capacity batches identity state and two words without a walk',function () {
	$session = new class {
		public array $info     = ['hostname'=>'fixture'];
		public array $requests = [];
		public function get(array $oids):array {
			$this->requests[] = $oids;

			return array_combine($oids,['1001', 'ai', '1', '500', '1']);
		}
	};
	$reader = ss_nimble_capacity_reader([],'7',[4, 5],$session);
	expect(ss_nimble_capacity(0,'get','configured',nimble_capacity_index(),$reader))->toBe('4503600151658496');
	expect($session->requests)->toBe([['.1.3.6.1.4.1.37447.1.2.1.2.7', '.1.3.6.1.4.1.37447.1.2.1.3.7', '.1.3.6.1.4.1.37447.1.2.1.10.7', '.1.3.6.1.4.1.37447.1.2.1.4.7', '.1.3.6.1.4.1.37447.1.2.1.5.7']]);
});

test('Nimble values recorded from an array agree on one unit',function () {
	// NimbleOS reports size and logical usage in MiB, and the data usage words in bytes.
	$reader = nimble_capacity_fixture([4=>['7'=>'122880'], 5=>['7'=>'0'], 6=>['7'=>'100599'], 7=>['7'=>'0'], 52=>['7'=>'874609858'], 53=>['7'=>'13']]);
	$index  = nimble_capacity_index();
	expect(ss_nimble_capacity(0,'get','configured',$index,$reader))->toBe('128849018880');
	expect(ss_nimble_capacity(0,'get','logicalUsed',$index,$reader))->toBe('105485697024');
	expect(ss_nimble_capacity(0,'get','dataUsed',$index,$reader))->toBe('56709184706');
});
