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
 */

use Jfcherng\Diff\DiffHelper;

/** The type codes of the SNMP input fields that hold a secret. */
const CONFIG_AS_CODE_SECRET_TYPES = ['snmp_community', 'snmp_password', 'snmp_priv_passphrase'];

/** Words in a field, option or parameter name that say its value is a secret. */
const CONFIG_AS_CODE_SECRET_NAMES = '/passw|passphrase|passcode|pwd|secret(?!ar[iy])|token|community|credential|bearer|cookie|psk'
	. '|(?<![a-z])(pass|sig|signature)(?![a-z])|(?<![a-z])auth$'
	. '|(access|account|api|app|auth|client|encryption|licen[cs]e|master|priv|private|service|shared|signing|ssh)[^a-z0-9]*key(?![a-z])/i';

/** The last word of a name that is about a secret, such as password_file, but whose value is none. */
const CONFIG_AS_CODE_SECRET_ABOUT = '/[^a-z0-9](count|file|limit|name|path|strength|type)$/i';

/** Values of 'auth' and 'cookie' that choose a method or switch one on or off. */
const CONFIG_AS_CODE_SECRET_CHOICES = '/^(0|1|yes|no|on|off|true|false|enabled|disabled|none|basic|bearer|digest|gssapi|kerberos|negotiate|ntlm|oauth2?|md5|sha-?[0-9]*)$/iD';

/**
 * Recursively sort associative array keys for deterministic Git diffs.
 *
 * The top level is left in export order: import_xml_data() imports objects
 * of one type in file order, and an inherited CDEF has to come before the
 * CDEF that uses it.
 *
 * @param array<mixed, mixed> $data
 *
 * @return array<mixed, mixed>
 */
function config_as_code_normalize_array(array $data, bool $sortKeys = false) : array {
	foreach ($data as $key => $value) {
		if (is_array($value)) {
			$data[$key] = config_as_code_normalize_array($value, true);
		}
	}

	if ($sortKeys && !array_is_list($data)) {
		ksort($data, SORT_STRING);
	}

	return $data;
}

/**
 * Parse Cacti template XML into a deterministic normalized array.
 *
 * @return array<string, mixed>
 */
function config_as_code_xml_to_array(string $xml) : array {
	if (!function_exists('xml2array')) {
		require_once __DIR__ . '/xml.php';
	}

	$parsed = xml2array($xml);

	if (!is_array($parsed) || $parsed === []) {
		throw new InvalidArgumentException('Invalid or empty Cacti XML payload.');
	}

	return config_as_code_normalize_array($parsed);
}

/**
 * Serialize a normalized template array back into Cacti <cacti> XML.
 *
 * @param array<string, mixed> $data
 */
function config_as_code_array_to_xml(array $data) : string {
	$xml  = "<cacti>\n";
	$xml .= config_as_code_encode_xml_nodes($data, 1);
	$xml .= "</cacti>\n";

	return $xml;
}

/**
 * @param array<mixed, mixed> $nodes
 */
function config_as_code_encode_xml_nodes(array $nodes, int $depth) : string {
	$indent = str_repeat("\t", $depth);
	$out    = '';

	foreach ($nodes as $tag => $value) {
		$tagName = (string) $tag;

		if (preg_match('/^[A-Za-z_][A-Za-z0-9._:-]*$/', $tagName) !== 1) {
			throw new InvalidArgumentException(sprintf("Invalid XML element name '%s'.", $tagName));
		}

		if (is_array($value)) {
			$out .= $indent . '<' . $tagName . ">\n";
			$out .= config_as_code_encode_xml_nodes($value, $depth + 1);
			$out .= $indent . '</' . $tagName . ">\n";
		} else {
			$escaped = htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
			$out .= $indent . '<' . $tagName . '>' . $escaped . '</' . $tagName . ">\n";
		}
	}

	return $out;
}

/**
 * Reject any format but JSON, the only one config-as-code reads and writes.
 */
function config_as_code_check_format(string $format) : void {
	if (strtolower(trim($format)) !== 'json') {
		throw new InvalidArgumentException(sprintf("Unsupported config-as-code format '%s'; only json is supported.", $format));
	}
}

