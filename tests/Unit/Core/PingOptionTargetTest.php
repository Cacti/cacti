<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The ICMP check hands the hostname, without any transport or brackets, to
 * the ping binary as its target. A hostname the binary could read as an
 * option never reaches it; an ordinary one still does.
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

test('the ICMP check never hands ping a target it could read as an option', function () {
	$refused = array('-router.example', 'udp:-router.example', 'TCP:-router.example', '[-router.example]', 'udp6:[-router.example]', 'tcp6:[-router.example]:161', 'udp6:[[-router.example]');
	$runs    = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/PingOptionTargetProbe.php', array_merge($refused, array('router.example', 'udp:router-1.example')));

	foreach ($refused as $hostname) {
		expect($runs[$hostname])->toBeNull($hostname);
	}

	expect($runs['router.example'])->not->toBeNull()
		->and($runs['udp:router-1.example'])->not->toBeNull();

	expect(end($runs['router.example']))->toBe('router.example')
		->and(end($runs['udp:router-1.example']))->toBe('router-1.example');
})->skip(PHP_OS_FAMILY === 'Windows', 'the stub binary is a POSIX shell script');
