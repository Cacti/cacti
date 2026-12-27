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

require_once dirname(__DIR__, 3) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 4) . '/include/global.php';
require_once dirname(__DIR__, 4) . '/lib/CactiPackage.php';

/**
 * Write a Package laid out the way lib/package.php does and signed with a new key.
 *
 * @param array<string, array{0: string, 1: string}> $files  Type and contents by name.
 * @param array<string, string>                      $change Text to replace after signing.
 * @param array<string, string>                      $build  Text to replace before signing.
 *
 * @return array{0: string, 1: string} The path and the public key.
 */
function cacti_package_file(array $files, array $change = [], int $bits = 2048, array $build = []) : array {
	$key = openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
	$pem = openssl_pkey_get_details($key)['key'];
	$xml = "<xml>\n   <info>\n     <name>Sample</name>\n     <author>Someone</author>\n     <version>1.3.0</version>\n   </info>\n   <files>\n";

	foreach ($files as $name => [$type, $contents]) {
		openssl_sign($contents, $signature, $key, OPENSSL_ALGO_SHA256);

		$xml .= "       <file>\n           <name>$name</name>\n           <type>$type</type>\n           <data>" . base64_encode($contents) . "</data>\n"
			. '           <filesignature>' . base64_encode($name === 'scripts/unsigned.php' ? 'x' : $signature) . "</filesignature>\n       </file>\n";
	}

	$xml .= "   </files>\n   <publickeyname>Someone</publickeyname>\n   <publickey>" . base64_encode($pem) . "</publickey>\n";
	$xml  = strtr($xml, $build);

	openssl_sign($xml . "   <signature></signature>\n</xml>", $signature, $key, OPENSSL_ALGO_SHA256);

	$path = test()->dir . '/package.xml.gz';
	file_put_contents($path, gzencode(strtr($xml . '   <signature>' . base64_encode($signature) . "</signature>\n</xml>", $change)));

	return [$path, $pem];
}

function cacti_package_trust(string $pem) : void {
	test()->conn->prepare('INSERT INTO package_public_keys (public_key) VALUES (?)')->execute([$pem]);
}

beforeEach(function () : void {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$this->session = "$database_hostname:$database_port:$database_default";
	$this->prior   = $database_sessions[$this->session] ?? null;
	$this->conn    = new FakeMySQLPDO();
	$this->conn->exec('CREATE TABLE package_public_keys (id INTEGER PRIMARY KEY AUTOINCREMENT, public_key TEXT)');

	$database_sessions[$this->session] = $this->conn;

	$this->dir = sys_get_temp_dir() . '/cacti_package_' . bin2hex(random_bytes(6));
	mkdir($this->dir . '/base/scripts', 0700, true);
});

afterEach(function () : void {
	global $database_sessions;

	if ($this->prior === null) {
		unset($database_sessions[$this->session]);
	} else {
		$database_sessions[$this->session] = $this->prior;
	}

	CactiFilesystem::remove($this->dir);
});

test('every Package shipped with Cacti is intact, trusted and described', function () : void {
	$paths = glob(dirname(__DIR__, 4) . '/install/templates/*.xml.gz');

	expect($paths)->not->toBeEmpty();

	foreach ($paths as $path) {
		$result = CactiPackage::inspect($path);

		expect($result->error)->toBeNull(basename($path))
			->and($result->name)->not->toBe('', basename($path))
			->and($result->author)->not->toBe('', basename($path))
			->and($result->files)->not->toBeEmpty(basename($path));
	}
});

test('an untrusted Package is described, and accepted once its key is trusted', function () : void {
	[$path, $pem] = cacti_package_file(['Sample.xml' => ['template', '<cacti/>'], 'scripts/a.php' => ['script', 'one']]);

	$result = CactiPackage::inspect($path);

	expect($result->error)->toBe('untrusted_key')
		->and([$result->name, $result->author, $result->version])->toBe(['Sample', 'Someone', '1.3.0'])
		->and($result->files['scripts/a.php'])->toBe(['type' => 'script', 'sha256' => hash('sha256', 'one'), 'size' => 3, 'signed' => true]);

	cacti_package_trust($pem);

	expect(CactiPackage::inspect($path)->error)->toBeNull();
});

test('a Package with a single file is read', function () : void {
	[$path] = cacti_package_file(['scripts/a.php' => ['script', 'one']]);

	expect(array_keys(CactiPackage::inspect($path)->files))->toBe(['scripts/a.php']);
});

test('a Package changed after signing is refused', function () : void {
	[$path, $pem] = cacti_package_file(['scripts/a.php' => ['script', 'one']], ['<name>Sample</name>' => '<name>Changed</name>']);
	cacti_package_trust($pem);

	expect(CactiPackage::inspect($path))->toEqual(new CactiPackageInspectResult('bad_signature'));
});

