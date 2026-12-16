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

/**
 * Dry-run preview and guarded execution wrapper for Cacti template XML
 * imports without session state or HTML output side effects.
 */
class TemplateImportApi {
	/**
	 * Map of Cacti 2-digit object type codes to human-readable template types.
	 */
	private const TYPE_CODES = [
		'00' => 'graph_template',
		'01' => 'data_template',
		'02' => 'host_template',
		'03' => 'data_input',
		'04' => 'data_query',
		'05' => 'cdef',
		'06' => 'gprint_preset',
		'07' => 'round_robin_archive',
		'08' => 'data_template_item',
		'09' => 'graph_template_input',
		'10' => 'graph_template_item',
		'15' => 'data_source_profile',
		'18' => 'vdef',
	];

	/**
	 * Preview a Cacti template XML payload without modifying the database.
	 *
	 * @param string        $xmlData      Raw XML string.
	 * @param callable|null $existsLookup Optional callback(string $hash): bool
	 *                                    indicating whether an object hash already exists.
	 *
	 * @return array{
	 *     ok: bool,
	 *     errors: list<string>,
	 *     objects: array<string, array{type: string, name: string, action: string}>,
	 *     create: list<string>,
	 *     update: list<string>,
	 *     missing_dependencies: list<string>
	 * }
	 */
	public static function preview(string $xmlData, ?callable $existsLookup = null) : array {
		$result = [
			'ok'                   => false,
			'errors'               => [],
			'objects'              => [],
			'create'               => [],
			'update'               => [],
			'missing_dependencies' => [],
		];

		if (trim($xmlData) === '') {
			$result['errors'][] = 'Template XML payload is empty.';

			return $result;
		}

		$doc = self::parseDom($xmlData);

		if ($doc === null || $doc->documentElement === null || $doc->documentElement->tagName !== 'cacti') {
			$result['errors'][] = 'Template XML is malformed or missing <cacti> root element.';

			return $result;
		}

		$seenHashes = [];
		$referenced = [];

		foreach ($doc->documentElement->childNodes as $node) {
			if (!$node instanceof DOMElement) {
				continue;
			}

			$hash = $node->tagName;

			if (!preg_match('/^hash_([0-9]{2})[0-9]{4}([a-f0-9]{32})$/', $hash, $m)) {
				$result['errors'][] = 'Invalid top-level object tag: ' . $hash;

				continue;
			}

			if (isset($seenHashes[$hash])) {
				$result['errors'][] = 'Duplicate top-level object hash: ' . $hash;

				continue;
			}

			$seenHashes[$hash] = true;
			$type              = self::TYPE_CODES[$m[1]] ?? 'unknown';
			$name              = self::extractObjectName($node);
			$exists            = $existsLookup !== null ? (bool) $existsLookup($hash) : false;
			$action            = $exists ? 'update' : 'create';

			$result['objects'][$hash] = [
				'type'   => $type,
				'name'   => $name,
				'action' => $action,
			];

			if ($exists) {
				$result['update'][] = $hash;
			} else {
				$result['create'][] = $hash;
			}

			self::collectNestedHashes($node, $referenced);
		}

		if ($result['objects'] === [] && $result['errors'] === []) {
			$result['errors'][] = 'Template XML contains no objects.';
		}

		foreach (array_keys($referenced) as $refHash) {
			if (isset($seenHashes[$refHash])) {
				continue;
			}

			$exists = $existsLookup !== null ? (bool) $existsLookup($refHash) : false;

			if (!$exists) {
				$result['missing_dependencies'][] = $refHash;
			}
		}

		if ($result['missing_dependencies'] !== []) {
			$result['errors'][] = 'Missing referenced template dependencies.';
		}

		$result['ok'] = ($result['errors'] === []);

		return $result;
	}

