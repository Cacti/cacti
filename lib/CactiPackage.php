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

require_once __DIR__ . '/import.php';
require_once __DIR__ . '/xml.php';

/**
 * What is in a Cacti Package, and whether an import would accept it.
 *
 * $error is null when the Package is intact and signed with a trusted key, or
 * one of the codes CactiPackage documents. The rest is filled in whenever the
 * Package signature is valid, so an untrusted Package can still be described.
 */
final readonly class CactiPackageInspectResult {
	/**
	 * @param string|null                                                                 $error   A stable error code.
	 * @param string                                                                      $name    The Package name.
	 * @param string                                                                      $author  Its author.
	 * @param string                                                                      $version The Cacti version it was made with.
	 * @param array<string, array{type: string, sha256: string, size: int, signed: bool}> $files   The files in it, by name.
	 */
	public function __construct(
		public ?string $error = null,
		public string $name = '',
		public string $author = '',
		public string $version = '',
		public array $files = []
	) {
	}
}

/**
 * How the scripts and resource files in a Package compare with those on disk.
 */
final readonly class CactiPackageCompareResult {
	/**
	 * @param string|null  $error     The code CactiPackage::inspect() returned; nothing was compared unless it is null or 'untrusted_key'.
	 * @param list<string> $identical Files that are the same.
	 * @param list<string> $different Files with other contents.
	 * @param list<string> $missing   Files that are not installed.
	 * @param list<string> $refused   Names an import would not write to.
	 */
	public function __construct(
		public ?string $error = null,
		public array $identical = [],
		public array $different = [],
		public array $missing = [],
		public array $refused = []
	) {
	}
}

/**
 * Read a Cacti Package (.xml.gz) without importing it.
 *
 * The import's own reader does the work, so a Package is judged by the rules an
 * import applies. Nothing is written to disk or to the database.
 *
 * Error codes:
 *   unreadable          the file is missing, damaged or past the import's size limit
 *   not_a_package       the contents are not a Cacti Package
 *   weak_key            the Package key is below the import's minimum
 *   bad_signature       the Package was changed after it was signed
 *   bad_file_signature  a file in it does not match its signature; see 'signed' in $files
 *   untrusted_key       the Package is intact, but this Cacti does not trust its key
 */
final class CactiPackage {
	/**
	 * Read a Package and check its signatures and key.
	 *
	 * @param string $path The Package file.
	 *
	 * @return CactiPackageInspectResult The result.
	 */
	public static function inspect(string $path) : CactiPackageInspectResult {
		if (!is_file($path) || !is_readable($path) || !import_package_within_size_limit($path)) {
			return new CactiPackageInspectResult('unreadable');
		}

		if (!self::isPackage($path)) {
			return new CactiPackageInspectResult('not_a_package');
		}

		$public_key = '';
		$data       = import_read_package_data($path, $public_key, true);

		if (!is_array($data)) {
			return new CactiPackageInspectResult(import_public_key_meets_minimum($public_key) ? 'bad_signature' : 'weak_key');
		}

		$files = self::files($data, $public_key);

		if (in_array(false, array_column($files, 'signed'), true)) {
			$error = 'bad_file_signature';
		} else {
			$error = import_validate_signature($path) ? null : 'untrusted_key';
		}

		return new CactiPackageInspectResult($error, self::text($data['info'], 'name'), self::text($data['info'], 'author'), self::text($data['info'], 'version'), $files);
	}

	/**
	 * Compare the scripts and resource files in a Package with installed ones.
	 *
	 * @param string $path The Package file.
	 * @param string $base The Cacti directory to compare with.
	 *
	 * @return CactiPackageCompareResult The result.
	 */
	public static function compareWithInstalled(string $path, string $base = CACTI_PATH_BASE) : CactiPackageCompareResult {
		return self::compareInspected(self::inspect($path), $base);
	}

