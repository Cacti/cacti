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
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

namespace Cacti\Credentials\Providers;

/**
 * A driver whose lookup is two steps: fetch the secret document a locator
 * names, then select a value from it with the optional '#key'. The split lets
 * lib/credential_providers.php fetch a document once per polling cycle and
 * serve every field that names it, so two fields of one secret cost one
 * request.
 */
abstract class DocumentProvider extends AbstractProvider {
	/**
	 * Fetch the secret document a locator names.
	 *
	 * @param array  $config  The decrypted provider configuration.
	 * @param string $locator The reference without its '#key' selector.
	 *
	 * @return array A [bool ok, string|null payload, string error] triple.
	 */
	abstract public function fetchPayload(array $config, string $locator): array;

	/**
	 * Split a stored reference into its locator and optional key selector.
	 *
	 * @param string $reference The stored reference.
	 *
	 * @return array A [string locator, string|null json_key] pair.
	 */
	public function parseReference(string $reference): array {
		return $this->splitReference($reference);
	}

	/**
	 * Select the value a key names from a fetched document.
	 *
	 * @param string      $payload  The document fetchPayload() returned.
	 * @param string|null $json_key The optional key to extract.
	 *
	 * @return array A [bool ok, string|null value, string error] triple.
	 */
	public function selectPayload(string $payload, ?string $json_key): array {
		return $this->selectValue($payload, $json_key);
	}

	public function resolve(array $config, string $reference): array {
		[$locator, $json_key] = $this->parseReference($reference);

		[$ok, $payload, $error] = $this->fetchPayload($config, $locator);

		if (!$ok || $payload === null) {
			return [false, null, $error];
		}

		return $this->selectPayload($payload, $json_key);
	}
}
