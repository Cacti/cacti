<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The sortable headers print the caller's sort URL and select-all form
 * action into single-quoted attributes, so both are attribute-escaped.
 */

require_once dirname(__DIR__, 4) . '/lib/html.php';

function sort_header_url_output(callable $render) : string {
	global $_CACTI_REQUEST;
	$saved = [$_SERVER, $_REQUEST, $_CACTI_REQUEST ?? [], $_SESSION ?? []];

	try {
		$_SERVER['SCRIPT_NAME']     = '/headers.php';
		$_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__, 4) . '/headers.php';
		ob_start();
		$render();

		return (string) ob_get_clean();
	} finally {
		[$_SERVER, $_REQUEST, $_CACTI_REQUEST, $_SESSION] = $saved;
	}
}

test('the sortable header escapes the caller sort URL', function () {
	$output = sort_header_url_output(fn () => html_header_sort(['name' => ['display' => 'Name']], 'name', 'ASC', 1, "rules.php?id=1&page=2'x"));

	expect($output)->toContain("sort-page='rules.php?id=1&amp;page=2&apos;x'")
		->and($output)->not->toContain("page=2'x");
});

test('the sortable header still defaults to the escaped current page', function () {
	$output = sort_header_url_output(fn () => html_header_sort(['name' => ['display' => 'Name']], 'name', 'ASC'));

	expect($output)->toContain("sort-page='/headers.php'");
});

test('the select-all headers escape the form action', function (string $function) {
	$output = sort_header_url_output(fn () => $function === 'html_header_sort_checkbox'
		? html_header_sort_checkbox(['name' => ['display' => 'Name']], 'name', 'ASC', true, "list.php?a=1&b='x")
		: html_header_checkbox(['name' => 'Name'], true, "list.php?a=1&b='x"));

	expect($output)->toContain("action='list.php?a=1&amp;b=&apos;x'")
		->and($output)->not->toContain("b='x");
})->with(['html_header_sort_checkbox', 'html_header_checkbox']);
