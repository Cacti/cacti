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
 * the variable and the value's type instead of failing on the array. A field
 * that carries a credential is named, but its value is neither shown nor logged.
 * The json mode asks for the JSON answer instead of the page.
 *
 *   ValidationErrorPage.php array|scalar|secret|json
 */

const CACTI_CLI = false;
const CACTI_WEB = true;

$mode  = $argv[1] ?? '';
$cases = [
	'array'  => ['id', ['1', '2'], 'Value:array'],
	'scalar' => ['id', 'abc', 'Value:abc'],
	'secret' => ['snmp_community', 'hidden-one', 'Value:********'],
	'json'   => ['snmp_community', 'hidden-one', 'Value:********'],
];

if (!isset($cases[$mode])) {
	fwrite(STDERR, 'Usage: ValidationErrorPage.php array|scalar|secret|json' . PHP_EOL);
	exit(2);
}

[$variable, $value, $expected] = $cases[$mode];

$_REQUEST = [$variable => $value, 'settings' => ['smtp_password' => 'hidden-two', 'smtp_host' => 'kept']];
$logged   = [];

function security_log_input_validation_failure(mixed $variable) : string {
	return 'event';
}
function __(string $text) : string {
	return $text;
}
function __esc(string $text, mixed ...$args) : string {
	return html_escape(vsprintf($text, $args));
}
function isrv(string $name) : bool {
	return $name === 'json' && $GLOBALS['mode'] === 'json';
}
function get_client_addr() : string {
	return '127.0.0.1';
}
function cacti_debug_backtrace(string $entry = '', bool $html = false) : void {
	$GLOBALS['logged'][] = $entry;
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
register_shutdown_function(static function () use ($mode, $variable, $expected) : void {
	$page  = ob_get_clean();
	$error = error_get_last();

	if ($mode === 'json') {
		$answer = json_decode($page, true);
		$page   = is_array($answer) && $answer['status'] === '500' ? $answer['responseText'] : 'Not a JSON answer: ' . $page;
	}

	if ($error !== null || !str_contains($page, 'Variable:' . $variable) || !str_contains($page, $expected)) {
		fwrite(STDERR, 'Validation page was not rendered: ' . var_export($error, true) . PHP_EOL . $page . PHP_EOL);
		exit(1);
	}

	$log = implode(PHP_EOL, $GLOBALS['logged']);

	if (str_contains($page . $log, 'hidden-') || !str_contains($log, '"smtp_host":"kept"')) {
		fwrite(STDERR, 'A credential was shown or logged, or the request was not logged' . PHP_EOL);
		exit(1);
	}

	print json_encode(['passed' => 1], JSON_THROW_ON_ERROR) . "\n";
});

die_html_input_error($variable, $value);

throw new RuntimeException('die_html_input_error() returned');
