<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

/*
 * The pollers skip Stream Devices, the Device pages keep their Data
 * Collector, DSStats reads their data sources, and the 1.2.32 upgrade removes
 * input data no data source can use.  The probe runs the checked-in code.
 */
test('Stream Devices are skipped by the pollers and keep their Data Collector', function () {
	expect(cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/StreamDeviceSupport.php'))->toBe(['passed' => 'stream-device-support']);
});