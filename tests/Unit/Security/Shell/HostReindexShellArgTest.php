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
 * host_reindex() passes the device id to poller_reindex_hosts.php as a
 * quoted shell argument.  The production function is loaded unchanged into a
 * fixture namespace; only the process launch and its collaborators are
 * replaced.
 */

namespace CactiHostReindexShellArgFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$GLOBALS['host_reindex_commands'] = [];
$GLOBALS['host_reindex_id']       = '';

function shell_exec(string $command) : ?string {
	$GLOBALS['host_reindex_commands'][] = $command;

	return '';
}

function gfrv(string $name) : mixed {
	return $GLOBALS['host_reindex_id'];
}

function read_config_option(string $name) : string {
	return '/usr/bin/php';
}

function db_fetch_cell_prepared(string $sql, array $params = []) : int {
	return 0;
}

function raise_message(mixed ...$arguments) : void {
}

if (!function_exists(__NAMESPACE__ . '\\host_reindex')) {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/host.php', 'host_reindex', __NAMESPACE__);
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('host_reindex_commands', 'host_reindex_id');
});

beforeEach(function () {
	$GLOBALS['host_reindex_commands'] = [];
});

test('host_reindex passes the device id as a quoted argument', function () {
	$GLOBALS['host_reindex_id'] = 42;

	host_reindex();

	expect($GLOBALS['host_reindex_commands'])->toHaveCount(1)
		->and($GLOBALS['host_reindex_commands'][0])->toEndWith(" --qid=all --id='42'");
});

test('host_reindex keeps an empty device id as an empty argument', function () {
	$GLOBALS['host_reindex_id'] = '';

	host_reindex();

	expect($GLOBALS['host_reindex_commands'][0])->toEndWith(" --qid=all --id=''");
});

afterEach(function () : void {
	$this->restoreGlobals();
});
