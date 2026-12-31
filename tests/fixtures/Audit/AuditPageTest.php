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
 * audit.php run unchanged through the requests a browser sends: the list,
 * a search, the event details, the purge, the Syslog test and retry, and
 * the CSV export.  Each request runs in AuditPageProbe.php's own process,
 * because the page declares its functions and can exit.
 */

require_once CACTI_PATH_BASE . '/tests/Helpers/IsolatedProbe.php';

function audit_page_probe(string $scenario): array {
	return cacti_test_isolated_probe(__DIR__ . '/AuditPageProbe.php', [$scenario]);
}

it('lists events with the Syslog health of an administrator, naming the OS account of a CLI run', function () {
	$page = audit_page_probe('list');

	expect($page['events'])->toBe(['audit.log.viewed'])
		->and($page['output'])->toContain('Configuration Error:')
		->toContain('Retry Dead-letter')
		->toContain('<td>cacti</td>')
		->toContain('<td>N/A</td>')
		->toContain("<script src='include/js/audit.js'></script>")
		->toContain("id='purge'");
});

it('records a search and filters on the page and user, without administrator controls', function () {
	$page = audit_page_probe('search');

	expect($page['events'])->toBe(['audit.log.searched'])
		->and($page['output'])->toContain('No Audit Log Events Found')
		->not->toContain("id='purge'")
		->not->toContain('Remote Syslog Delivery')
		->and(implode("\n", $page['sql']))->toContain('WHERE (page LIKE ? OR post LIKE ?) AND page = ? AND user_id = ?');
});

it('shows the details, delivery and recorded data of an event, with secrets redacted', function () {
	$page = audit_page_probe('getdata');

	expect($page['events'])->toBe(['audit.event.viewed'])
		->and($page['output'])->toContain('Remote Syslog Delivery:')
		->toContain('Syslog Error:')
		->toContain('External File Error:')
		->toContain('Record Data:')
		->toContain('Event Details:')
		->toContain('field17')
		->not->toContain('secret');
});

it('shows the command of a CLI run and the account that ran it', function () {
	$page = audit_page_probe('getdata_cli');

	expect($page['output'])->toContain('Script:')
		->toContain('add_device.php --description=x')
		->toContain('<i>cacti</i>');
});

it('reports stored request data that is not JSON instead of failing', function () {
	expect(audit_page_probe('getdata_invalid')['output'])->toContain('The stored request data is not valid JSON');
});

it('answers 404 for an event that does not exist', function () {
	$page = audit_page_probe('getdata_missing');

	expect($page['status'])->toBe(404)
		->and($page['output'])->toBe('Audit event not found.')
		->and($page['events'])->toBe([]);
});

it('purges for an administrator and records the purge', function () {
	$page = audit_page_probe('purge');

	expect($page['events'])->toBe(['audit.log.purged', 'audit.log.viewed'])
		->and(implode("\n", $page['sql']))->toContain('DELETE FROM audit_log');
});

it('refuses a state change sent with GET, or by someone who may not make it', function (string $scenario, int $status) {
	$page = audit_page_probe($scenario);

	expect($page['status'])->toBe($status)
		->and($page['events'])->toBe([])
		->and(implode("\n", $page['sql']))->not->toContain('DELETE FROM audit_log')
		->not->toContain('UPDATE audit_syslog_delivery');
})->with([
	'purge by GET'            => ['purge_get', 405],
	'purge without admin'     => ['purge_denied', 403],
	'syslog test by GET'      => ['syslog_test_get', 405],
	'syslog test without CSRF' => ['syslog_test_denied', 403],
	'syslog retry by GET'     => ['syslog_retry_get', 405],
	'syslog retry without admin' => ['syslog_retry_denied', 403],
]);

it('records a Syslog test and a dead-letter retry', function () {
	expect(audit_page_probe('syslog_test')['events'])->toBe(['audit.syslog.test', 'audit.log.viewed']);

	$retry = audit_page_probe('syslog_retry');

	expect($retry['events'])->toBe(['audit.syslog.dead_letter.retried', 'audit.log.viewed'])
		->and(implode("\n", $retry['sql']))->toContain("UPDATE audit_syslog_delivery SET state = 'pending'");
});

it('exports the filtered events as CSV with formulas neutralised', function () {
	$page = audit_page_probe('export');
	$rows = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), array_filter(explode("\n", $page['export'])));

	expect($page['events'])->toBe(['audit.log.exported'])
		->and($rows[0][0])->toBe('event_uuid')
		->and(end($rows[1]))->toBe("'=cmd")
		->and($rows[2][7])->toBe('cacti')
		->and($rows[2][24])->toBe('add_device.php --description=x');
});

it('records an export that matched nothing and writes no file', function () {
	$page = audit_page_probe('export_empty');

	expect($page['events'])->toBe(['audit.log.exported'])
		->and($page['export'])->toBe('');
});

it('ends an export cut short with a line that says so, and records it as failed', function () {
	$page  = audit_page_probe('export_failed');
	$lines = array_values(array_filter(explode("\n", $page['export'])));

	expect(end($lines))->toBe('"# EXPORT INCOMPLETE: 0 of 2 events were written."')
		->and($page['events'])->toBe(['audit.log.exported'])
		->and($page['outcomes'])->toBe(['failure']);
});

it('keeps the selected page and user, and shows the last Syslog delivery error', function () {
	$page = audit_page_probe('search_selected');

	expect($page['output'])->toContain("<option value='host.php' selected>host.php</option>")
		// The user names come with the filter's query, not from a lookup per user
		->toContain("<option value='3' selected>operator</option>")
		->toContain("<option value='4'></option>")
		->not->toContain('user3')
		->toContain('Last Error:')
		->toContain('refused');
});

it('fills the last row of an odd number of request attributes and shows booleans and nulls as words', function () {
	$page = audit_page_probe('getdata_odd');

	expect($page['output'])->toContain('<td></td><td></td></tr>')
		->toContain('<td>true</td>')
		->toContain('<td>null</td>');
});

it('reports a Syslog test the local socket took', function () {
	$page = audit_page_probe('syslog_test_sent');

	expect($page['events'])->toContain('audit.syslog.test')
		->and($page['outcomes'])->toContain('success');
});

it('records an export it could not write as failed', function () {
	$page = audit_page_probe('export_unwritable');

	expect($page['export'])->toBe('')
		->and($page['events'])->toBe(['audit.log.exported'])
		->and($page['outcomes'])->toBe(['failure']);
});

it('records an export the request ended before it finished, with the events it wrote', function () {
	$page = audit_page_probe('export_cancelled');

	expect($page['events'])->toBe(['audit.log.exported'])
		->and($page['outcomes'])->toBe(['failure'])
		->and($page['reasons'])->toBe(['export_interrupted'])
		->and($page['details'][0]['row_count'])->toBe(300)
		->and($page['details'][0]['written_count'])->toBe(100);
});
