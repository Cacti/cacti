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

require_once __DIR__ . '/data_query.php';

/**
 * What a check of a Data Query found.
 *
 * $error is null when the check found nothing, or one of the codes
 * CactiDataQuery documents.
 */
final readonly class CactiDataQueryValidateResult {
	/**
	 * @param string|null  $error    A stable error code.
	 * @param list<string> $messages Translated reasons, not yet escaped for HTML.
	 */
	public function __construct(
		public ?string $error = null,
		public array $messages = []
	) {
	}
}

/**
 * Check a Data Query before a Device runs it.
 *
 * The check looks for missing or wrong elements that discovery and the poller
 * need. It sends no SNMP request and runs no script, and it does not know
 * whether a script is run by the script server.
 *
 * Error codes:
 *   not_a_data_query  the file could not be read as a Data Query with fields
 *   invalid           at least one element is missing or wrong
 *
 * $messages gives each reason.
 */
final class CactiDataQuery {
	/**
	 * Check the elements of a Data Query.
	 *
	 * @param array<mixed> $data_query What get_data_query_array() returned, or xml2array() for a file that is not installed.
	 *
	 * @return CactiDataQueryValidateResult The problems found.
	 */
	public static function validate(array $data_query) : CactiDataQueryValidateResult {
		$fields = $data_query['fields'] ?? null;

		if (!is_array($fields) || !cacti_sizeof($fields)) {
			return new CactiDataQueryValidateResult('not_a_data_query', [__('The file could not be read as a Data Query with fields.')]);
		}

		$is_script = isset($data_query['script_path']);
		$messages  = [];

		foreach ($is_script ? ['script_path', 'arg_index', 'arg_query', 'arg_get'] : ['oid_index'] as $name) {
			if (self::text($data_query, $name) === '') {
				$messages[] = __('The element \'%s\' is missing.', $name);
			}
		}

		foreach (['value_index_parse' => 'VALUE/REGEXP:', 'oid_index_parse' => 'OID/REGEXP:'] as $name => $prefix) {
			if (!self::isPattern(str_replace($prefix, '', self::text($data_query, $name)))) {
				$messages[] = __('The element \'%s\' is not a valid regular expression.', $name);
			}
		}

		foreach ($fields as $name => $field) {
			$messages = array_merge($messages, self::fieldProblems((string) $name, $field, $is_script));
		}

		calculate_or_set_index_order($data_query);

		if (is_array($data_query['index_order'] ?? null) || !verify_index_order($data_query)) {
			$messages[] = __('The index order \'%s\' names a field that is not an input field.', self::text($data_query, 'index_order'));
		}

		return new CactiDataQueryValidateResult($messages === [] ? null : 'invalid', $messages);
	}

	/**
	 * Check one field.
	 *
	 * @param string $field_name The name of the field.
	 * @param mixed  $field      The elements of the field.
	 * @param bool   $is_script  Whether a script, not SNMP, answers the Data Query.
	 *
	 * @return list<string> Translated problems.
	 */
	private static function fieldProblems(string $field_name, mixed $field, bool $is_script) : array {
		if (!is_array($field)) {
			return [__('Field \'%s\' has no elements.', $field_name)];
		}

		$problems = [];
		$source   = self::text($field, 'source');

		if (!in_array(self::text($field, 'direction'), ['input', 'output', 'input-output'], true)) {
			$problems[] = __('Field \'%s\' needs the direction input, output or input-output.', $field_name);
		}

		if ($is_script) {
			$required = ['query_name'];
		} elseif ($source === 'index') {
			// without an OID of its own the field repeats the index
			$required = isset($field['oid']) ? ['method'] : [];
		} else {
			$required = ['method', 'source', 'oid'];
		}

		foreach ($required as $name) {
			if (self::text($field, $name) === '') {
				$problems[] = __('Field \'%s\' has no \'%s\' element.', $field_name, $name);
			}
		}

		if ($is_script) {
			return $problems;
		}

		if (!in_array(self::text($field, 'method'), ['', 'get', 'walk'], true)) {
			$problems[] = __('Field \'%s\' needs the method get or walk.', $field_name);
		}

		// this one is written with its own delimiters
		if (isset($field['oid_index_parse']) && @preg_match(self::text($field, 'oid_index_parse'), '') === false) {
			$problems[] = __('Field \'%s\' has a \'%s\' element that is not a valid regular expression.', $field_name, 'oid_index_parse');
		}

		$patterns = ['oid_rewrite_pattern' => str_replace('OID/REGEXP:', '', self::text($field, 'oid_rewrite_pattern'))];

		foreach (['OID/REGEXP:', 'OID2HEX/REGEXP:', 'VALUE/REGEXP:'] as $prefix) {
			if (str_starts_with($source, $prefix)) {
				$patterns['source'] = substr($source, strlen($prefix));
			}
		}

		if (str_starts_with($source, 'OIDVALUE/REGEXP:')) {
			// the replacement follows the pattern after a colon
			$parts              = explode(':', substr($source, strlen('OIDVALUE/REGEXP:')));
			$patterns['source'] = $parts[0];

			if (!isset($parts[1])) {
				$problems[] = __('Field \'%s\' needs both a pattern and a replacement in its source.', $field_name);
			}
		}

		foreach ($patterns as $name => $pattern) {
			if (!self::isPattern($pattern)) {
				$problems[] = __('Field \'%s\' has a \'%s\' element that is not a valid regular expression.', $field_name, $name);
			}
		}

		return $problems;
	}

	/**
	 * Whether a pattern compiles with the delimiters lib/data_query.php adds.
	 *
	 * @param string $pattern The pattern, without delimiters.
	 */
	private static function isPattern(string $pattern) : bool {
		return @preg_match('/' . $pattern . '/', '') !== false;
	}

	/**
	 * The text of an element, or an empty string when it is missing or has elements of its own.
	 *
	 * @param array<mixed> $elements The parsed elements.
	 * @param string       $name     The element to read.
	 */
	private static function text(array $elements, string $name) : string {
		$value = $elements[$name] ?? '';

		return is_scalar($value) ? (string) $value : '';
	}
}
