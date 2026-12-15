<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace PathAndRedirectHardeningTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function import_xml_data(&$xml_data, $import_as_new, $profile_id, $remove_orphans = false, $replace_svalues = false, $import_hashes = array(), $class = '') {
	return array();
}

function cacti_log(...$arguments) {
}

function __($text) {
	return $text;
}

$functionsSource   = file_get_contents(__DIR__ . '/../../../../lib/functions.php');
$htmlUtilitySource = file_get_contents(__DIR__ . '/../../../../lib/html_utility.php');

test('cacti_header redirects using validated save_url', function () use ($functionsSource) {
	$start = strpos($functionsSource, 'function cacti_header(');
	expect($start)->not->toBeFalse();

	$body = substr($functionsSource, $start, 220);
	expect($body)->toContain('$save_url = validate_redirect_url(');
	expect($body)->toContain("header('Location: ' . \$save_url);");
	expect($body)->not->toContain('$safe_url');
});

test('cacti_header exits after redirect', function () use ($functionsSource) {
	$start = strpos($functionsSource, 'function cacti_header(');
	$body = substr($functionsSource, $start, 260);
	expect($body)->toContain('exit;');
});

test('validate_relative_path_within rejects absolute and drive-prefixed paths', function () use ($functionsSource) {
	$start = strpos($functionsSource, 'function validate_relative_path_within(');
	expect($start)->not->toBeFalse();

	$body = substr($functionsSource, $start, 1600);
	expect($body)->toContain("preg_match('/^[a-zA-Z]:\\//', \$normalized)");
	expect($body)->toContain("\$normalized[0] === '/'");
});

test('validate_relative_path_within rejects symlink path segments', function () use ($functionsSource) {
	$start = strpos($functionsSource, 'function validate_relative_path_within(');
	$body = substr($functionsSource, $start, 1800);
	expect($body)->toContain('is_link($walk)');
});

test('validate_relative_path_within enforces canonical containment checks', function () use ($functionsSource) {
	$start = strpos($functionsSource, 'function validate_relative_path_within(');
	$body = substr($functionsSource, $start, 2200);
	expect($body)->toContain('cacti_path_is_within($resolved, $base_real)');
	expect($body)->toContain('cacti_path_is_within($parent, $base_real)');
});

test('import path policy is anchored to scripts/resource prefixes', function ($name, $destination) {
	$base = sys_get_temp_dir() . '/cacti_import_' . bin2hex(random_bytes(6));

	mkdir($base . '/scripts', 0700, true);
	mkdir($base . '/resource');
	mkdir($base . '/lib/scripts', 0700, true);

	try {
		// Preview one package file after signature verification, without writing it to disk.
		$file   = array('data' => base64_encode('demo'), 'name' => $name);
		$result = \cacti_fixture_source_block(
			dirname(__DIR__, 4) . '/lib/import.php',
			__NAMESPACE__,
			'/(\tforeach \(\$data\[\'files\'\]\[\'file\'\] as \$f\) \{\s*\$fdata = base64_decode.*?^\t\})/ms',
			array(
				'config'          => array('base_path' => $base),
				'data'            => array('files' => array('file' => array($file))),
				'preview'         => true,
				'filestatus'      => array(),
				'profile_id'      => 1,
				'remove_orphans'  => false,
				'replace_svalues' => false,
				'import_hashes'   => array(),
				'class'           => '',
				'debug_data'      => array(),
			)
		);

		$expected = $destination === false ? array() : array(realpath($base) . $destination);
		expect(array_keys($result['filestatus']))->toBe($expected);
	} finally {
		rmdir($base . '/lib/scripts');
		rmdir($base . '/lib');
		rmdir($base . '/resource');
		rmdir($base . '/scripts');
		rmdir($base);
	}
})->with(array(
	'script'                  => array('scripts/ss_demo.php', '/scripts/ss_demo.php'),
	'resource'                => array('resource/demo.xml', '/resource/demo.xml'),
	'other directory'         => array('lib/demo.php', false),
	'scripts below another'   => array('lib/scripts/demo.php', false),
	'name with the prefix'    => array('scripts_old/demo.php', false),
	'parent directory'        => array('scripts/../demo.php', false),
	'backslash parent'        => array('scripts\\..\\demo.php', false),
	'absolute'                => array('/scripts/demo.php', false),
	'drive letter'            => array('C:/scripts/demo.php', false),
	'stream wrapper'          => array('phar://scripts/demo.php', false),
	'NUL byte'                => array("scripts/demo.php\0.xml", false),
));

test('validate_redirect_url normalizes backslashes before validation', function () use ($htmlUtilitySource) {
	$start = strpos($htmlUtilitySource, 'function validate_redirect_url(');
	expect($start)->not->toBeFalse();

	$body = substr($htmlUtilitySource, $start, 1800);
	expect($body)->toContain("\$url = str_replace('\\\\', '/', \$url);");
});