test('a file that does not match its signature is named', function () : void {
	[$path, $pem] = cacti_package_file(['scripts/a.php' => ['script', 'one'], 'scripts/unsigned.php' => ['script', 'two']]);
	cacti_package_trust($pem);

	$result = CactiPackage::inspect($path);

	expect($result->error)->toBe('bad_file_signature')
		->and(array_column($result->files, 'signed'))->toBe([true, false])
		->and(CactiPackage::compareWithInstalled($path, $this->dir . '/base'))->toEqual(new CactiPackageCompareResult('bad_file_signature'))
		->and(CactiPackage::compareInspected(CactiPackage::inspect($path), $this->dir . '/base'))->toEqual(new CactiPackageCompareResult('bad_file_signature'));
});

test('a key below the minimum is refused even when it was accepted before', function () : void {
	[$path, $pem] = cacti_package_file(['scripts/a.php' => ['script', 'one']], [], 1024);
	cacti_package_trust($pem);

	expect(CactiPackage::inspect($path)->error)->toBe('weak_key');
});

test('a file that is not a Package is refused with a reason', function (?string $contents, string $error) : void {
	$path = $this->dir . '/package.xml.gz';

	if ($contents !== null) {
		file_put_contents($path, $contents);
	}

	expect(CactiPackage::inspect($path)->error)->toBe($error);
})->with([
	'missing'        => [null, 'unreadable'],
	'damaged gzip'   => [substr(gzencode('test'), 0, 10) . 'not gzip', 'unreadable'],
	'empty'          => ['', 'not_a_package'],
	'broken XML'     => ['<xml><info>', 'not_a_package'],
	'a template'     => ['<cacti><hash/></cacti>', 'not_a_package'],
	'no key'         => ['<xml><info/><files><file/></files><signature/></xml>', 'not_a_package'],
	'no files'       => ['<xml><info/><files/><publickey/><signature/></xml>', 'not_a_package'],
	'nested key'     => ['<xml><info><name>x</name></info><files><file><name>a</name><data>YQ==</data></file></files><publickey><a>b</a></publickey><signature>YQ==</signature></xml>', 'not_a_package'],
]);

test('a signed Package whose file has no data is refused with a reason', function () : void {
	[$path] = cacti_package_file(['scripts/a.php' => ['script', 'a']], build: ['<data>' => '<other>', '</data>' => '</other>']);

	expect(CactiPackage::inspect($path)->error)->toBe('not_a_package');
});

test('a Package past the import size limit is refused before it is read', function () : void {
	$path = $this->dir . '/package.xml.gz';
	$gz   = gzopen($path, 'wb9');

	for ($i = 0; $i <= import_package_max_bytes() / 1048576; $i++) {
		gzwrite($gz, str_repeat('A', 1048576));
	}

	gzclose($gz);

	expect(CactiPackage::inspect($path)->error)->toBe('unreadable');
});

test('a repeated name does not hide a file with a bad signature', function () : void {
	[$path] = cacti_package_file(['scripts/unsigned.php' => ['script', 'a'], 'scripts/signed.php' => ['script', 'b']]);

	$key    = '';
	$data   = import_read_package_data($path, $key, true);
	$method = new ReflectionMethod(CactiPackage::class, 'files');

	$data['files']['file'][1]['name'] = 'scripts/unsigned.php';

	expect(array_column($method->invoke(null, $data, $key), 'signed'))->toBe([false]);
});

test('the files are compared with the installed ones', function () : void {
	$base = $this->dir . '/base';
	mkdir($base . '/resource');
	file_put_contents($base . '/scripts/same.php', 'same');
	file_put_contents($base . '/scripts/old.php', 'installed');
	file_put_contents($this->dir . '/outside.php', 'outside');
	symlink($this->dir . '/outside.php', $base . '/scripts/link.php');

	[$path] = cacti_package_file([
		'Sample.xml'               => ['template', '<cacti/>'],
		'scripts/same.php'         => ['script', 'same'],
		'scripts/old.php'          => ['script', 'packaged'],
		'scripts/new.php'          => ['script', 'new'],
		'resource/new/new.xml'     => ['resource', 'new'],
		'scripts/link.php'         => ['script', 'outside'],
		'scripts/../../escape.php' => ['script', 'bad'],
		'include/config.php'       => ['script', 'bad'],
		'scripts/claimed.php'      => ['template', 'new'],
		'scripts/./same.php'       => ['script', 'changed'],
	]);

	$result = CactiPackage::compareWithInstalled($path, $base);

	expect($result->error)->toBe('untrusted_key')
		->and($result->identical)->toBe(['scripts/same.php'])
		->and($result->different)->toBe(['scripts/old.php', 'scripts/./same.php'])
		->and($result->missing)->toBe(['scripts/new.php', 'resource/new/new.xml', 'scripts/claimed.php'])
		->and($result->refused)->toBe(['scripts/link.php', 'scripts/../../escape.php', 'include/config.php'])
		->and(CactiPackage::compareInspected(CactiPackage::inspect($path), $base))->toEqual($result);
});

test('the command reports the result and ends with its status', function (string $mode) : void {
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/fixtures/Core/PackageVerifyCommand.php', $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$output  = stream_get_contents($pipes[1]);
	$errors  = stream_get_contents($pipes[2]);

	expect(proc_close($process))->toBe($mode === 'untrusted' ? 1 : 0, $errors)
		->and($output)->toBe("PASS: $mode\n");
})->with(['trusted', 'untrusted', 'hostile', 'flag', 'info-flag', 'help']);
