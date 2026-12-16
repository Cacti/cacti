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

/**
 * In-memory inspection and repository-tree verification for Cacti template
 * packages (.xml.gz) without writing temporary files or mutating the database.
 */
class PackageVerifyApi {
	/**
	 * Inspect a signed Cacti package (.xml.gz or raw XML) in memory.
	 *
	 * @param string        $packagePath     Path to the package file.
	 * @param callable|null $trustedKeyCheck Optional callback(string $publicKeyPem): bool
	 *                                       to validate key trust, is_cacti_public_key() when null.
	 *                                       A key below the import's minimum size is never trusted.
	 *
	 * @return array<string, mixed>
	 */
	public static function inspect(string $packagePath, ?callable $trustedKeyCheck = null) : array {
		$result = self::emptyResult();

		if ($packagePath === '' || !is_file($packagePath) || !is_readable($packagePath)) {
			$result['errors'][] = 'Package file is missing or unreadable.';

			return $result;
		}

		// Checked in chunks before anything decompresses the package whole.
		if (!import_package_within_size_limit($packagePath)) {
			$result['errors'][] = 'Package is damaged or decompresses past the size limit.';

			return $result;
		}

		$raw = @file_get_contents($packagePath);

		if ($raw === false || $raw === '') {
			$result['errors'][] = 'Package file is empty or unreadable.';

			return $result;
		}

		$xml = self::decodePayload($raw);

		if ($xml === null) {
			$result['errors'][] = 'Package payload is not valid gzip/XML data.';

			return $result;
		}

		$doc = self::parseDom($xml);

		if ($doc === null || $doc->documentElement === null) {
			$result['errors'][] = 'Package XML could not be parsed.';

			return $result;
		}

		$root                      = $doc->documentElement;
		$result['name']            = self::firstChildText($root, 'name');
		$result['author']          = self::firstChildText($root, 'author');
		$result['version']         = self::firstChildText($root, 'version');
		$publicKeyB64              = self::firstChildText($root, 'publickey');
		$signatureB64              = self::firstChildText($root, 'signature');
		$publicKey                 = $publicKeyB64 !== '' ? base64_decode($publicKeyB64, true) : false;
		$signature                 = $signatureB64 !== '' ? base64_decode($signatureB64, true) : false;

		if ($publicKey === false || $publicKey === '') {
			$result['errors'][] = 'Package public key is missing or invalid base64.';

			return $result;
		}

		$result['public_key_trusted'] = self::isTrustedKey($publicKey, $trustedKeyCheck);

		if (!$result['public_key_trusted']) {
			$result['errors'][] = 'Package public key is not trusted.';
		}

		$unsignedXml = preg_replace('/<signature>[^<]*<\/signature>/', '<signature></signature>', $xml, 1);

		if ($signature !== false && $signature !== '' && is_string($unsignedXml)) {
			$verified                          = @openssl_verify($unsignedXml, $signature, $publicKey, OPENSSL_ALGO_SHA256);
			$result['package_signature_valid'] = ($verified === 1);
		}

		if (!$result['package_signature_valid']) {
			$result['errors'][] = 'Package signature verification failed.';
		}

		self::inspectEmbeddedFiles($root, $publicKey, $result);

		$result['valid'] = ($result['errors'] === []);

		return $result;
	}

	/**
	 * Compare embedded non-template files in a package against a repository tree.
	 *
	 * @param string        $packagePath     Path to the package file.
	 * @param string        $repoRoot        Repository root directory.
	 * @param callable|null $trustedKeyCheck Optional key-trust callback.
	 *
	 * @return array{
	 *     ok: bool,
	 *     inspect: array<string, mixed>,
	 *     matching: list<string>,
	 *     mismatched: list<string>,
	 *     missing: list<string>
	 * }
	 */
	public static function verifyAgainstTree(string $packagePath, string $repoRoot, ?callable $trustedKeyCheck = null) : array {
		$inspected  = self::inspect($packagePath, $trustedKeyCheck);
		$matching   = [];
		$mismatched = [];
		$missing    = [];
		$rootReal   = realpath($repoRoot);

		if ($rootReal === false) {
			return [
				'ok'         => false,
				'inspect'    => $inspected,
				'matching'   => [],
				'mismatched' => [],
				'missing'    => ['<repo_root>'],
			];
		}

		foreach ($inspected['files'] as $relPath => $meta) {
			if ($meta['type'] === 'template') {
				continue;
			}

			if (!self::isSafeRelativePath($relPath)) {
				$mismatched[] = $relPath;

				continue;
			}

			$target = $rootReal . DIRECTORY_SEPARATOR . $relPath;

			if (!is_file($target) || !is_readable($target)) {
				$missing[] = $relPath;

				continue;
			}

			$targetReal = realpath($target);

			if ($targetReal === false || !str_starts_with($targetReal, $rootReal . DIRECTORY_SEPARATOR)) {
				$mismatched[] = $relPath;

				continue;
			}

			$diskHash = hash_file('sha256', $targetReal);

			if ($diskHash === $meta['sha256']) {
				$matching[] = $relPath;
			} else {
				$mismatched[] = $relPath;
			}
		}

		$ok = $inspected['valid'] && $mismatched === [] && $missing === [];

		return [
			'ok'         => $ok,
			'inspect'    => $inspected,
			'matching'   => $matching,
			'mismatched' => $mismatched,
			'missing'    => $missing,
		];
	}