	/**
	 * Preview a template import, then run it.
	 *
	 * import_xml_data() commits each Graph Template in a transaction of its own
	 * and cannot run inside another one, so no transaction is opened unless the
	 * caller passes callbacks for it. Without them a failed import can leave the
	 * objects that were imported before the failure, and 'rolled_back' is false.
	 *
	 * @param string        $xmlData      Raw XML string.
	 * @param callable      $importer     Callback(string $xmlData): mixed returning false/null on failure.
	 * @param callable|null $existsLookup Optional callback(string $hash): bool for preflight preview.
	 * @param callable|null $txBegin      Optional callback(): bool to start a transaction, for an
	 *                                    importer that does not manage its own.
	 * @param callable|null $txCommit     Optional callback(): bool to commit a transaction.
	 * @param callable|null $txRollback   Optional callback(): void to roll back a transaction.
	 *
	 * @return array{
	 *     ok: bool,
	 *     committed: bool,
	 *     rolled_back: bool,
	 *     preview: array<string, mixed>,
	 *     result: mixed,
	 *     errors: list<string>
	 * }
	 */
	public static function apply(
		string $xmlData,
		callable $importer,
		?callable $existsLookup = null,
		?callable $txBegin = null,
		?callable $txCommit = null,
		?callable $txRollback = null
	) : array {
		$preview = self::preview($xmlData, $existsLookup);

		if (!$preview['ok']) {
			return [
				'ok'          => false,
				'committed'   => false,
				'rolled_back' => false,
				'preview'     => $preview,
				'result'      => null,
				'errors'      => $preview['errors'],
			];
		}

		if ($txBegin !== null && ($txCommit === null || $txRollback === null)) {
			throw new InvalidArgumentException('A transaction needs begin, commit and rollback callbacks');
		}

		$inTx     = $txBegin !== null;
		$commit   = $inTx ? $txCommit : static fn () : bool => true;
		$rollback = $inTx ? $txRollback : static function () : void {
		};

		if ($inTx && !$txBegin()) {
			return [
				'ok'          => false,
				'committed'   => false,
				'rolled_back' => false,
				'preview'     => $preview,
				'result'      => null,
				'errors'      => ['Failed to start database transaction.'],
			];
		}

		try {
			$importResult = $importer($xmlData);

			if ($importResult === false || $importResult === null) {
				$rollback();

				return [
					'ok'          => false,
					'committed'   => false,
					'rolled_back' => $inTx,
					'preview'     => $preview,
					'result'      => $importResult,
					'errors'      => ['Template importer returned failure.'],
				];
			}

			if (!$commit()) {
				$rollback();

				return [
					'ok'          => false,
					'committed'   => false,
					'rolled_back' => $inTx,
					'preview'     => $preview,
					'result'      => $importResult,
					'errors'      => ['Failed to commit database transaction.'],
				];
			}

			return [
				'ok'          => true,
				'committed'   => true,
				'rolled_back' => false,
				'preview'     => $preview,
				'result'      => $importResult,
				'errors'      => [],
			];
		} catch (Throwable $e) {
			$rollback();

			return [
				'ok'          => false,
				'committed'   => false,
				'rolled_back' => $inTx,
				'preview'     => $preview,
				'result'      => null,
				'errors'      => [$e->getMessage()],
			];
		}
	}

	/**
	 * @param string $xml XML string.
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
	 * @param DOMElement $node Top-level object node.
	 */
	private static function extractObjectName(DOMElement $node) : string {
		foreach ($node->childNodes as $child) {
			if ($child instanceof DOMElement && $child->tagName === 'name') {
				return trim($child->textContent);
			}
		}

		return '';
	}

	/**
	 * Collect referenced hash_... identifiers inside child text nodes.
	 *
	 * @param DOMElement          $node       Parent element.
	 * @param array<string, true> $referenced Map of referenced hashes.
	 */
	private static function collectNestedHashes(DOMElement $node, array &$referenced) : void {
		foreach ($node->childNodes as $child) {
			if (!$child instanceof DOMElement) {
				continue;
			}

			if ($child->childNodes->length === 1 && $child->firstChild instanceof DOMText) {
				if (preg_match_all('/\b(hash_[0-9]{6}[a-f0-9]{32})\b/', $child->textContent, $matches)) {
					foreach ($matches[1] as $h) {
						$referenced[$h] = true;
					}
				}
			} else {
				self::collectNestedHashes($child, $referenced);
			}
		}
	}
}
