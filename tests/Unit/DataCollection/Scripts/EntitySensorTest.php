<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit tests for the ENTITY-SENSOR-MIB collector (issue #7355).
 * Runs under the no-DB bootstrap. The collector's SNMP I/O is injected through
 * its $walker seam, so every branch is exercised without a live device.
 */

// The script guards its CLI/script-server dispatch behind $called_by_script_server;
// set it so requiring the file only defines the functions.
$called_by_script_server = true;

if (!defined('SNMP_POLLER')) {
	define('SNMP_POLLER', 'SNMP');
}

if (!function_exists('cacti_count')) {
	function cacti_count(mixed $a): int {
		return is_array($a) ? count($a) : 0;
	}
}
require_once dirname(__DIR__, 4) . '/scripts/ss_entity_sensor.php';

/** A fake walker backed by an OID-keyed fixture. */
function _es_walker(array $fixture): callable {
	return static function (string $oid) use ($fixture): array {
		return $fixture[$oid] ?? [];
	};
}

$OIDS = ss_entity_sensor_oids();

$FIXTURE = [
	$OIDS['type']      => ['1' => '8',  '2' => '10'],  // celsius, rpm
	$OIDS['value']     => ['1' => '235', '2' => '4200'],
	$OIDS['scale']     => ['1' => '9',  '2' => '9'],   // units
	$OIDS['precision'] => ['1' => '1',  '2' => '0'],
	$OIDS['status']    => ['1' => '1',  '2' => '1'],
	$OIDS['descr']     => ['1' => 'Inlet Temp', '2' => 'Fan 1'],
	$OIDS['name']      => ['1' => 'Temp/1', '2' => 'Fan/1'],
];

test('scale: units precision one divides by ten', function () {
	expect(ss_entity_sensor_scale(235, 9, 1))->toBe(23.5);
});

test('scale: milli magnitude applies a thousandths multiplier', function () {
	expect(ss_entity_sensor_scale(5000, 8, 0))->toBe(5.0); // 5000 * 1000^-1 = milli
});

test('scale: out-of-range scale is treated as units and precision zero is a no-op', function () {
	expect(ss_entity_sensor_scale(42, 99, 0))->toBe(42);
	expect(ss_entity_sensor_scale(42, 9, 0))->toBe(42);
});

test('index prints one line per sensor', function () use ($FIXTURE) {
	ob_start();
	ss_entity_sensor('h', 1, '', 'index', '', '', _es_walker($FIXTURE));
	expect(trim(ob_get_clean()))->toBe("1\n2");
});

test('num_indexes counts the sensors', function () use ($FIXTURE) {
	expect(ss_entity_sensor('h', 1, '', 'num_indexes', '', '', _es_walker($FIXTURE)))->toBe(2);
});

test('query value returns scaled index!value pairs', function () use ($FIXTURE) {
	ob_start();
	ss_entity_sensor('h', 1, '', 'query', 'value', '', _es_walker($FIXTURE));
	expect(trim(ob_get_clean()))->toBe("1!23.5\n2!4200");
});

test('query description returns the ENTITY-MIB label', function () use ($FIXTURE) {
	ob_start();
	ss_entity_sensor('h', 1, '', 'query', 'descr', '', _es_walker($FIXTURE));
	expect(trim(ob_get_clean()))->toBe("1!Inlet Temp\n2!Fan 1");
});

test('query index maps each sensor index to itself', function () use ($FIXTURE) {
	ob_start();
	ss_entity_sensor('h', 1, '', 'query', 'index', '', _es_walker($FIXTURE));
	expect(trim(ob_get_clean()))->toBe("1!1\n2!2");
});

test('query of an unknown field yields nothing', function () use ($FIXTURE) {
	ob_start();
	ss_entity_sensor('h', 1, '', 'query', 'bogus', '', _es_walker($FIXTURE));
	expect(ob_get_clean())->toBe('');
});

test('get returns one scaled value for one index', function () use ($FIXTURE) {
	expect(ss_entity_sensor('h', 1, '', 'get', 'value', '1', _es_walker($FIXTURE)))->toBe('23.5');
});

test('get for a missing index returns U', function () use ($FIXTURE) {
	expect(ss_entity_sensor('h', 1, '', 'get', 'value', '9', _es_walker($FIXTURE)))->toBe('U');
});

test('get with a non-numeric raw value returns unknown', function () use ($OIDS) {
	$fx = [$OIDS['value'] => ['1' => 'n/a'], $OIDS['scale'] => ['1' => '9'], $OIDS['precision'] => ['1' => '0'], $OIDS['status'] => ['1' => '1'], $OIDS['type'] => ['1' => '8']];
	expect(ss_entity_sensor('h', 1, '', 'get', 'value', '1', _es_walker($fx)))->toBe('U');
});

test('unavailable and nonoperational sensors return unknown', function () use ($FIXTURE, $OIDS) {
	foreach (['2', '3', 'U'] as $status) {
		$fixture                       = $FIXTURE;
		$fixture[$OIDS['status']]['1'] = $status;
		expect(ss_entity_sensor('h', 1, '', 'get', 'value', '1', _es_walker($fixture)))->toBe('U');
	}
});

test('a partial view cannot supply assumed sensor scaling', function () use ($FIXTURE, $OIDS) {
	foreach (['scale', 'precision', 'status', 'type'] as $column) {
		$fixture = $FIXTURE;
		unset($fixture[$OIDS[$column]]['1']);
		expect(ss_entity_sensor('h', 1, '', 'get', 'value', '1', _es_walker($fixture)))->toBe('U');
	}
});

test('valid zero and signed sensor readings retain their meaning', function () use ($FIXTURE, $OIDS) {
	foreach (['0' => '0', '-125' => '-12.5'] as $raw => $expected) {
		$fixture                      = $FIXTURE;
		$fixture[$OIDS['value']]['1'] = (string) $raw;
		expect(ss_entity_sensor('h', 1, '', 'get', 'value', '1', _es_walker($fixture)))->toBe($expected);
	}
});

test('foreign and composite OIDs cannot alias a physical sensor', function () use ($OIDS) {
	$rows = [
		['oid' => '.1.3.6.1.2.1.1.3.0', 'value' => '100'],
		['oid' => $OIDS['value'] . '.7.8', 'value' => '200'],
		['oid' => $OIDS['value'] . '.7', 'value' => '0'],
	];
	expect(ss_entity_sensor_flatten($OIDS['value'], $rows))->toBe(['7' => '0']);
});

test('an unknown command returns empty', function () use ($FIXTURE) {
	expect(ss_entity_sensor('h', 1, '', 'reboot', '', '', _es_walker($FIXTURE)))->toBe('');
});

test('flatten keys rows by the trailing OID component and drops empties', function () {
	$rows = [
		['oid' => '.1.3.6.1.2.1.99.1.1.1.4.7', 'value' => '  100  '],
		['oid' => '', 'value' => 'x'],
	];
	expect(ss_entity_sensor_flatten('.1.3.6.1.2.1.99.1.1.1.4', $rows))->toBe(['7' => '100']);
});

test('with no injected walker the default SNMP walker is constructed', function () {
	// An unknown command builds the default walker but never calls it, so this
	// exercises the walker === null branch without live network I/O.
	expect(ss_entity_sensor('127.0.0.1', 1, '2:161:500:0:10:public', 'noop'))->toBe('');
});

test('the SNMP walker factory returns a callable', function () {
	expect(ss_entity_sensor_snmp_walker('127.0.0.1', ['2', '161']))->toBeCallable();
});

test('scaled sensor labels use base units and discovery excludes invalid samples', function () use ($FIXTURE) {
	ob_start();
	ss_entity_sensor('h', 1, '', 'query', 'base_units', '', _es_walker($FIXTURE));
	expect(trim(ob_get_clean()))->toBe("1!Celsius\n2!RPM");
	ob_start();
	ss_entity_sensor('h', 1, '', 'query', 'eligible', '', _es_walker($FIXTURE));
	expect(trim(ob_get_clean()))->toBe("1!1\n2!1");
});

test('an indexed sensor walker rejects a non-positive or non-numeric index without polling', function () use ($OIDS) {
	foreach (['-1', '0', 'x', '1.2'] as $index) {
		$walker = ss_entity_sensor_snmp_walker('fixture', ['2'], $index);
		expect($walker($OIDS['value']))->toBe([]);
	}
});

test('typed sensor outputs cannot mix units when an agent reuses an index', function () use ($FIXTURE, $OIDS) {
	expect(ss_entity_sensor('h', 1, '', 'get', 'value_celsius', '1', _es_walker($FIXTURE)))->toBe('23.5');
	expect(ss_entity_sensor('h', 1, '', 'get', 'value_watts', '1', _es_walker($FIXTURE)))->toBe('U');
	expect(ss_entity_sensor('h', 1, '', 'get', 'value_unknown', '1', _es_walker($FIXTURE)))->toBe('U');
	$fixture                      = $FIXTURE;
	$fixture[$OIDS['type']]['1']  = '6';
	$fixture[$OIDS['value']]['1'] = '0';
	expect(ss_entity_sensor('h', 1, '', 'get', 'value_watts', '1', _es_walker($fixture)))->toBe('0');
	expect(ss_entity_sensor('h', 1, '', 'get', 'value_celsius', '1', _es_walker($fixture)))->toBe('U');
});

test('non-integer sensor payloads do not become numeric samples', function () use ($FIXTURE, $OIDS) {
	foreach ([true, false, [], new stdClass(), '1.5', '1e3'] as $value) {
		$fixture                      = $FIXTURE;
		$fixture[$OIDS['value']]['1'] = $value;
		expect(ss_entity_sensor('h', 1, '', 'get', 'value', '1', _es_walker($fixture)))->toBe('U');
	}
});

test('RFC 3433 sensors still refuse type 14 and have no dBm field', function () use ($FIXTURE, $OIDS) {
	$fixture                      = $FIXTURE;
	$fixture[$OIDS['type']]['1']  = '14';
	$fixture[$OIDS['value']]['1'] = '-523';
	expect(ss_entity_sensor('h', 1, '', 'get', 'value', '1', _es_walker($fixture)))->toBe('U');
	expect(ss_entity_sensor('h', 1, '', 'get', 'value_dbm', '1', _es_walker($fixture)))->toBe('U');
	expect(ss_entity_sensor('h', 1, '', 'get', 'eligible', '1', _es_walker($fixture)))->toBe('0');
});

test('sensor text from a device cannot add or split rows', function () use ($FIXTURE, $OIDS) {
	foreach (['name', 'descr'] as $field) {
		$fixture                       = $FIXTURE;
		$fixture[$OIDS[$field]]        = ['1' => "Inlet\r\n8!forged\x00", '2' => 'Fan 1'];
		ob_start();
		ss_entity_sensor('h', 1, '', 'query', $field, '', _es_walker($fixture));
		expect(ob_get_clean())->toBe("1!Inlet  8 forged\n2!Fan 1\n");
	}
});

test('a truth sensor accepts only true and false in plain units', function () use ($FIXTURE, $OIDS) {
	foreach ([['1', '9', '0', '1'], ['2', '9', '0', '2'], ['0', '9', '0', 'U'], ['3', '9', '0', 'U'], ['1', '10', '0', 'U'], ['1', '9', '1', 'U']] as [$raw, $scale, $precision, $expected]) {
		$fixture = $FIXTURE;

		foreach (['type' => '12', 'value' => $raw, 'scale' => $scale, 'precision' => $precision, 'status' => '1'] as $column => $value) {
			$fixture[$OIDS[$column]]['1'] = $value;
		}
		expect(ss_entity_sensor('h', 1, '', 'get', 'value', '1', _es_walker($fixture)))->toBe($expected);
	}
});

test('a vendor script can add its own sensor type with a field name and unit', function () use ($FIXTURE, $OIDS) {
	$fixture                      = $FIXTURE;
	$fixture[$OIDS['type']]['1']  = '14';
	$fixture[$OIDS['value']]['1'] = '-523';
	$walker                       = _es_walker($fixture);
	$extra                        = [14 => 'dbm|dBm'];
	$value                        = ss_entity_sensor_field($walker, $OIDS, 'value', $extra)['1'];

	expect($value)->not->toBe('U')
		->and(ss_entity_sensor_field($walker, $OIDS, 'value_dbm', $extra)['1'])->toBe($value)
		->and(ss_entity_sensor_field($walker, $OIDS, 'value_celsius', $extra)['1'])->toBe('U')
		->and(ss_entity_sensor_field($walker, $OIDS, 'base_units', $extra)['1'])->toBe('dBm')
		->and(ss_entity_sensor_field($walker, $OIDS, 'base_units')['1'])->toBe('');
});

test('sensors of type other and unknown keep their plain value', function () use ($FIXTURE, $OIDS) {
	// RFC 3433 defines other(1) and unknown(2); neither has a unit of its own
	foreach (['1', '2'] as $type) {
		$fixture                     = $FIXTURE;
		$fixture[$OIDS['type']]['1'] = $type;
		$walker                      = _es_walker($fixture);

		expect(ss_entity_sensor('h', 1, '', 'get', 'value', '1', $walker))->toBe('23.5')
			->and(ss_entity_sensor('h', 1, '', 'get', 'eligible', '1', $walker))->toBe('1')
			->and(ss_entity_sensor('h', 1, '', 'get', 'base_units', '1', $walker))->toBe('')
			->and(ss_entity_sensor('h', 1, '', 'get', 'value_celsius', '1', $walker))->toBe('U');

		$fixture[$OIDS['status']]['1'] = '2';
		expect(ss_entity_sensor('h', 1, '', 'get', 'value', '1', _es_walker($fixture)))->toBe('U');
	}

	$fixture                     = $FIXTURE;
	$fixture[$OIDS['type']]['1'] = '0';
	expect(ss_entity_sensor('h', 1, '', 'get', 'value', '1', _es_walker($fixture)))->toBe('U');
});
