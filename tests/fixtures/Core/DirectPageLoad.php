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
 * page, because the notice is a script that needs the page's JavaScript, and so
 * does the Import Packages page for its unwritable temporary directory notice.
 *
 *   php DirectPageLoad.php [pages|pageless|import|import-pageless|import-verify]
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

function __(string $text, mixed ...$args) : string {
	return $args === [] ? $text : vsprintf($text, $args);
}

function htmle(mixed $text) : string {
	return htmlspecialchars((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function header(string $header) : void {
	$GLOBALS['fixture_headers'][] = $header;
}

function is_tmp_writable() : bool {
	return $GLOBALS['fixture_tmp_writable'];
}

function package_import() : void {
	$GLOBALS['fixture_calls'][] = 'import';
}

function get_repo_manifest_file(mixed $repo) : string {
	return json_encode(['manifest' => [['filename' => 'missing.xml.gz', 'name' => '<i>Fixture</i>']]], JSON_THROW_ON_ERROR);
}

function get_repo_file(mixed $repo, string $filename, bool $javascript = false) : mixed {
	return false;
}

// Like get_filter_request_var(): an int comes back, but a missing value is cached as ''.
function gfrv(string $name, mixed $filter = null) : mixed {
	$value                              = $GLOBALS['fixture_request'][$name] ?? '';
	$GLOBALS['fixture_request'][$name]  = $value;

	return $filter === null ? (int) $value : $value;
}

const FILTER_VALIDATE_IS_NUMERIC_LIST = 1;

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

$GLOBALS['fixture_headers'] = [];

// The Import Packages page: the same shape for an unwritable temporary directory.
if (str_starts_with($mode, 'import')) {
	\cacti_fixture_source_function($root . '/package_import.php', 'check_tmp_dir', __NAMESPACE__);
	\cacti_fixture_source_function($root . '/package_import.php', 'package_verify_key', __NAMESPACE__);

	$importGuard = "/^(if \\(in_array\\(grv\\('action'\\), \\['save', 'actions', 'details', 'diff', 'verify', 'accept'\\], true\\) && check_tmp_dir\\(\\) === false\\) \\{\\n\\texit;\\n\\}\\n)/m";
	$importPage  = '/^\\tdefault:\\n(\\t\\ttop_header\\(\\);\\n\\n\\t\\tif \\(check_tmp_dir\\(\\) !== false\\) \\{\\n\\t\\t\\tpackage_import\\(\\);\\n\\t\\t\\}\\n\\n\\t\\tbottom_footer\\(\\);\\n)/m';

	if ($mode === 'import-pageless') {
		$GLOBALS['fixture_tmp_writable'] = false;
		$GLOBALS['fixture_request']      = ['action' => 'verify'];
		ob_start();
		register_shutdown_function(static function () : void {
			check(str_contains((string) ob_get_clean(), 'raiseMessage(packageTmpTitle'), 'The pageless import action printed no notice');
			print json_encode(['passed' => 'import-pageless'], JSON_THROW_ON_ERROR) . "\n";
		});
		\cacti_fixture_source_block($root . '/package_import.php', __NAMESPACE__, $importGuard);

		throw new \RuntimeException('A pageless import action continued without a temporary directory');
	}

	// A repository file that cannot be fetched is reported as JSON, with the manifest's name escaped.
	if ($mode === 'import-verify') {
		$GLOBALS['fixture_request'] = ['package_location' => '3', 'package_ids' => '0'];
		ob_start();
		register_shutdown_function(static function () : void {
			$reply = json_decode((string) ob_get_clean(), true, 4, JSON_THROW_ON_ERROR);

			check($GLOBALS['fixture_headers'] === ['Content-Type: application/json; charset=utf-8'], 'The verify action did not declare JSON');
			check($reply['status'] === 'fileerror', 'The missing repository file was not reported');
			check(str_contains($reply['message'], '&lt;i&gt;Fixture&lt;/i&gt;') && !str_contains($reply['message'], '<i>'), 'The package name reached the message unescaped');
			print json_encode(['passed' => 'import-verify'], JSON_THROW_ON_ERROR) . "\n";
		});
		package_verify_key();

		throw new \RuntimeException('The verify action continued after a missing repository file');
	}

	check($mode === 'import', 'Unknown mode ' . $mode);

	// The notice must not end the request. An exit inside the page would
	// otherwise leave this process with a clean status and nothing checked.
	$GLOBALS['fixture_finished'] = false;
	register_shutdown_function(static function () : void {
		if (!$GLOBALS['fixture_finished']) {
			fwrite(STDERR, "The Import Packages page ended the request before its footer\n");

			exit(1);
		}
	});

	foreach ([true, false] as $writable) {
		$GLOBALS['fixture_tmp_writable'] = $writable;

		foreach (['', 'verify'] as $action) {
			$GLOBALS['fixture_request'] = ['action' => $action];

			if ($action === '' || $writable) {
				\cacti_fixture_source_block($root . '/package_import.php', __NAMESPACE__, $importGuard);
			}
		}

		$GLOBALS['fixture_calls'] = [];
		ob_start();
		\cacti_fixture_source_block($root . '/package_import.php', __NAMESPACE__, $importPage);
		$notice = ob_get_clean();

		check($GLOBALS['fixture_calls'] === ($writable ? ['header', 'import', 'footer'] : ['header', 'footer']), 'The Import Packages page ran ' . json_encode($GLOBALS['fixture_calls']));
		check(str_contains($notice, 'raiseMessage(packageTmpTitle, packageTmpHeader, packageTmpMessage, MESSAGE_LEVEL_MIXED);') !== $writable, 'The temporary directory notice does not follow the directory');
		check($writable || str_contains($notice, "<script type='text/javascript' nonce='fixture-nonce'>"), 'The temporary directory notice carries no nonce');
		check(!str_contains($notice, 'displayMessages') && !str_contains($notice, 'genkey'), 'The temporary directory notice is still the packaging key one');
	}

	$GLOBALS['fixture_finished'] = true;
	print json_encode(['passed' => $mode], JSON_THROW_ON_ERROR) . "\n";

	exit;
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
