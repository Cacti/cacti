<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\MidwinterUpdateHash;

use RuntimeException;

if (\PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';

/*
 * Runs include/themes/midwinter/update_hash.php unchanged, in this process and
 * with its original line numbers, against a scratch copy of the theme's CSS:
 *
 *   php MidwinterUpdateHash.php cli   rewrites the @import cache-busting hashes
 *   php MidwinterUpdateHash.php web   refuses to run outside the command line
 *
 * The script finds its files from __DIR__, so it is loaded from the scratch
 * directory; the coverage map credits the checked-in file.
 */

$mode   = $argv[1] ?? 'cli';
$script = dirname(__DIR__, 3) . '/include/themes/midwinter/update_hash.php';

function check(bool $condition, string $label) : void {
	if (!$condition) {
		throw new RuntimeException('Failed: ' . $label);
	}
}

// __DIR__ in the script is the resolved path, so resolve the temporary directory too (macOS links /var)
// The script globs its sibling theme directories, so the scratch copy is one theme among several.
$root = realpath(sys_get_temp_dir()) . '/cacti-midwinter-hash-' . bin2hex(random_bytes(6));
$work = $root . '/midwinter';
mkdir($work . '/css/media', 0700, true);
mkdir($root . '/kid/css', 0700, true);
mkdir($root . '/nomain/css', 0700, true);

$files = [
	'css/media/core.css'      => "body { color: #000; }\n",
	'css/media/upper.CSS'     => "@import 'core.css';\n",
	'css/pre.css'             => "p { margin: 0; }\n",
	'billboard.midwinter.css' => ".bb { fill: #fff; }\n",
	'main.css'                => "@import url('css/pre.css?stale');\n"
		. "@import url(\"css/media/core.css\");\n"
		. "@import 'css/media/core.css?stale';\n"
		. "@import \"css/pre.css\";\n"
		. "@import url('css/missing.css?keep');\n"
		. "@import 'css/missing.css';\n",
	// a child theme imports midwinter's main.css and has its own stylesheets
	'../kid/parent'           => "midwinter\n",
	'../kid/css/own.css'      => "@import '../../midwinter/css/pre.css?stale';\n",
	'../kid/main.css'         => "@import '../midwinter/main.css?stale';\n@import 'css/own.css';\n",
	// a directory with a parent file but no main.css is not a child theme
	'../nomain/parent'        => "midwinter\n",
	'../nomain/css/skip.css'  => "@import '../../midwinter/css/pre.css?stale';\n",
];

foreach ($files as $name => $content) {
	file_put_contents($work . '/' . $name, $content);
}

$cleanup = static function () use ($work) : void {
	foreach (['css/media/core.css', 'css/media/upper.CSS', 'css/pre.css', 'billboard.midwinter.css', 'main.css', 'update_hash.php', '../kid/parent', '../kid/css/own.css', '../kid/main.css', '../nomain/parent', '../nomain/css/skip.css'] as $name) {
		if (is_file($work . '/' . $name)) {
			unlink($work . '/' . $name);
		}
	}

	foreach (['css/media', 'css', '', '../kid/css', '../kid', '../nomain/css', '../nomain', '..'] as $directory) {
		if (is_dir($work . '/' . $directory)) {
			rmdir($work . '/' . $directory);
		}
	}
};

// The checked-in script, from the scratch directory. The web probe puts it in
// this namespace so that PHP_SAPI and http_response_code() can be replaced.
$copy   = $work . '/update_hash.php';
$source = file_get_contents($script);

if ($mode === 'web') {
	$source = preg_replace('/^<\?php/', '<?php namespace ' . __NAMESPACE__ . ';', $source, 1);
}
file_put_contents($copy, $source);
$GLOBALS['cacti_fixture_source_map'][$copy] = realpath($script);

if ($mode === 'web') {
	// Unqualified PHP_SAPI and http_response_code() in the script resolve to this namespace first.
	\define(__NAMESPACE__ . '\PHP_SAPI', 'fpm-fcgi');

	function http_response_code(int $code) : void {
		$GLOBALS['status'] = $code;
	}

	$before = file_get_contents($work . '/main.css');

	ob_start();
	register_shutdown_function(static function () use ($work, $before, $cleanup) : void {
		$output = ob_get_clean();

		try {
			check(($GLOBALS['status'] ?? null) === 404, 'a web request is answered with 404');
			check($output === '', 'a web request gets no output');
			check(file_get_contents($work . '/main.css') === $before, 'a web request changes no stylesheet');
		} finally {
			$cleanup();
		}
		print 'passed' . PHP_EOL;
	});

	require $copy;

	throw new RuntimeException('Failed: the script ran outside the command line');
}

register_shutdown_function($cleanup);

ob_start();
require $copy;
$output = ob_get_clean();

$core = md5_file($work . '/css/media/core.css');
$pre  = md5_file($work . '/css/pre.css');
$main = file_get_contents($work . '/main.css');

check(str_contains($main, "@import url('css/pre.css?$pre');\n"), 'a quoted url() import gets the current hash');
check(str_contains($main, "@import url(\"css/media/core.css?$core\");\n"), 'a double-quoted url() import gets a hash');
check(str_contains($main, "@import 'css/media/core.css?$core';\n"), 'a bare single-quoted import gets the current hash');
check(str_contains($main, "@import \"css/pre.css?$pre\";\n"), 'a bare double-quoted import gets a hash');
check(str_contains($main, "@import url('css/missing.css?keep');\n") && str_contains($main, "@import 'css/missing.css';\n"), 'an import of a missing file is left as it is');
check(file_get_contents($work . '/css/media/upper.CSS') === "@import 'core.css?$core';\n", 'a stylesheet with an upper-case extension is updated');
check(str_contains($output, 'file_update(' . $work . '/main.css)') && !str_contains($output, 'billboard'), 'only changed stylesheets are reported');

// A child theme is refreshed in the same run: its import of midwinter's main.css
// carries the hash of the main.css written above, not the stale one.
$midwinter = md5_file($work . '/main.css');
check(file_get_contents($root . '/kid/main.css') === "@import '../midwinter/main.css?$midwinter';\n@import 'css/own.css?" . md5_file($root . '/kid/css/own.css') . "';\n", 'a child theme imports the refreshed midwinter main.css');
check(file_get_contents($root . '/kid/css/own.css') === "@import '../../midwinter/css/pre.css?$pre';\n", 'a child theme stylesheet is refreshed');
check(file_get_contents($root . '/nomain/css/skip.css') === "@import '../../midwinter/css/pre.css?stale';\n", 'a directory without main.css is skipped');
check(!str_contains($output, 'nomain'), 'a skipped directory is not reported');

print 'passed' . PHP_EOL;
