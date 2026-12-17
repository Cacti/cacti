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

/*
 * Issue #9226 (port of #8646): ss_multicpu_avg() answered load:0 when the
 * device or its CPU rows were missing, so the graph recorded a false zero
 * instead of an unknown value.
 */

namespace CactiMulticpuAvgFixture;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

function db_fetch_row_prepared(string $sql, array $params = [], bool $log = true, mixed $db_conn = false, float $timeout = 0) : bool|array {
	return $GLOBALS['multicpu_host'];
}

function read_config_option(string $name, bool $force = false) : mixed {
	return '1';
}

function cacti_snmp_walk(mixed ...$args) : array|false {
	return $GLOBALS['multicpu_walk'];
}

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/scripts/ss_multicpu_avg.php', 'ss_multicpu_avg', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 3) . '/scripts/ss_multicpu_avg.php', 'ss_multicpu_avg_load', __NAMESPACE__);

function multicpu_host() : array {
	return array_fill_keys([
		'hostname', 'snmp_community', 'snmp_version', 'snmp_username',
		'snmp_password', 'snmp_auth_protocol', 'snmp_priv_passphrase',
		'snmp_priv_protocol', 'snmp_context', 'snmp_port', 'snmp_timeout'
	], '1');
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('multicpu_host', 'multicpu_walk');
});

test('a missing device reports an unknown value, not zero (#9226)', function () {
	$GLOBALS['multicpu_host'] = [];
	$GLOBALS['multicpu_walk'] = [];

	expect(ss_multicpu_avg(99))->toBe("load:U\n");
});

test('missing CPU rows report an unknown value, not zero (#9226)', function (array|false $walk) {
	$GLOBALS['multicpu_host'] = multicpu_host();
	$GLOBALS['multicpu_walk'] = $walk;

	expect(ss_multicpu_avg(1))->toBe("load:U\n");
})->with([[[]], [false]]);

test('CPU rows are still averaged, and a real zero stays zero (#9226)', function () {
	$GLOBALS['multicpu_host'] = multicpu_host();
	$GLOBALS['multicpu_walk'] = [['value' => '10'], ['value' => '30']];

	expect(ss_multicpu_avg(1))->toBe("load:20\n");

	$GLOBALS['multicpu_walk'] = [['value' => '0'], ['value' => '0']];

	expect(ss_multicpu_avg(1))->toBe("load:0\n");
});

afterEach(function () : void {
	$this->restoreGlobals();
});
