<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// Stands in for the 1.3.0 upgrade the installer loads for a Remote Data Collector
function upgrade_audit_collector_1_3_0(mixed $connection) : bool {
	$GLOBALS['fixture_calls'][] = 'collector:' . $connection;

	return $GLOBALS['fixture_adopted'];
}
