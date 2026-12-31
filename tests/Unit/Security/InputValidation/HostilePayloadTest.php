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

use Cacti\Tests\Datasets\SecurityPayloads;

require_once dirname(__DIR__, 3) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 4) . '/include/global.php';
require_once dirname(__DIR__, 4) . '/lib/reports.php';

/*
 * Runs one shared set of hostile input through each of core's sanitizers and
 * checks the effect: the database, the shell or the browser gets plain data.
 */

describe('SQL', function () {
	test('db_qstr() gives a literal that reads back unchanged', function (string $payload) {
		$db = new PDO('sqlite::memory:');

		expect($db->query('SELECT ' . db_qstr($payload, $db))->fetchColumn())->toBe($payload);
	})->with(SecurityPayloads::sql());

	test('cacti_validate_sort_column() falls back to the default', function (string $payload) {
		expect(cacti_validate_sort_column($payload, ['id', 'name'], 'name'))->toBe('name');
	})->with(SecurityPayloads::sql());

	// The function strips one level of slashes before it parses the list.
	test('a posted item list is refused as a whole', function (string $payload) {
		expect(sanitize_unserialize_selected_items(addslashes(serialize(['1', $payload]))))->toBeFalse()
			->and(sanitize_unserialize_selected_items(addslashes(serialize(['1', '2']))))->toBe(['1', '2']);
	})->with(SecurityPayloads::sql());

	test('sanitize_search_string() removes quotes and statement separators', function (string $payload) {
		expect(sanitize_search_string($payload))->not->toMatch('/[\'"`;()=]/');
	})->with(SecurityPayloads::sql());
});

describe('HTML', function () {
	test('html_escape() leaves no markup and keeps the text', function (string $payload) {
		expect(html_escape($payload))->toBeEscapedHtml()
			->and(html_entity_decode(html_escape($payload), ENT_QUOTES | ENT_HTML5, 'UTF-8'))->toBe($payload);
	})->with(SecurityPayloads::html());

	test('html_escape_request_var() escapes the request variable', function (string $payload) {
		set_request_var('hostile_payload', $payload);

		expect(html_escape_request_var('hostile_payload'))->toBeEscapedHtml()->toBe(html_escape($payload));
	})->with(SecurityPayloads::html());
});

// Line feeds are removed by design; everything else arrives as typed.
test('cacti_escapeshellarg() passes one literal argument to the shell', function (string $payload) {
	expect(shell_exec('printf "[%s]" ' . cacti_escapeshellarg($payload)))->toBe('[' . str_replace("\n", '', $payload) . ']');
})->with(SecurityPayloads::shell())->skipOnWindows();

test('validate_redirect_url() stays on this server', function (string $url) {
	$_SERVER['SERVER_NAME'] = 'cacti.example';

	expect(validate_redirect_url($url, 'index.php'))->toBe('index.php');
})->with(SecurityPayloads::offSiteUrls());

test('validate_redirect_url() keeps a local page', function () {
	$_SERVER['SERVER_NAME'] = 'cacti.example';

	expect(validate_redirect_url('https://cacti.example/host.php?action=edit&id=1', 'index.php'))->toBe('/host.php?action=edit&id=1');
});
