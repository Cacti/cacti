<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

test('Change Device Settings refuses a 1 to 7 character SNMPv3 pass phrase and writes valid, empty and [None] values', function () {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/Fixtures/Core/BulkSnmpv3Passphrase.php');

	expect($verdict['passed'])->toBe('bulk-snmpv3-passphrase');
});
