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

namespace ChangeDeviceCsvRegressionTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$source = file_get_contents(__DIR__ . '/../../../../cli/change_device.php');

foreach (array('device_editable_fields', 'device_has_requested_changes', 'device_override_definitions', 'csv_column_map', 'convert_override_value', 'is_unsigned_integer', 'is_valid_device_id', 'read_csv_row', 'parse_csv_file') as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/cli/change_device.php', $function, __NAMESPACE__);
}

/**
 * The script passes its validators by name, which PHP looks up in the global namespace.
 */
function cacti_csv_validate_device_row($row, $header, $map, $line, &$seen_ids, $id_validator, $value_converter, &$fatal_error, &$warning) {
	return \cacti_csv_validate_device_row($row, $header, $map, $line, $seen_ids, __NAMESPACE__ . '\\' . $id_validator, __NAMESPACE__ . '\\' . $value_converter, $fatal_error, $warning);
}

/**
 * Parse CSV text with the script's own parser.
 *
 * @param string $csv The file contents
 *
 * @return array The device list or false, the number of skipped rows and the printed text
 */
function change_device_parse($csv) {
	$file = tempnam(sys_get_temp_dir(), 'cacti_csv_');
	file_put_contents($file, $csv);

	$failed = 0;

	ob_start();

	try {
		$devices = parse_csv_file($file, $failed);
	} finally {
		$output = ob_get_clean();
		unlink($file);
	}

	return array('devices' => $devices, 'failed' => $failed, 'output' => $output);
}

test('legacy id changes do not require interactive confirmation', function () use ($source) {
	expect($source)->toContain("if (\$file != '' && !\$force)");
	expect($source)->not->toContain('if (!$force) {');
});

test('validation and save failures both determine the final status', function () use ($source) {
	expect($source)->toContain('$validation_failed++');
	expect($source)->toContain('$save_failed++');
	expect($source)->toContain('$failed    = $validation_failed + $save_failed;');
	expect($source)->toContain('exit($failed > 0 ? 1 : 0);');
});

test('numeric CSV and CLI overrides share documented constraints', function () use ($source) {
	expect($source)->toContain("'ping_port'      => array('key' => 'ping_port', 'min' => 1, 'max' => 65534)");
	expect($source)->toContain("'threads'        => array('key' => 'device_threads', 'min' => 1, 'max' => 10)");
	expect($source)->toContain("'max_oids'       => array('key' => 'max_oids', 'min' => 1, 'max' => 60)");
	expect($source)->toContain("'bulk_walk'      => array('key' => 'bulk_walk_size', 'min' => 1, 'max' => 60, 'allow' => array(-1))");
	expect($source)->toContain("\$converted = convert_override_value('max_oids', \$value);");
	expect($source)->toContain("\$converted = convert_override_value('bulk_walk', \$value);");
});

test('bulk walk handling cannot fall through to version output', function () use ($source) {
	$bulkWalk = strpos($source, "case '--bulk_walk':");
	$version  = strpos($source, "case '-V':", $bulkWalk);
	$break    = strpos($source, 'break;', $bulkWalk);

	expect($bulkWalk)->not->toBeFalse();
	expect($version)->not->toBeFalse();
	expect($break)->not->toBeFalse();
	expect($break < $version)->toBeTrue();
});

test('disable values follow the documented semantics', function () use ($source) {
	expect($source)->toContain("case '1':");
	expect($source)->toContain("case 'on':");
	expect($source)->toContain("case '0':");
	expect($source)->toContain("case 'off':");
	expect($source)->toContain('Invalid disable value');
});

test('batch saves isolate API errors and reject stale snapshots', function () use ($source) {
	expect(substr_count($source, 'clear_cli_messages();'))->toBeGreaterThanOrEqual(2);
	expect($source)->not->toContain('clear_messages();');
	expect($source)->toContain('device_editable_state_changed($original, $current)');
	expect($source)->toContain('changed after preview; it was not saved');
});

test('preview and save output do not expose SNMP secrets', function () use ($source) {
	expect($source)->toContain("\$sensitive = array('snmp_community', 'snmp_password', 'snmp_priv_passphrase')");
	expect($source)->toContain('[redacted] -> [redacted]');

	$saveStart = strpos($source, 'function save_device(');
	$apiStart  = strpos($source, '$host_id = api_device_save(', $saveStart);
	$output    = substr($source, $saveStart, $apiStart - $saveStart);

	expect($output)->not->toContain('snmp_community');
	expect($output)->not->toContain('snmp_password');
	expect($output)->not->toContain('snmp_priv_passphrase');
});

test('CSV structure and duplicate device ids are rejected', function ($csv, $message) {
	$result = change_device_parse($csv);

	expect($result['devices'])->toBeFalse()
		->and($result['output'])->toContain($message);
})->with(array(
	'repeated column'     => array("id,location,location\n1,a,b\n", 'CSV column names must be unique'),
	'too few fields'      => array("id,location\n1\n", 'CSV line 2 has 1 field(s); expected 2'),
	'too many fields'     => array("id,location\n1,a,b\n", 'CSV line 2 has 3 field(s); expected 2'),
	'duplicate device id' => array("id,location\n1,a\n2,b\n1,c\n", 'Duplicate device id on line 4: (1)'),
	'invalid device id'   => array("id,location\n1 OR 1,a\n", 'Invalid device id on line 2'),
));

test('a byte order mark before the header is accepted', function () {
	$result = change_device_parse("\xEF\xBB\xBFid,location\n1,rack 4\n");

	expect($result['devices'])->toBe(array(array('1', array('location' => 'rack 4'))))
		->and($result['output'])->toBe('');
});

test('remote pollers switch administrative changes to the main database', function () use ($source) {
	expect($source)->toContain("if (\$config['poller_id'] > 1)");
	expect($source)->toContain('db_switch_remote_to_main();');
});

test('no-op rows are excluded from device saves', function () use ($source) {
	$original = array('location' => 'rack 4', 'hostname' => '192.0.2.1', 'snmp_timeout' => '500');

	expect(device_has_requested_changes($original, array('location' => 'rack 4', 'ip' => '192.0.2.1', 'snmp_timeout' => 500)))->toBeFalse()
		->and(device_has_requested_changes($original, array()))->toBeFalse()
		->and(device_has_requested_changes($original, array('location' => 'rack 5')))->toBeTrue()
		->and(device_has_requested_changes($original, array('ip' => '192.0.2.2')))->toBeTrue();

	/* the row is left out of the list that is saved */
	expect($source)->toMatch('/if \(!device_has_requested_changes\(\$original, \$merged\).*?\$no_change_devices\[\] = \$device_id;\s+continue;.*?\$valid_list\[\] = /s');
	expect($source)->toContain('already has the requested settings; no changes are needed.');
	expect($source)->toContain('No devices require changes.');
});

test('CSV parser uses explicit escape behavior and validates its header', function () {
	$result = change_device_parse("id,location,notes\n1,\"C:\\\",\"say \"\"hi\"\"\"\n");

	expect($result['devices'])->toBe(array(array('1', array('location' => 'C:\\', 'notes' => 'say "hi"'))))
		->and($result['failed'])->toBe(0);

	$result = change_device_parse("location,id\na,1\n");

	expect($result['devices'])->toBeFalse()
		->and($result['output'])->toContain("the first CSV column must be 'id'");

	$result = change_device_parse("id,unknown\n1,a\n");

	expect($result['devices'])->toBeFalse()
		->and($result['output'])->toContain("Unknown CSV column 'unknown'");
});