/**
 * Encode a normalized config array as canonical JSON.
 *
 * @param array<string, mixed> $data
 */
function config_as_code_encode(array $data) : string {
	return json_encode(config_as_code_normalize_array($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
}

/**
 * Decode JSON config content into a normalized array.
 *
 * @return array<string, mixed>
 */
function config_as_code_decode(string $content) : array {
	if (trim($content) === '') {
		throw new InvalidArgumentException('Config-as-code input is empty.');
	}

	try {
		$decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
	} catch (JsonException $e) {
		throw new InvalidArgumentException('Invalid JSON config: ' . $e->getMessage(), 0, $e);
	}

	if (!is_array($decoded) || $decoded === [] || array_is_list($decoded)) {
		throw new InvalidArgumentException('Decoded config-as-code payload must be a non-empty JSON object.');
	}

	return config_as_code_normalize_array($decoded);
}

/**
 * Compute a unified diff between two serialized config documents.
 */
function config_as_code_diff(string $before, string $after) : string {
	return DiffHelper::calculate($before, $after, 'Unified', [
		'context' => 3,
	]);
}

/**
 * Whether the name of a field, option or parameter says that its value is a secret.
 *
 * The name password_file is about a secret, but its value is only a path. A
 * name that only ends in 'key' may also be that of an index, so there the
 * value has to look like a generated one.
 */
function config_as_code_is_secret_name(string $name, string $value) : bool {
	// 'API Key (v3)' ends in Key, and dbPass reads as db_Pass
	$name = (string) preg_replace(['/\s*\([^()]*\)$/D', '/(?<=[a-z0-9])(?=[A-Z])/'], ['', '_'], $name);

	if (preg_match(CONFIG_AS_CODE_SECRET_ABOUT, $name) === 1) {
		return false;
	}

	if (preg_match(CONFIG_AS_CODE_SECRET_NAMES, $name) === 1) {
		return preg_match('/(auth|cookie)$/iD', $name) !== 1 || preg_match(CONFIG_AS_CODE_SECRET_CHOICES, $value) !== 1;
	}

	$generated = preg_match('/^(?=.*[a-z])(?=.*[0-9])[a-z0-9+=_-]{20,}$/iD', $value) === 1;

	return $generated && preg_match('/(?<![a-z])key$/i', $name) === 1;
}

/**
 * Match a pattern at or after an offset.
 *
 * @return array<int, array{0: string, 1: int}> each group's text and offset, empty without a match
 */
function config_as_code_match(string $pattern, string $text, int $offset) : array {
	$found = preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE, $offset);

	// a text that cannot be searched must not pass for one without a secret
	if ($found === false) {
		throw new RuntimeException('A value could not be checked for secrets: ' . preg_last_error_msg());
	}

	return $match;
}

/**
 * Find the secrets inside a text such as a URL or the arguments of a script:
 * the login of a URL or of curl's -u option, an HTTP Authorization header, and
 * the value of a parameter or option whose name says that it is a secret.
 *
 * A tag such as |host_snmp_community| or <password> stands for a value that is
 * filled in later, so it is not a secret.
 *
 * The matches are taken one at a time and the search goes on after a secret,
 * because the value of every name can reach to the end of the text.
 *
 * @return list<array{0: int, 1: int}> the offset and length of each secret
 */
function config_as_code_find_secrets(string $text) : array {
	// each tag becomes a run of \x01 of the same length, so the offsets still fit the text
	$text = preg_replace_callback('/\|[a-z0-9_:]+\||<[a-z0-9_]+>/i', static fn (array $tag) : string => str_repeat("\x01", strlen($tag[0])), $text);

	if ($text === null) {
		throw new RuntimeException('A value could not be checked for secrets: ' . preg_last_error_msg());
	}

	// a value is a quoted text, or what stands before the next space; after a tag it also ends at a separator
	$value   = '("[^"]*"?|\'[^\']*\'?|\x01+[^\s&;,]*|[^\s"\']+)';
	$literal = static fn (string $found) : string => trim(str_replace("\x01", '', $found), "\"':,;)]}");
	$secrets = [];

	$logins = [
		'~://([^/\s]*)@~',
		'~authorization["\']?[ \t]*[:=][ \t]*["\']?([^"\'\r\n]+)~i',
		'~\bbearer[ \t]++(?!-)' . $value . '~i',
	];

	foreach ($logins as $pattern) {
		for ($pos = 0; ($match = config_as_code_match($pattern, $text, $pos)) !== []; $pos = $match[0][1] + strlen($match[0][0])) {
			if ($literal($match[1][0]) !== '') {
				$secrets[] = [$match[1][1], strlen($match[1][0])];
			}
		}
	}

	// -u name:password, but not the -u /path of check_http or a URL
	$pattern = '~(?<![\w.-])(?:-u[ \t]*+|--(?:proxy-)?user(?:=|[ \t]++))(?=["\']?[^\s"\':/]*+:(?!//))' . $value . '~i';

	for ($pos = 0; ($match = config_as_code_match($pattern, $text, $pos)) !== []; $pos = $match[0][1] + strlen($match[0][0])) {
		if ($literal((string) strstr($match[1][0], ':')) !== '') {
			$secrets[] = [$match[1][1], strlen($match[1][0])];
		}
	}

	// the 'name:password' that HTTP Basic sends in base64
	for ($pos = 0; ($match = config_as_code_match('~\bbasic[ \t]++([a-z0-9+/]++=*)~i', $text, $pos)) !== []; $pos = $match[0][1] + strlen($match[0][0])) {
		if (str_contains((string) base64_decode($match[1][0], true), ':')) {
			$secrets[] = [$match[1][1], strlen($match[1][0])];
		}
	}

	$names = [
		'~(?<![\w.-])-{0,2}([a-z][\w.-]*+)["\']?(?:=|:[ \t]*+)~i',
		'~(?<![\w.-])--?([a-z][\w.-]*+)[ \t]++(?!-)~i',
	];

	foreach ($names as $pattern) {
		for ($pos = 0; ($match = config_as_code_match($pattern, $text, $pos)) !== [];) {
			$pos = $match[0][1] + strlen($match[0][0]);

			// the start of the value is enough to judge the name, and a value can hold a name of its own
			$start = config_as_code_match('~^' . $value . '~', substr($text, $pos, 512), 0);

			if ($start === [] || !config_as_code_is_secret_name($match[1][0], explode('&', $literal($start[1][0]))[0])) {
				continue;
			}

			$found = config_as_code_match('~\G' . $value . '~', $text, $pos);

			if ($found !== [] && $literal($found[1][0]) !== '') {
				$secrets[] = [$pos, strlen($found[1][0])];
				$pos += strlen($found[1][0]);
			}
		}
	}

	return $secrets;
}

/**
 * Replace the secrets inside a text by '***'.
 */
function config_as_code_mask_secrets(string $text) : string {
	$secrets = config_as_code_find_secrets($text);
	$masked  = '';
	$end     = 0;

	sort($secrets);

	foreach ($secrets as [$offset, $length]) {
		// one secret can be found twice, or inside another one
		if ($offset >= $end) {
			$masked .= substr($text, $end, $offset - $end) . '***';
		}

		$end = max($end, $offset + $length);
	}

	return $masked . substr($text, $end);
}

/**
 * The name, data name and type code of a data input field, from this system
 * or, when it does not have the field, from the file that uses it.
 *
 * @param array<string, mixed> $data
 *
 * @return array<string, mixed> empty when neither has the field
 */
function config_as_code_input_field(string $fieldId, array $data) : array {
	$hash = substr($fieldId, -32);
	$rows = db_fetch_assoc_prepared('SELECT name, data_name, type_code
		FROM data_input_fields
		WHERE hash = ?',
		[$hash]);

	if (!is_array($rows)) {
		throw new RuntimeException('The data input fields could not be checked for secrets.');
	}

	if ($rows !== []) {
		return $rows[0];
	}

	foreach ($data as $object) {
		foreach (is_array($object) && is_array($object['fields'] ?? null) ? $object['fields'] : [] as $key => $field) {
			if (is_array($field) && substr((string) $key, -32) === $hash) {
				return $field;
			}
		}
	}

	return [];
}

/**
 * The text that names a data input field of a Data Template in a message.
 *
 * @param array<string, mixed> $object
 * @param array<string, mixed> $field
 */
function config_as_code_field_label(string $hash, array $object, string $fieldId, array $field) : string {
	$template = is_string($object['name'] ?? null) ? $object['name'] : $hash;
	$name     = is_string($field['data_name'] ?? null) ? $field['data_name'] : 'unknown field ' . substr($fieldId, -32);

	return $template . ': ' . $name;
}

/**
 * Leave the values of Data Templates that look like secrets out of an export.
 *
 * They are found by the type or name of the field and by patterns in the
 * value, so a secret in a field with another name is not found. A field that
 * neither this system nor the file describes is left out too.
 *
 * Only the value is removed. The rest of the item stays, so an import still
 * sets whether each Data Source may use its own value. A value that is only a
 * replacement tag, such as |host_snmp_community|, is not a secret.
 *
 * @param array<string, mixed> $data
 * @param list<string>|null    $omitted receives 'Data Template name: field name' for each value removed
 *
 * @param-out list<string> $omitted
 *
 * @return array<string, mixed>
 */
function config_as_code_remove_secrets(array $data, ?array &$omitted = null) : array {
	$omitted = [];

	foreach ($data as $hash => $object) {
		// 01 is the type code of a Data Template, the only object that stores input values
		if (!str_starts_with((string) $hash, 'hash_01') || !is_array($object) || !is_array($object['data'] ?? null)) {
			continue;
		}

		foreach ($object['data'] as $key => $item) {
			$value = is_array($item) && is_scalar($item['value'] ?? null) ? (string) $item['value'] : '';

			if ($value === '' || preg_match('/^\|[a-z0-9_:]+\|$/iD', $value) === 1) {
				continue;
			}

			$fieldId = is_string($item['data_input_field_id'] ?? null) ? $item['data_input_field_id'] : '';
			$field   = config_as_code_input_field($fieldId, $data);
			$names   = array_filter([$field['data_name'] ?? '', $field['name'] ?? ''], is_string(...));

			if ($field === []
				|| in_array($field['type_code'] ?? '', CONFIG_AS_CODE_SECRET_TYPES, true)
				|| array_filter($names, static fn (string $name) : bool => config_as_code_is_secret_name($name, $value)) !== []
				|| config_as_code_find_secrets($value) !== []) {
				unset($data[$hash]['data'][$key]['value']);
				$omitted[] = config_as_code_field_label((string) $hash, $object, $fieldId, $field);
			}
		}
	}

	return $data;
}

/**
 * Mask the secrets in the input strings of data input methods.
 *
 * An export keeps them, because the method would not run without them. Its
 * caller uses this to find them, and a diff to not print them.
 *
 * @param array<string, mixed> $data
 * @param list<string>|null    $found receives the name of each method that holds a secret
 *
 * @param-out list<string> $found
 *
 * @return array<string, mixed>
 */
function config_as_code_mask_input_strings(array $data, ?array &$found = null) : array {
	$found = [];

	foreach ($data as $hash => $object) {
		// 03 is the type code of a data input method
		if (!str_starts_with((string) $hash, 'hash_03') || !is_array($object) || !is_string($object['input_string'] ?? null)) {
			continue;
		}

		$stored  = $object['input_string'];
		$decoded = (string) base64_decode($stored, true);

		// the exporter writes base64, but the importer also takes the text itself; a path can decode to bytes
		$encoded = base64_encode($decoded) === $stored && preg_match('/^[\t\r\n\x20-\x7e]*$/D', $decoded) === 1;
		$text    = $encoded ? $decoded : $stored;
		$masked  = config_as_code_mask_secrets($text);

		if ($masked !== $text) {
			$data[$hash]['input_string'] = $encoded ? base64_encode($masked) : $masked;
			$found[]                     = (is_string($object['name'] ?? null) ? $object['name'] : $hash) . ': input_string';
		}
	}

	return $data;
}

/**
 * Mask the secrets in the input strings that an import reports as changed.
 *
 * @param array<mixed, mixed> $info the per-object results of import_xml_data()
 *
 * @return array<mixed, mixed>
 */
function config_as_code_mask_differences(array $info) : array {
	array_walk_recursive($info, static function (mixed &$line) : void {
		// compare_data() writes these lines, with HTML entities in the values
		if (is_string($line) && preg_match('/^(Table: data_input, Column: input_string, New Value: )(.*)(, Old Value: )(.*)$/Ds', $line, $part) === 1) {
			$mask = static fn (string $value) : string => htmlspecialchars(config_as_code_mask_secrets(html_entity_decode($value, ENT_QUOTES, 'UTF-8')), ENT_QUOTES, 'UTF-8');
			$line = $part[1] . $mask($part[2]) . $part[3] . $mask($part[4]);
		}
	});

	return $info;
}

/**
 * Give each data item without a value the one this system already stores.
 *
 * The importer writes an empty string for a missing value, which would erase
 * the secret that an export left out. A field with no stored value stays empty.
 *
 * @param array<string, mixed> $data
 * @param list<string>|null    $empty receives 'Data Template name: field name' for each field that stays empty
 * @param list<string>|null    $kept  receives the same for each field that keeps its stored value
 *
 * @param-out list<string> $empty
 * @param-out list<string> $kept
 *
 * @return array<string, mixed>
 */
function config_as_code_keep_stored_values(array $data, ?array &$empty = null, ?array &$kept = null) : array {
	$empty = [];
	$kept  = [];

	foreach ($data as $hash => $object) {
		if (!str_starts_with((string) $hash, 'hash_01') || !is_array($object) || !is_array($object['data'] ?? null)) {
			continue;
		}

		foreach ($object['data'] as $key => $item) {
			// a null value is a missing one
			if (!is_array($item) || isset($item['value']) || !is_string($item['data_input_field_id'] ?? null)) {
				continue;
			}

			$stored = db_fetch_assoc_prepared('SELECT did.value
				FROM data_input_data AS did
				INNER JOIN data_input_fields AS dif
				ON dif.id = did.data_input_field_id
				INNER JOIN data_template_data AS dtd
				ON dtd.id = did.data_template_data_id
				INNER JOIN data_template AS dt
				ON dt.id = dtd.data_template_id
				WHERE dtd.local_data_id = 0
				AND dt.hash = ?
				AND dif.hash = ?',
				[substr((string) $hash, -32), substr($item['data_input_field_id'], -32)]);

			if (!is_array($stored)) {
				throw new RuntimeException('The stored Data Template values could not be read.');
			}

			$value = (string) ($stored[0]['value'] ?? '');

			$label = config_as_code_field_label((string) $hash, $object, $item['data_input_field_id'], config_as_code_input_field($item['data_input_field_id'], $data));

			if ($value === '') {
				$empty[] = $label;
			} else {
				$kept[] = $label;
			}

			// the importer decodes entities once more than the XML parser does
			$data[$hash]['data'][$key]['value'] = htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
		}
	}

	return $data;
}

/**
 * Collect every object's dependencies from an import result.
 *
 * A preview writes nothing, so an object that the file itself supplies counts
 * as met.
 *
 * @param array<mixed, mixed>  $info the per-object results of import_xml_data()
 * @param array<string, mixed> $data the imported configuration
 *
 * @return array<string, string> 'met' or 'unmet' by hash
 */
function config_as_code_dependencies(array $info, array $data) : array {
	$supplied = [];

	$collect = static function (array $nodes) use (&$collect, &$supplied) : void {
		foreach ($nodes as $key => $value) {
			if (str_starts_with((string) $key, 'hash_')) {
				$supplied[substr((string) $key, 5, 2) . substr((string) $key, -32)] = true;
			}

			if (is_array($value)) {
				$collect($value);
			}
		}
	};

	$collect($data);

	$dependencies = [];

	foreach ($info as $objects) {
		foreach (is_array($objects) ? $objects : [] as $object) {
			foreach (is_array($object) ? ($object['dep'] ?? []) : [] as $hash => $state) {
				$met = $state === 'met' || isset($supplied[substr((string) $hash, 5, 2) . substr((string) $hash, -32)]);

				$dependencies[$hash] = $met && ($dependencies[$hash] ?? 'met') === 'met' ? 'met' : 'unmet';
			}
		}
	}

	return $dependencies;
}

/**
 * The Data Source Profile an import uses: the requested one, or the system
 * default when it does not exist, as cli/import_template.php does.
 */
function config_as_code_profile_id(int $profileId = 0) : int {
	$id = $profileId > 0 ? db_fetch_cell_prepared('SELECT id FROM data_source_profiles WHERE id = ?', [$profileId]) : 0;

	if (empty($id)) {
		$id = db_fetch_cell('SELECT id FROM data_source_profiles ORDER BY `default` DESC LIMIT 1');
	}

	if (empty($id)) {
		throw new RuntimeException('No Data Source Profile was found on the system.');
	}

	return (int) $id;
}

/**
 * Export a Cacti template or other exportable object as JSON.
 *
 * Values that look like secrets are left out and listed in $omitted unless
 * $includeSecrets is set, see config_as_code_remove_secrets().
 *
 * @param list<string>|null $omitted
 *
 * @param-out list<string> $omitted
 */
function config_as_code_export_template(string $type, int $id, bool $followDeps = true, bool $includeSecrets = false, ?array &$omitted = null) : string {
	if (!function_exists('get_item_xml')) {
		require_once __DIR__ . '/export.php';
	}

	$xml = get_item_xml($type, $id, $followDeps);

	if (trim($xml) === '') {
		throw new RuntimeException(sprintf('No XML exported for %s #%d.', $type, $id));
	}

	$data    = config_as_code_xml_to_array($xml);
	$omitted = [];

	if (!$includeSecrets) {
		$data = config_as_code_remove_secrets($data, $omitted);
	}

	return config_as_code_encode($data);
}

/**
 * Import JSON config through Cacti's import engine, defaulting to a dry-run preview.
 *
 * info holds the per-object results import_xml_data() returns, dependencies
 * whether each object they refer to was found. ok is false when the import was
 * refused or a dependency is missing. empty lists the fields that have a value
 * neither in the file nor on this system, and kept those for which this system's
 * own value is used because the file has none.
 *
 * @return array{ok: bool, dry_run: bool, info: array<mixed, mixed>, dependencies: array<string, string>, empty: list<string>, kept: list<string>, messages: mixed}
 */
function config_as_code_import(string $content, bool $dryRun = true, int $profileId = 1, bool $removeOrphans = false) : array {
	global $preview_only, $import_debug_info, $import_messages;

	if (!function_exists('import_xml_data')) {
		require_once __DIR__ . '/import.php';
	}

	// lib/import.php calls update_replication_crc() but does not load it
	if (!function_exists('update_replication_crc')) {
		require_once __DIR__ . '/utility.php';
	}

	$data = config_as_code_keep_stored_values(config_as_code_decode($content), $empty, $kept);
	$xml  = config_as_code_array_to_xml($data);

	$prevPreview       = $preview_only ?? false;
	$preview_only      = $dryRun;
	$import_debug_info = [];
	$import_messages   = [];

	try {
		$result = import_xml_data($xml, false, $profileId, $removeOrphans);
	} finally {
		$preview_only = $prevPreview;
	}

	$info         = is_array($result) ? $result : [];
	$dependencies = config_as_code_dependencies($info, $data);

	return [
		'ok'           => $result !== false && !in_array('unmet', $dependencies, true),
		'dry_run'      => $dryRun,
		'info'         => config_as_code_mask_differences($info),
		'dependencies' => $dependencies,
		'empty'        => $empty,
		'kept'         => $kept,
		'messages'     => $import_messages,
	];
}
