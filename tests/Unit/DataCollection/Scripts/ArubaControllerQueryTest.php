<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);

test('Aruba controller graphs read each band from the radio that serves it', function () {
	$query = simplexml_load_file(dirname(__DIR__, 4) . '/resource/snmp_queries/aruba_controller_wslx_apinfo.xml');
	expect($query)->not->toBeFalse();

	// Controllers number the 5 GHz radio 1 and the 2.4 GHz radio 2 on dual-radio access points.
	$radios = ['A' => ['1', '5GHz'], 'G' => ['2', '2.4GHz']];
	$seen   = 0;

	foreach ($query->fields->children() as $name => $field) {
		if (isset($field->oid_suffix)) {
			[$suffix, $band] = $radios[substr($name, -1)];
			expect((string) $field->oid_suffix)->toBe($suffix, $name)->and((string) $field->name)->toContain($band);
			$seen++;
		}
	}
	expect($seen)->toBe(12);
});