	/**
	 * Compare the files of a Package that inspect() has already read, so a
	 * caller that needs both results reads the Package once.
	 *
	 * @param CactiPackageInspectResult $package What inspect() returned.
	 * @param string                    $base    The Cacti directory to compare with.
	 *
	 * @return CactiPackageCompareResult The result.
	 */
	public static function compareInspected(CactiPackageInspectResult $package, string $base = CACTI_PATH_BASE) : CactiPackageCompareResult {
		if ($package->error !== null && $package->error !== 'untrusted_key') {
			return new CactiPackageCompareResult($package->error);
		}

		$found = ['identical' => [], 'different' => [], 'missing' => [], 'refused' => []];

		foreach ($package->files as $name => $file) {
			$destination = import_package_file_destination($name, $base);

			// The import reads any other file as a template, whatever type it claims.
			if ($destination !== null || $file['type'] !== 'template') {
				$found[self::compareFile($destination ?? false, $file['sha256'])][] = $name;
			}
		}

		return new CactiPackageCompareResult($package->error, ...$found);
	}

	/**
	 * Whether the file holds the parts every Package has. The import's reader
	 * expects them and raises warnings without them.
	 */
	private static function isPackage(string $path) : bool {
		$previous = libxml_use_internal_errors(true);
		$xml      = simplexml_load_string((string) @file_get_contents("compress.zlib://$path"), options: LIBXML_NONET);

		libxml_clear_errors();
		libxml_use_internal_errors($previous);

		if ($xml === false || $xml->getName() !== 'xml' || !isset($xml->info, $xml->files->file, $xml->publickey, $xml->signature)) {
			return false;
		}

		// These fields are text in a Package. xml_to_array() turns nested elements
		// into arrays, which the import reader cannot use as a key or signature.
		foreach ([$xml->publickey, $xml->signature] as $value) {
			if ($value->children()->count() !== 0 || trim((string) $value) === '') {
				return false;
			}
		}

		$public_key = base64_decode(trim((string) $xml->publickey), true);

		if ($public_key === false || openssl_pkey_get_public($public_key) === false) {
			return false;
		}

		foreach ($xml->files->file as $file) {
			foreach (['name', 'data', 'filesignature'] as $field) {
				if (!isset($file->$field) || $file->$field->children()->count() !== 0) {
					return false;
				}
			}

			$name           = trim((string) $file->name);
			$data           = base64_decode(trim((string) $file->data), true);
			$file_signature = base64_decode(trim((string) $file->filesignature), true);

			if ($name === '' || $data === false || $file_signature === false) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<string, mixed> $data       What import_read_package_data() returned.
	 * @param string               $public_key The key the Package is signed with.
	 *
	 * @return array<string, array{type: string, sha256: string, size: int, signed: bool}>
	 */
	private static function files(array $data, string $public_key) : array {
		$files = [];

		// A Package with one file has no list around it.
		$entries = isset($data['files']['file']['data']) ? [$data['files']['file']] : $data['files']['file'];

		foreach ($entries as $entry) {
			$contents  = (string) base64_decode(self::text($entry, 'data'), true);
			$signature = (string) base64_decode(self::text($entry, 'filesignature'), true);
			$name      = self::text($entry, 'name');

			// When a name is repeated the import keeps the last file, after checking them all.
			$files[$name] = [
				'type'   => self::text($entry, 'type'),
				'sha256' => hash('sha256', $contents),
				'size'   => strlen($contents),
				'signed' => openssl_verify($contents, $signature, $public_key, OPENSSL_ALGO_SHA256) === 1 && ($files[$name]['signed'] ?? true),
			];
		}

		return $files;
	}

	/**
	 * @return 'identical'|'different'|'missing'|'refused'
	 */
	private static function compareFile(string|false $file, string $sha256) : string {
		// The import does not write through a symbolic link.
		if ($file === false || is_link($file)) {
			return 'refused';
		}

		if (!is_file($file)) {
			return 'missing';
		}

		return hash_file('sha256', $file) === $sha256 ? 'identical' : 'different';
	}

	/**
	 * Read one value. An empty element arrives as an empty array.
	 *
	 * @param array<string, mixed> $values
	 */
	private static function text(array $values, string $name) : string {
		return is_string($values[$name] ?? null) ? $values[$name] : '';
	}
}
