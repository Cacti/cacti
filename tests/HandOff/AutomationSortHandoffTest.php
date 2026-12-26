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

declare(strict_types = 1);

namespace CactiHandOff;

require_once dirname(__DIR__) . '/fixtures/handoff_database.php';

cacti_fixture_source_function(dirname(__DIR__, 2) . '/lib/api_automation.php', 'display_matching_hosts', __NAMESPACE__);

/** @return list<array<string, mixed>> */
function db_fetch_assoc($sql, $log = true, $db_conn = false) : array {
	return query($sql)->fetchAll(\PDO::FETCH_ASSOC);
}

function db_fetch_cell($sql, $col_name = '', $log = true, $db_conn = false) {
	return query($sql)->fetchColumn();
}

it('renders the matching device for the selected page and direction', function (string $direction, string $page, int $expected_page, string $device, string $excluded) {
	request('automation_tree_rules.php', ['rowsd' => '1', 'paged' => $page, 'sort_direction' => $direction]);
	$db = devices();
	$db->exec('CREATE TABLE graph_local (host_id INTEGER)');
	$db->exec('CREATE TABLE data_local (host_id INTEGER)');

	$html = render(fn () => display_matching_hosts(['id' => 1], AUTOMATION_RULE_TYPE_TREE_MATCH, 'automation_tree_rules.php'));

	// SQLite treats a negative offset as zero. Check the request as well as the row.
	expect((int) get_request_var('paged'))->toBe($expected_page)
		->and($html)->toContain($device)->not->toContain($excluded);
})->with([
	'descending'         => ['DESC', '1', 1, 'West', 'East'],
	'unknown direction'  => ['invalid', '1', 1, 'East', 'West'],
	'nonpositive page'   => ['ASC', '0', 1, 'East', 'West'],
	'second page'        => ['ASC', '2', 2, 'West', 'East'],
]);

it('rejects a nonnumeric device page before querying the list', function () {
	request('automation_tree_rules.php', ['paged' => 'second']);

	expect(fn () => display_matching_hosts(['id' => 1], AUTOMATION_RULE_TYPE_TREE_MATCH, 'automation_tree_rules.php'))
		->toThrow(\InvalidArgumentException::class, 'paged');
});

function get_colored_device_status($disabled, $status, $thold_failure_count = -1, $status_event_count = -1) : string {
	return (string) $status;
}
