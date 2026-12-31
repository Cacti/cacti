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

require_once dirname(__DIR__) . '/Helpers/CactiTestCase.php';
require_once dirname(__DIR__) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 2) . '/lib/html_utility.php';

// The 1.2.x runner starts in tests/ and may not discover its Pest.php.
if (!in_array(dirname(__DIR__) . '/Pest.php', get_included_files(), true)) {
	pest()->extend(\Cacti\Tests\Helpers\CactiTestCase::class)->in(dirname(__DIR__) . '/HandOff');
}

/**
 * Start a request without a web server or a persistent session. CactiTestCase
 * restores the superglobals and request cache at the end of each case.
 *
 * @param array<string, string> $parameters Request variables for this page.
 */
function request(string $script, array $parameters = []) : void {
	$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/' . $script;
	$_SESSION = $_GET = $_POST = $_REQUEST = $GLOBALS['_CACTI_REQUEST'] = [];

	foreach ($parameters as $key => $value) {
		set_request_var($key, $value);
	}
}

/**
 * Capture a controller's response and unwind the buffer even if it throws.
 *
 * @param callable(): void $render
 */
function render(callable $render) : string {
	ob_start();

	try {
		$render();

		return ob_get_contents();
	} finally {
		ob_end_clean();
	}
}

cacti_fixture_source_function(dirname(__DIR__, 2) . '/lib/html.php', 'html_header_sort_checkbox', __NAMESPACE__);

/** Supply escaped form labels without initializing the translation service. */
function __esc(...$args) : string {
	return html_escape($args[0]);
}
