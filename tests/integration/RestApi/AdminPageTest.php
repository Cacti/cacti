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
*/

/*
 * The administrator's API Keys page prints text that people type: the search
 * box value from the request and the fields of every key. These tests use the
 * installed Cacti, because the unit tests replace html_escape() with a stub.
 */

foreach (['ui', 'cards', 'page_docs', 'page_keys', 'page_admin'] as $rest_api_ui_file) {
	require_once CACTI_PATH_BASE . '/api/include/rest/ui/' . $rest_api_ui_file . '.php';
}

const REST_API_HOSTILE_TEXT = '\'"><img src=x data-injected=1>` onfocus=x data-injected=\'1';

/**
 * Parse what a page function prints.
 *
 * @param callable():void $page Page function.
 *
 * @return DOMXPath
 */
function rest_api_rendered(callable $page) : DOMXPath {
	ob_start();

	try {
		$page();
	} finally {
		$html = (string) ob_get_clean();
	}

	$dom = new DOMDocument();
	@$dom->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>');

	return new DOMXPath($dom);
}

describe('API Keys administration page', function () {
	beforeEach(function () : void {
		// the main test run has this folder too, without the REST API's functions
		if (getenv('REST_API_E2E_BASE') === false) {
			$this->markTestSkipped('REST_API_E2E_BASE is not set');
		}
	});

	it('prints the search text only as the value of the search box', function () {
		set_request_var('status', 'all');
		set_request_var('filter', REST_API_HOSTILE_TEXT);

		$page = rest_api_rendered('rest_api_admin_keys');

		expect($page->query('//input[@name="filter"]')->item(0)?->getAttribute('value'))->toBe(REST_API_HOSTILE_TEXT);
		expect($page->query('//*[@data-injected]')->length)->toBe(0);
	});

	it('prints the fields of a key only as text', function () {
		$text = REST_API_HOSTILE_TEXT;
		$page = rest_api_rendered(fn () => rest_api_admin_keys_table([[
			'id'             => 1,
			'user_id'        => 1,
			'username'       => $text,
			'name'           => $text,
			'prefix'         => $text,
			'scopes'         => $text,
			'allowed_cidrs'  => $text,
			'created'        => '2026-01-01 00:00:00',
			'expires'        => null,
			'grace_until'    => null,
			'last_used'      => '2026-01-01 00:00:00',
			'last_ip'        => $text,
			'last_path'      => $text,
			'use_count'      => 1,
			'revoked'        => 'on',
			'revoked_at'     => '2026-01-01 00:00:00',
			'revoked_reason' => $text,
		]]));

		expect($page->query('//td[normalize-space(.)=' . "concat(\"'\", '\"><img src=x data-injected=1>` onfocus=x data-injected=', \"'1\")" . ']')->length)->toBeGreaterThanOrEqual(4);
		expect($page->query('//*[@data-injected]')->length)->toBe(0);
	});
});
