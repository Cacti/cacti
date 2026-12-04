<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Tests\Fixtures\DirectPageLoad;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

/*
 * Pages opened without the request values they expect.
 *
 * The graph endpoints hand local_graph_id, and graph_xport.php rra_id, to
 * functions typed int, so the request cache must hold an int even when the
 * value is missing. The Packaging page shows its missing-key notice inside the
 * page, because the notice is a script that needs the page's JavaScript.
 *
 *   php DirectPageLoad.php [pages|pageless]
 */

$mode = $argv[1] ?? 'pages';

$root = realpath(dirname(__DIR__, 3));

require_once $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/SourceSlice.php';

final class CactiSecureHeaders {
	public static function getNonceAttribute() : string {
		return "nonce='fixture-nonce'";
	}
}

function check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new \RuntimeException($message);
	}
}

function __(string $text) : string {
	return $text;
}

// Like get_filter_request_var(): an int comes back, but a missing value is cached as ''.
function gfrv(string $name) : int {
	$value                              = $GLOBALS['fixture_request'][$name] ?? '';
	$GLOBALS['fixture_request'][$name]  = $value;

	return (int) $value;
}

function srv(string $name, mixed $value) : void {
	$GLOBALS['fixture_request'][$name] = $value;
}

function grv(string $name) : mixed {
	return $GLOBALS['fixture_request'][$name] ?? '';
}

function top_header() : void {
	$GLOBALS['fixture_calls'][] = 'header';
}

function bottom_footer() : void {
	$GLOBALS['fixture_calls'][] = 'footer';
}

function export() : void {
	$GLOBALS['fixture_calls'][] = 'export';
}

$pki = sys_get_temp_dir() . '/cacti-direct-page-' . bin2hex(random_bytes(8));
mkdir($pki, 0700);
define(__NAMESPACE__ . '\\CACTI_PATH_PKI', $pki);
register_shutdown_function(static function () use ($pki) : void {
	if (is_file($pki . '/package.info')) {
		unlink($pki . '/package.info');
	}
	rmdir($pki);
});

\cacti_fixture_source_function($root . '/lib/package.php', 'check_get_author_info', __NAMESPACE__);

$guard = "/^(if \\(in_array\\(grv\\('action'\\), \\['save', 'get_contents'\\], true\\) && check_get_author_info\\(\\) === false\\) \\{\\n\\texit;\\n\\}\\n)/m";

// A pageless action without a packaging key ends the request, as it did before.
if ($mode === 'pageless') {
	$GLOBALS['fixture_request'] = ['action' => 'save'];
	ob_start();
	register_shutdown_function(static function () : void {
		check(str_contains((string) ob_get_clean(), 'raiseMessage('), 'The pageless action printed no notice');
		print json_encode(['passed' => 'pageless'], JSON_THROW_ON_ERROR) . "\n";
	});
	\cacti_fixture_source_block($root . '/package.php', __NAMESPACE__, $guard);

	throw new \RuntimeException('A pageless action continued without a packaging key');
}

check($mode === 'pages', 'Unknown mode ' . $mode);

// 1. A graph request without an id, or an export without an archive, caches int 0.
$ids = "/^((?:srv\\('(?:local_graph_id|rra_id)', gfrv\\('(?:local_graph_id|rra_id)'\\)\\);\\n)+)/m";

foreach (['graph_image.php' => ['local_graph_id'], 'graph_json.php' => ['local_graph_id'], 'graph_xport.php' => ['local_graph_id', 'rra_id']] as $page => $names) {
	foreach ([[], array_fill_keys($names, ''), array_fill_keys($names, '7')] as $request) {
		$GLOBALS['fixture_request'] = $request;
		\cacti_fixture_source_block($root . '/' . $page, __NAMESPACE__, $ids);

		foreach ($names as $name) {
			check($GLOBALS['fixture_request'][$name] === (int) ($request[$name] ?? 0), $page . ' cached ' . var_export($GLOBALS['fixture_request'][$name], true) . ' for ' . $name . ' from ' . json_encode($request));
		}
	}
}

// 2. Without a packaging key the notice is a nonce-carrying script that raises the message.
ob_start();
$info   = check_get_author_info();
$notice = ob_get_clean();

check($info === false, 'A missing packaging key was not reported');
check(str_contains($notice, "<script type='text/javascript' nonce='fixture-nonce'>"), 'The notice script carries no nonce');
check(str_contains($notice, 'var mixedMessage     = "In order to use this Packaging Tool'), 'The notice text is missing');
check(str_contains($notice, 'raiseMessage(mixedReasonTitle, mixedOnPage, mixedMessage, MESSAGE_LEVEL_MIXED);'), 'The notice is not raised');
check(!str_contains($notice, 'displayMessages'), 'The notice still calls a function that does not exist');

// 3. The Packaging page renders around the notice, and exports only with a key.
$page = '/^\\tdefault:\\n(\\t\\ttop_header\\(\\);\\n\\n\\t\\tif \\(check_get_author_info\\(\\) !== false\\) \\{\\n\\t\\t\\texport\\(\\);\\n\\t\\t\\}\\n\\n\\t\\tbottom_footer\\(\\);\\n)/m';

foreach ([false, true] as $key) {
	if ($key) {
		file_put_contents($pki . '/package.info', "[info]\nauthor = Fixture\n");
	}

	foreach (['', 'save'] as $action) {
		$GLOBALS['fixture_request'] = ['action' => $action];
		$GLOBALS['fixture_calls']   = [];

		if ($action === '' || $key) {
			\cacti_fixture_source_block($root . '/package.php', __NAMESPACE__, $guard);
		}
	}

	$GLOBALS['fixture_calls'] = [];
	ob_start();
	\cacti_fixture_source_block($root . '/package.php', __NAMESPACE__, $page);
	$notice = ob_get_clean();

	check($GLOBALS['fixture_calls'] === ($key ? ['header', 'export', 'footer'] : ['header', 'footer']), 'The Packaging page ran ' . json_encode($GLOBALS['fixture_calls']));
	check(str_contains($notice, 'raiseMessage(') !== $key, 'The Packaging page notice does not follow the key');
}

check(check_get_author_info() === ['author' => 'Fixture'], 'An existing packaging key was not returned');

print json_encode(['passed' => $mode], JSON_THROW_ON_ERROR) . "\n";