	/**
	 * @return array{
	 *     valid: bool,
	 *     errors: list<string>,
	 *     name: string,
	 *     author: string,
	 *     version: string,
	 *     public_key_trusted: bool,
	 *     package_signature_valid: bool,
	 *     files: array<string, array{type: string, sha256: string, signature_valid: bool, size: int}>,
	 *     template_hashes: list<string>
	 * }
	 */
	private static function emptyResult() : array {
		return [
			'valid'                   => false,
			'errors'                  => [],
			'name'                    => '',
			'author'                  => '',
			'version'                 => '',
			'public_key_trusted'      => false,
			'package_signature_valid' => false,
			'files'                   => [],
			'template_hashes'         => [],
		];
	}

	/**
	 * Decode gzip-compressed or plain XML package bytes.
	 *
	 * @param string $raw Raw file contents.
	 */
	private static function decodePayload(string $raw) : ?string {
		if (str_starts_with($raw, "\x1f\x8b")) {
			$decoded = @gzdecode($raw);

			return is_string($decoded) && $decoded !== '' ? $decoded : null;
		}

		return $raw;
	}

	/**
	 * Parse XML safely with internal error handling and without network entity loading.
	 *
	 * @param string $xml XML payload.
	 */
	private static function parseDom(string $xml) : ?DOMDocument {
		$prev = libxml_use_internal_errors(true);
		libxml_clear_errors();

		$doc = new DOMDocument();
		$ok  = $doc->loadXML($xml, LIBXML_NONET);

		libxml_clear_errors();
		libxml_use_internal_errors($prev);

		return $ok ? $doc : null;
	}

	/**
	 * @param DOMElement $parent Parent element.
	 * @param string     $tag    Direct child tag name.
	 */
	private static function firstChildText(DOMElement $parent, string $tag) : string {
		foreach ($parent->childNodes as $child) {
			if ($child instanceof DOMElement && $child->tagName === $tag) {
				return trim($child->textContent);
			}
		}

		return '';
	}

	/**
	 * @param string        $publicKey       Decoded PEM public key.
	 * @param callable|null $trustedKeyCheck Optional trust callback.
	 */
	private static function isTrustedKey(string $publicKey, ?callable $trustedKeyCheck) : bool {
		if (!import_public_key_meets_minimum($publicKey)) {
			return false;
		}

		return $trustedKeyCheck !== null ? (bool) $trustedKeyCheck($publicKey) : is_cacti_public_key($publicKey);
	}

	/**
	 * @param DOMElement           $root      Package root element.
	 * @param string               $publicKey Decoded PEM public key.
	 * @param array<string, mixed> $result    Result array updated in place.
	 */
	private static function inspectEmbeddedFiles(DOMElement $root, string $publicKey, array &$result) : void {
		$filesNode = null;

		foreach ($root->childNodes as $child) {
			if ($child instanceof DOMElement && $child->tagName === 'files') {
				$filesNode = $child;

				break;
			}
		}

		if ($filesNode === null) {
			$result['errors'][] = 'Package contains no <files> section.';

			return;
		}

		$fileCount = 0;

		foreach ($filesNode->childNodes as $fileNode) {
			if (!$fileNode instanceof DOMElement || $fileNode->tagName !== 'file') {
				continue;
			}

			$fileCount++;
			$name    = self::firstChildText($fileNode, 'name');
			$type    = self::firstChildText($fileNode, 'type');
			$dataB64 = self::firstChildText($fileNode, 'data');
			$sigB64  = self::firstChildText($fileNode, 'filesignature');
			$data    = $dataB64 !== '' ? base64_decode($dataB64, true) : false;
			$sig     = $sigB64 !== '' ? base64_decode($sigB64, true) : false;

			if ($name === '' || $data === false) {
				$result['errors'][] = 'Embedded file entry is missing name or valid data.';

				continue;
			}

			$sigValid = false;

			if ($sig !== false && $sig !== '') {
				$sigValid = (@openssl_verify($data, $sig, $publicKey, OPENSSL_ALGO_SHA256) === 1);
			}

			if (!$sigValid) {
				$result['errors'][] = 'Invalid file signature for: ' . $name;
			}

			$result['files'][$name] = [
				'type'            => $type,
				'sha256'          => hash('sha256', $data),
				'signature_valid' => $sigValid,
				'size'            => strlen($data),
			];

			if ($type === 'template') {
				$tplDoc = self::parseDom($data);

				if ($tplDoc === null || $tplDoc->documentElement === null) {
					$result['errors'][] = 'Embedded template XML is invalid: ' . $name;
				} else {
					foreach ($tplDoc->documentElement->childNodes as $tplChild) {
						if ($tplChild instanceof DOMElement && str_starts_with($tplChild->tagName, 'hash_')) {
							$result['template_hashes'][] = $tplChild->tagName;
						}
					}
				}
			}
		}

		if ($fileCount === 0) {
			$result['errors'][] = 'Package contains no embedded files.';
		}
	}

	/**
	 * @param string $relPath Relative path inside package.
	 */
	private static function isSafeRelativePath(string $relPath) : bool {
		if ($relPath === '' || str_starts_with($relPath, '/') || str_starts_with($relPath, '\\')) {
			return false;
		}

		if (str_contains($relPath, "\0")) {
			return false;
		}

		$parts = explode('/', str_replace('\\', '/', $relPath));

		return !in_array('..', $parts, true) && !in_array('.', $parts, true);
	}
}
