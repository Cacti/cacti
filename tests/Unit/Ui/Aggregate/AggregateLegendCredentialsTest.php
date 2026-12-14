<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/*
 * An aggregate graph stores its legend after substitution, so the rule that graph
 * and data source titles follow for device credentials applies when it is saved.
 */

test('aggregate legends expand device values but not device credentials', function (string $text, string $expected) {
	$saved = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/AggregateLegendProbe.php', [json_encode([$text])]);

	expect($saved)->toBe([$expected]);
})->with([
	'description'     => ['|host_description| in', 'router in'],
	'community'       => ['|host_description| |host_snmp_community|', 'router '],
	'password'        => ['a|host_snmp_password|b', 'ab'],
	'joined variable' => ['|host_snmp_|host_snmp_community|password|', ''],
	'plain text'      => ['Current:', 'Current:'],
]);
