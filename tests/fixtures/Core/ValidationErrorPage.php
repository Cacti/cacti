<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\ValidationErrorPage;

use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * Loads the unchanged die_html_input_error() with the real html_escape() and
 * renders the web validation page for one rejected value. A request can carry
 * an array where a scalar is expected (?id[]=1), and the page must still name
 * the variable and the value's type instead of failing on the array.
 *
 *   ValidationErrorPage.php array|scalar
 */

const CACTI_CLI = false;
const CACTI_WEB = true;

$mode  = $argv[1] ?? '';
$cases = [
	'array'  => [['1', '2'], 'Value:array'],
	'scalar' => ['abc', 'Value:abc'],
];

if (!isset($cases[$mode])) {
	fwrite(STDERR, 'Usage: ValidationErrorPage.php array|scalar' . PHP_EOL);
	exit(2);
}

[$value, $expected] = $cases[$mode];

function security_log_input_validation_failure(mixed $variable) : string {
	return 'event';
}
function __esc(string $text, mixed ...$args) : string {
	return html_escape(vsprintf($text, $args));
}
function isrv(string $name) : bool {
	return false;
}
function get_client_addr() : string {
	return '127.0.0.1';
}
function cacti_debug_backtrace(string $entry = '', bool $html = false) : void {
}
function bottom_footer() : void {
}

$root = dirname(__DIR__, 3);
// The page picks its escaper by name ($func = 'htmle'), which resolves in the
// global namespace, so the escaping functions load there.
\cacti_fixture_source_function($root . '/lib/html.php', 'html_escape', '');
\cacti_fixture_source_function($root . '/lib/html.php', 'htmle', '');

foreach (['html_validation_secret_field', 'html_validation_mask_request', 'html_validation_request_summary', 'die_html_input_error'] as $function) {
	\cacti_fixture_source_function($root . '/lib/html_validate.php', $function, __NAMESPACE__);
}

// die_html_input_error() ends the process, so the page is checked on the way out.
ob_start();
register_shutdown_function(static function () use ($expected) : void {
	$page  = ob_get_clean();
	$error = error_get_last();

	if ($error !== null || !str_contains($page, 'Variable:id') || !str_contains($page, $expected)) {
		fwrite(STDERR, 'Validation page was not rendered: ' . var_export($error, true) . PHP_EOL . $page . PHP_EOL);
		exit(1);
	}

	print json_encode(['passed' => 1], JSON_THROW_ON_ERROR) . "\n";
});

die_html_input_error('id', $value);

throw new RuntimeException('die_html_input_error() returned');
