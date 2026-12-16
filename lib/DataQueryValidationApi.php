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
 * Static validator for Cacti SNMP and Script Server data-query XML files and
 * their |query_*| graph template bindings.
 */
class DataQueryValidationApi {
	/**
	 * Validate a Cacti data-query XML document and optional graph-template XML
	 * for |query_*| field binding consistency.
	 *
	 * @param string      $queryXml         Raw data-query XML string.
	 * @param string|null $graphTemplateXml Optional graph-template XML string.
	 *
	 * @return array<string, mixed>
	 */
	public static function validateXml(string $queryXml, ?string $graphTemplateXml = null) : array {
		$result = [
			'valid'        => false,
			'errors'       => [],
			'name'         => '',
			'index_order'  => '',
			'fields'       => [],
			'query_tokens' => [],
		];

		$doc = self::parseDom($queryXml);

		if ($doc === null || $doc->documentElement === null) {
			$result['errors'][] = 'Data query XML could not be parsed.';

			return $result;
		}

		$root                  = $doc->documentElement;
		$result['name']        = self::childText($root, 'name');
		$result['index_order'] = self::childText($root, 'index_order');

		if ($result['name'] === '') {
			$result['errors'][] = 'Data query XML is missing <name>.';
		}

		$oidIndexParse = self::childText($root, 'oid_index_parse');

		if ($oidIndexParse !== '' && str_starts_with($oidIndexParse, 'OID/REGEXP:')) {
			$pattern = substr($oidIndexParse, strlen('OID/REGEXP:'));

			// Built as lib/data_query.php builds it, so a bare slash is an error here too.
			if (@preg_match('/' . $pattern . '/', '') === false) {
				$result['errors'][] = 'Invalid <oid_index_parse> regular expression.';
			}
		}

		$fieldsNode = self::firstChildElement($root, 'fields');

		if ($fieldsNode === null) {
			$result['errors'][] = 'Data query XML is missing <fields>.';

			return $result;
		}

		// A script query names its fields to the script; only an SNMP query reads an OID.
		$isScript = self::childText($root, 'script_path') !== '';

		foreach ($fieldsNode->childNodes as $fieldNode) {
			if (!$fieldNode instanceof DOMElement) {
				continue;
			}

			$fieldName = $fieldNode->tagName;
			$direction = self::childText($fieldNode, 'direction');
			$source    = self::childText($fieldNode, 'source');
			$queryName = self::childText($fieldNode, 'query_name');

			if (!in_array($direction, ['input', 'output', 'input-output'], true)) {
				$result['errors'][] = "Field '{$fieldName}' has invalid <direction>: '{$direction}'.";
			}

			if ($isScript) {
				if ($queryName === '') {
					$result['errors'][] = "Field '{$fieldName}' is missing <query_name>.";
				}
			} elseif ($source === '') {
				$result['errors'][] = "Field '{$fieldName}' is missing <source>.";
			} elseif (str_starts_with($source, 'OID/REGEXP:')) {
				$pattern = substr($source, strlen('OID/REGEXP:'));

				if (@preg_match('/' . $pattern . '/', '') === false) {
					$result['errors'][] = "Field '{$fieldName}' has invalid OID/REGEXP source.";
				}
			}

			$result['fields'][$fieldName] = [
				'direction' => $direction,
				'source'    => $source,
			];
		}

		if ($result['fields'] === []) {
			$result['errors'][] = 'Data query XML defines no fields.';
		}

		if ($result['index_order'] !== '') {
			foreach (explode(':', $result['index_order']) as $orderField) {
				$orderField = trim($orderField);

				if ($orderField !== '' && !isset($result['fields'][$orderField])) {
					$result['errors'][] = "index_order references unknown field '{$orderField}'.";
				}
			}
		}

		if ($graphTemplateXml !== null) {
			self::validateGraphTemplateTokens($graphTemplateXml, $result);
		}

		$result['valid'] = ($result['errors'] === []);

		return $result;
	}

	/**
	 * @param string               $graphTemplateXml Graph template XML.
	 * @param array<string, mixed> $result           Validation result updated in place.
	 */
	private static function validateGraphTemplateTokens(string $graphTemplateXml, array &$result) : void {
		$tplDoc = self::parseDom($graphTemplateXml);

		if ($tplDoc === null) {
			$result['errors'][] = 'Graph template XML could not be parsed.';

			return;
		}

		$tokens = [];

		if (preg_match_all('/\|query_([A-Za-z0-9_]+)\|/', $graphTemplateXml, $matches)) {
			foreach (array_unique($matches[1]) as $field) {
				$tokens[] = $field;

				if (!isset($result['fields'][$field])) {
					$result['errors'][] = "Graph template references unknown query field '|query_{$field}|'.";
				}
			}
		}

		$result['query_tokens'] = $tokens;
	}

	/**
	 * @param string $xml XML payload.
	 */
	private static function parseDom(string $xml) : ?DOMDocument {
		if (trim($xml) === '') {
			return null;
		}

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
	 * @param string     $tag    Child tag name.
	 */
	private static function firstChildElement(DOMElement $parent, string $tag) : ?DOMElement {
		foreach ($parent->childNodes as $child) {
			if ($child instanceof DOMElement && $child->tagName === $tag) {
				return $child;
			}
		}

		return null;
	}

	/**
	 * @param DOMElement $parent Parent element.
	 * @param string     $tag    Child tag name.
	 */
	private static function childText(DOMElement $parent, string $tag) : string {
		$node = self::firstChildElement($parent, $tag);

		return $node !== null ? trim($node->textContent) : '';
	}
}
