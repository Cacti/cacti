<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 |                                                                         |
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 |                                                                         |
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 3) . '/lib/PackageVerifyApi.php';

/**
 * Build a signed gzipped Cacti package fixture in memory.
 *
 * @param array<string, array{type: string, data: string}> $files
 */
function buildSignedPackageFixture(array $files, string &$publicKeyPem, bool $corruptPkgSig = false, bool $corruptFileSig = false, int $keyBits = 2048) : string {
	$keyPair = openssl_pkey_new([
		'private_key_bits' => $keyBits,
		'private_key_type' => OPENSSL_KEYTYPE_RSA,
	]);
	$details      = openssl_pkey_get_details($keyPair);
	$publicKeyPem = $details['key'];

	$filesXml = '';

	foreach ($files as $name => $meta) {
		$sig = '';
		openssl_sign($meta['data'], $sig, $keyPair, OPENSSL_ALGO_SHA256);

		if ($corruptFileSig) {
			$sig = 'bad';
		}

		$filesXml .= "<file><name>{$name}</name><type>{$meta['type']}</type>"
			. '<data>' . base64_encode($meta['data']) . '</data>'
			. '<filesignature>' . base64_encode($sig) . '</filesignature></file>';
	}

	$unsigned = '<xml><name>TestPkg</name><author>Cacti</author><version>1.0</version>'
		. '<publickey>' . base64_encode($publicKeyPem) . '</publickey>'
		. '<signature></signature>'
		. "<files>{$filesXml}</files></xml>";

	$pkgSig = '';
	openssl_sign($unsigned, $pkgSig, $keyPair, OPENSSL_ALGO_SHA256);

	if ($corruptPkgSig) {
		$pkgSig = 'invalid';
	}

	$signed = str_replace('<signature></signature>', '<signature>' . base64_encode($pkgSig) . '</signature>', $unsigned);

	return (string) gzencode($signed);
}

test('PackageVerifyApi::inspect validates a signed gzipped package and extracts metadata', function () {
	$pub = '';
	$tpl = '<cacti><hash_000104abc123><name>Test</name></hash_000104abc123></cacti>';
	$pkg = buildSignedPackageFixture([
		'Test.xml'               => ['type' => 'template', 'data' => $tpl],
		'scripts/ss_example.php' => ['type' => 'script', 'data' => "<?php\nprint 'U';\n"],
	], $pub);

	$tmp = tempnam(sys_get_temp_dir(), 'cacti_pkg_');
	file_put_contents($tmp, $pkg);

	try {
		$res = PackageVerifyApi::inspect($tmp, static fn (string $k) : bool => $k === $pub);
		expect($res['valid'])->toBeTrue()
			->and($res['errors'])->toBe([])
			->and($res['name'])->toBe('TestPkg')
			->and($res['author'])->toBe('Cacti')
			->and($res['version'])->toBe('1.0')
			->and($res['public_key_trusted'])->toBeTrue()
			->and($res['package_signature_valid'])->toBeTrue()
			->and($res['template_hashes'])->toBe(['hash_000104abc123'])
			->and($res['files']['scripts/ss_example.php']['signature_valid'])->toBeTrue();
	} finally {
		@unlink($tmp);
	}
});

test('PackageVerifyApi::inspect rejects missing, corrupt, untrusted, and tampered packages', function () {
	$missing = PackageVerifyApi::inspect('/nonexistent/package.xml.gz');
	expect($missing['valid'])->toBeFalse();

	$tmp = tempnam(sys_get_temp_dir(), 'cacti_pkg_');

	try {
		file_put_contents($tmp, '');
		expect(PackageVerifyApi::inspect($tmp)['valid'])->toBeFalse();

		file_put_contents($tmp, "\x1f\x8bnot-valid-gzip");
		expect(PackageVerifyApi::inspect($tmp)['valid'])->toBeFalse();

		file_put_contents($tmp, '<broken><xml>');
		expect(PackageVerifyApi::inspect($tmp)['valid'])->toBeFalse();

		file_put_contents($tmp, '<xml><name>NoKey</name></xml>');
		expect(PackageVerifyApi::inspect($tmp)['valid'])->toBeFalse();

		$pub       = '';
		$pkgBadSig = buildSignedPackageFixture(['Test.xml' => ['type' => 'template', 'data' => '<cacti/>']], $pub, true, false);
		file_put_contents($tmp, $pkgBadSig);
		$res = PackageVerifyApi::inspect($tmp, static fn () : bool => false);
		expect($res['valid'])->toBeFalse()
			->and($res['public_key_trusted'])->toBeFalse()
			->and($res['package_signature_valid'])->toBeFalse();

		$pkgBadFile = buildSignedPackageFixture(['scripts/a.php' => ['type' => 'script', 'data' => 'x']], $pub, false, true);
		file_put_contents($tmp, $pkgBadFile);
		expect(PackageVerifyApi::inspect($tmp, static fn () : bool => true)['valid'])->toBeFalse();

		$pkgBadTpl = buildSignedPackageFixture(['Bad.xml' => ['type' => 'template', 'data' => '<broken']], $pub);
		file_put_contents($tmp, $pkgBadTpl);
		expect(PackageVerifyApi::inspect($tmp, static fn () : bool => true)['valid'])->toBeFalse();
	} finally {
		@unlink($tmp);
	}
});