test('validate_redirect_url rejects userinfo and non-http schemes', function () use ($htmlUtilitySource) {
	$start = strpos($htmlUtilitySource, 'function validate_redirect_url(');
	$body = substr($htmlUtilitySource, $start, 2200);

	expect($body)->toContain('if ($ref_user !== null || $ref_pass !== null)');
	expect($body)->toContain("if (\$ref_scheme !== null && !in_array(\$ref_scheme, array('http', 'https'), true))");
});

test('cacti_normalize_windows_path is defined and exported', function () use ($functionsSource) {
	expect($functionsSource)->toContain('function cacti_normalize_windows_path(');
});

test('cacti_path_is_within delegates to normalizer on Windows', function () use ($functionsSource) {
	$start = strpos($functionsSource, 'function cacti_path_is_within(');
	expect($start)->not->toBeFalse();

	$body = substr($functionsSource, $start, 600);
	expect($body)->toContain("DIRECTORY_SEPARATOR === '\\\\'");
	expect($body)->toContain('cacti_normalize_windows_path($resolved)');
	expect($body)->toContain('cacti_normalize_windows_path($base_resolved)');
});

test('normalizer strips long-path prefixes and handles UNC shares', function () use ($functionsSource) {
	$start = strpos($functionsSource, 'function cacti_normalize_windows_path(');
	$body  = substr($functionsSource, $start, 900);

	// \\?\UNC\ is collapsed to \\ before the slash conversion runs
	expect($body)->toContain("strpos(\$lower, '\\\\\\\\?\\\\unc\\\\') === 0");
	expect($body)->toContain("'\\\\\\\\' . substr(\$lower, 8)");

	// bare \\?\ (long-path on a drive letter) is stripped entirely
	expect($body)->toContain("strpos(\$lower, '\\\\\\\\?\\\\') === 0");
	expect($body)->toContain('substr($lower, 4)');

	// slashes normalised, trailing slash trimmed, case-insensitive
	expect($body)->toContain("str_replace('\\\\', '/', \$lower)");
	expect($body)->toContain("rtrim(\$lower, '/')");
	expect($body)->toContain('strtolower((string) $path)');
});

test('normalizer behaviour covers drive, UNC and collision cases', function () {
	require_once dirname(__DIR__, 4) . '/lib/functions.php';

	$within = function ($cand, $base) {
		$cn = cacti_normalize_windows_path($cand);
		$bn = cacti_normalize_windows_path($base);

		return strpos($cn, $bn . '/') === 0 || $cn === $bn;
	};

	expect($within('C:\\cacti\\scripts\\foo.sh', 'c:\\cacti'))->toBeTrue();
	expect($within('\\\\server\\share\\sub\\file.txt', '\\\\server\\share'))->toBeTrue();
	expect($within('\\\\?\\C:\\cacti\\scripts\\x', 'c:\\cacti'))->toBeTrue();
	expect($within('\\\\?\\UNC\\server\\share\\sub', '\\\\server\\share'))->toBeTrue();
	expect($within('C:\\cacti', 'C:\\cacti'))->toBeTrue();
	expect($within('C:\\cacti\\', 'C:\\cacti'))->toBeTrue();

	expect($within('C:\\OTHER\\x', 'C:\\cacti'))->toBeFalse();
	expect($within('C:\\cactix\\x', 'C:\\cacti'))->toBeFalse();
	expect($within('\\\\server\\shareX\\x', '\\\\server\\share'))->toBeFalse();
});

test('validate_relative_path_within rejects dangling symlinks and keeps plain paths', function () {
	if (DIRECTORY_SEPARATOR === '\\') {
		$this->markTestSkipped('Symlink creation is not consistently available on Windows.');
	}

	$base    = sys_get_temp_dir() . '/cacti_containment_' . bin2hex(random_bytes(6));
	$outside = $base . '_outside/pwned.txt';

	mkdir($base . '/nested', 0755, true);
	file_put_contents($base . '/nested/present.txt', 'x');

	try {
		if (!@symlink($outside, $base . '/nested/dangling.php') || !@symlink($outside, $base . '/dangling') || !@symlink(sys_get_temp_dir(), $base . '/link')) {
			$this->markTestSkipped('Symlink creation is not permitted in this environment.');
		}

		expect(validate_relative_path_within('nested/dangling.php', $base))->toBeFalse();
		expect(validate_relative_path_within('dangling/child.php', $base))->toBeFalse();
		expect(validate_relative_path_within('link/anything.txt', $base))->toBeFalse();
		expect(validate_relative_path_within('nested/../nested/present.txt', $base))->toBeFalse();
		expect(validate_relative_path_within('nested/present.txt', $base))->toBe(realpath($base) . '/nested/present.txt');
	} finally {
		foreach (['/nested/present.txt', '/nested/dangling.php', '/dangling', '/link', '/nested', ''] as $leaf) {
			$path = $base . $leaf;

			if (is_link($path) || is_file($path)) {
				unlink($path);
			} elseif (is_dir($path)) {
				rmdir($path);
			}
		}
	}
});