test('PackageVerifyApi::verifyAgainstTree compares embedded files against repository tree', function () {
	$root = sys_get_temp_dir() . '/cacti_tree_' . bin2hex(random_bytes(4));
	mkdir($root . '/scripts', 0755, true);
	file_put_contents($root . '/scripts/ok.php', "<?php\nprint '1';\n");
	file_put_contents($root . '/scripts/stale.php', "<?php\nprint '2';\n");

	$pub = '';
	$pkg = buildSignedPackageFixture([
		'Test.xml'            => ['type' => 'template', 'data' => '<cacti/>'],
		'scripts/ok.php'      => ['type' => 'script', 'data' => "<?php\nprint '1';\n"],
		'scripts/stale.php'   => ['type' => 'script', 'data' => "<?php\nprint 'old';\n"],
		'scripts/missing.php' => ['type' => 'script', 'data' => "<?php\nprint '3';\n"],
		'../escape.php'       => ['type' => 'script', 'data' => 'bad'],
	], $pub);

	$tmp = tempnam(sys_get_temp_dir(), 'cacti_pkg_');
	file_put_contents($tmp, $pkg);

	try {
		$check = PackageVerifyApi::verifyAgainstTree($tmp, $root, static fn (string $k) : bool => $k === $pub);
		expect($check['ok'])->toBeFalse()
			->and($check['matching'])->toBe(['scripts/ok.php'])
			->and($check['mismatched'])->toContain('scripts/stale.php')
			->and($check['mismatched'])->toContain('../escape.php')
			->and($check['missing'])->toBe(['scripts/missing.php']);

		$badRoot = PackageVerifyApi::verifyAgainstTree($tmp, '/nonexistent/repo_root', static fn () : bool => true);
		expect($badRoot['ok'])->toBeFalse()
			->and($badRoot['missing'])->toBe(['<repo_root>']);
	} finally {
		@unlink($tmp);
		@unlink($root . '/scripts/ok.php');
		@unlink($root . '/scripts/stale.php');
		@rmdir($root . '/scripts');
		@rmdir($root);
	}
});

test('PackageVerifyApi::inspect trusts only the Cacti key unless the caller decides', function () {
	$pub = '';
	$tmp = tempnam(sys_get_temp_dir(), 'cacti_pkg_');

	try {
		file_put_contents($tmp, buildSignedPackageFixture(['Test.xml' => ['type' => 'template', 'data' => '<cacti/>']], $pub));
		$res = PackageVerifyApi::inspect($tmp);
		expect($res['package_signature_valid'])->toBeTrue()
			->and($res['public_key_trusted'])->toBeFalse()
			->and($res['valid'])->toBeFalse();

		file_put_contents($tmp, buildSignedPackageFixture(['Test.xml' => ['type' => 'template', 'data' => '<cacti/>']], $pub, false, false, 1024));
		expect(PackageVerifyApi::inspect($tmp, static fn () : bool => true)['public_key_trusted'])->toBeFalse();
	} finally {
		@unlink($tmp);
	}
});

test('PackageVerifyApi::inspect refuses a package past the import size limit', function () {
	$tmp = tempnam(sys_get_temp_dir(), 'cacti_pkg_');
	$gz  = gzopen($tmp, 'wb9');

	for ($i = 0; $i <= import_package_max_bytes() / 1048576; $i++) {
		gzwrite($gz, str_repeat('A', 1048576));
	}

	gzclose($gz);

	try {
		expect(PackageVerifyApi::inspect($tmp)['errors'])->toBe(['Package is damaged or decompresses past the size limit.']);
	} finally {
		@unlink($tmp);
	}
});
