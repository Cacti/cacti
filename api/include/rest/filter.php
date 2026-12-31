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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * AIP-160 filtering. A filter string is parsed into a small tree that is
 * checked against the caller's visible fields, then turned into SQL with
 * bound parameters or evaluated in PHP for handler resources. No part of
 * the filter text ever reaches SQL; only field definitions do.
 *
 *   expression  = sequence { "AND" sequence }
 *   sequence    = factor { factor }              (implicit AND)
 *   factor      = term { "OR" term }
 *   term        = [ "NOT" | "-" ] simple
 *   simple      = restriction | "(" expression ")"
 *   restriction = comparable [ comparator arg ]
 *   comparator  = "=" | "!=" | "<" | "<=" | ">" | ">=" | ":"
 *
 * A comparable without a comparator is a global restriction: a case
 * insensitive substring match across the searchable fields. As in AIP-160,
 * OR binds tighter than AND.
 *
 * Nodes:
 *   ['op' => 'and'|'or', 'args' => [node, ...]]
 *   ['op' => 'not', 'arg' => node]
 *   ['op' => 'cmp', 'field' => name, 'cmp' => eq|ne|lt|lte|gt|gte|like|has|null|notnull, 'value' => mixed]
 *   ['op' => 'text', 'value' => string]
 */

/**
 * A filter error, always on the filter parameter.
 *
 * @param string              $reason   ErrorInfo reason.
 * @param string              $message  Message.
 * @param array<string,mixed> $metadata ErrorInfo metadata.
 *
 * @return Rest_Api_Error
 */
function rest_api_filter_error(string $reason, string $message, array $metadata = []) : Rest_Api_Error {
	return new Rest_Api_Error(400, $reason, 'filter: ' . $message, $metadata, [], 'filter');
}

/**
 * Split a filter string into tokens.
 *
 * @param string $filter Filter text.
 *
 * @return array<int,array{0:string,1:string,2:int}> [type, text, position]; type is ( ) op kw word str.
 *
 * @throws Rest_Api_Error
 */
function rest_api_filter_tokens(string $filter) : array {
	$tokens = [];
	$len    = strlen($filter);
	$i      = 0;

	while ($i < $len) {
		$c = $filter[$i];

		if (ctype_space($c)) {
			$i++;

			continue;
		}

		if ($c === '(' || $c === ')') {
			$tokens[] = [$c, $c, $i];
			$i++;

			continue;
		}

		if ($c === '"' || $c === "'") {
			$start = $i;
			$value = '';
			$i++;

			while ($i < $len && $filter[$i] !== $c) {
				if ($filter[$i] === '\\' && $i + 1 < $len) {
					$i++;
				}

				$value .= $filter[$i];
				$i++;
			}

			if ($i >= $len) {
				throw rest_api_filter_error('INVALID_FILTER', 'unterminated string starting at position ' . $start, ['position' => $start]);
			}

			$tokens[] = ['str', $value, $start];
			$i++;

			continue;
		}

		$two = substr($filter, $i, 2);

		if (in_array($two, ['<=', '>=', '!='], true)) {
			$tokens[] = ['op', $two, $i];
			$i += 2;

			continue;
		}

		if (in_array($c, ['<', '>', '=', ':'], true)) {
			$tokens[] = ['op', $c, $i];
			$i++;

			continue;
		}

		$prev = end($tokens);

		// "-" negates the term it is attached to, unless it starts a value
		if ($c === '-' && $i + 1 < $len && !ctype_space($filter[$i + 1]) && ($prev === false || $prev[0] !== 'op')) {
			$tokens[] = ['kw', 'NOT', $i];
			$i++;

			continue;
		}

		$start = $i;

		while ($i < $len && !ctype_space($filter[$i]) && strpos('()"\'<>=!:', $filter[$i]) === false) {
			$i++;
		}

		if ($i === $start) {
			throw rest_api_filter_error('INVALID_FILTER', 'unexpected "' . $c . '" at position ' . $i, ['position' => $i]);
		}

		$word     = substr($filter, $start, $i - $start);
		$tokens[] = [in_array($word, ['AND', 'OR', 'NOT'], true) ? 'kw' : 'word', $word, $start];
	}

	return $tokens;
}

/**
 * Parse an AIP-160 filter against the fields a caller may see.
 *
 * @param string                     $filter Filter text.
 * @param array<string,RestApiField> $fields Visible fields.
 *
 * @return RestApiFilterNode|null The filter tree, or null for an empty filter.
 *
 * @throws Rest_Api_Error
 */
function rest_api_filter_parse(string $filter, array $fields) : ?array {
	if (strlen($filter) > REST_API_FILTER_MAX_LENGTH) {
		throw rest_api_filter_error('FILTER_TOO_COMPLEX', 'the filter is longer than ' . REST_API_FILTER_MAX_LENGTH . ' characters', ['max_length' => REST_API_FILTER_MAX_LENGTH]);
	}

	$tokens = rest_api_filter_tokens($filter);

	if (!cacti_sizeof($tokens)) {
		return null;
	}

	$state = ['tokens' => $tokens, 'pos' => 0, 'terms' => 0, 'fields' => $fields];
	$tree  = rest_api_filter_expression($state, 0);

	if ($state['pos'] < count($tokens)) {
		$token = $tokens[$state['pos']];

		throw rest_api_filter_error('INVALID_FILTER', 'unexpected "' . $token[1] . '" at position ' . $token[2], ['position' => $token[2]]);
	}

	return $tree;
}

/**
 * The token at the parse position, or null at the end.
 *
 * @param RestApiFilterState $state Parser state.
 *
 * @return array{0:string,1:string,2:int}|null
 */
function rest_api_filter_peek(array $state) : ?array {
	return $state['tokens'][$state['pos']] ?? null;
}

/**
 * Join nodes with a logical operator, collapsing a single node.
 *
 * @param 'and'|'or'                   $op    and|or.
 * @param array<int,RestApiFilterNode> $nodes Nodes.
 *
 * @return RestApiFilterNode
 */
function rest_api_filter_join(string $op, array $nodes) : array {
	return count($nodes) === 1 ? $nodes[0] : ['op' => $op, 'args' => $nodes];
}

/**
 * expression = sequence { AND sequence }.
 *
 * @param RestApiFilterState $state Parser state.
 * @param int                $depth Nesting depth.
 *
 * @return RestApiFilterNode
 *
 * @throws Rest_Api_Error
 */
function rest_api_filter_expression(array &$state, int $depth) : array {
	if ($depth > REST_API_FILTER_MAX_DEPTH) {
		throw rest_api_filter_error('FILTER_TOO_COMPLEX', 'the filter is nested more than ' . REST_API_FILTER_MAX_DEPTH . ' levels deep', ['max_depth' => REST_API_FILTER_MAX_DEPTH]);
	}

	$nodes = [rest_api_filter_sequence($state, $depth)];

	while (($token = rest_api_filter_peek($state)) !== null && $token[0] === 'kw' && $token[1] === 'AND') {
		$state['pos']++;
		$nodes[] = rest_api_filter_sequence($state, $depth);
	}

	return rest_api_filter_join('and', $nodes);
}

/**
 * sequence = factor { factor }, an implicit AND.
 *
 * @param RestApiFilterState $state Parser state.
 * @param int                $depth Nesting depth.
 *
 * @return RestApiFilterNode
 *
 * @throws Rest_Api_Error
 */
function rest_api_filter_sequence(array &$state, int $depth) : array {
	$nodes = [rest_api_filter_factor($state, $depth)];

	while (($token = rest_api_filter_peek($state)) !== null && ($token[0] === 'word' || $token[0] === 'str' || $token[0] === '(' || ($token[0] === 'kw' && $token[1] === 'NOT'))) {
		$nodes[] = rest_api_filter_factor($state, $depth);
	}

	return rest_api_filter_join('and', $nodes);
}

/**
 * factor = term { OR term }.
 *
 * @param RestApiFilterState $state Parser state.
 * @param int                $depth Nesting depth.
 *
 * @return RestApiFilterNode
 *
 * @throws Rest_Api_Error
 */
function rest_api_filter_factor(array &$state, int $depth) : array {
	$nodes = [rest_api_filter_term($state, $depth)];

	while (($token = rest_api_filter_peek($state)) !== null && $token[0] === 'kw' && $token[1] === 'OR') {
		$state['pos']++;
		$nodes[] = rest_api_filter_term($state, $depth);
	}

	return rest_api_filter_join('or', $nodes);
}

/**
 * term = [NOT] simple; simple = restriction | ( expression ).
 *
 * @param RestApiFilterState $state Parser state.
 * @param int                $depth Nesting depth.
 *
 * @return RestApiFilterNode
 *
 * @throws Rest_Api_Error
 */
function rest_api_filter_term(array &$state, int $depth) : array {
	// NOT recurses here directly, so the nesting bound is checked here too
	if ($depth > REST_API_FILTER_MAX_DEPTH) {
		throw rest_api_filter_error('FILTER_TOO_COMPLEX', 'the filter is nested more than ' . REST_API_FILTER_MAX_DEPTH . ' levels deep', ['max_depth' => REST_API_FILTER_MAX_DEPTH]);
	}

	$token = rest_api_filter_peek($state);

	if ($token === null) {
		throw rest_api_filter_error('INVALID_FILTER', 'the filter ends where a restriction was expected');
	}

	if ($token[0] === 'kw' && $token[1] === 'NOT') {
		$state['pos']++;

		return ['op' => 'not', 'arg' => rest_api_filter_term($state, $depth + 1)];
	}

	if ($token[0] === '(') {
		$state['pos']++;

		$node  = rest_api_filter_expression($state, $depth + 1);
		$close = rest_api_filter_peek($state);

		if ($close === null || $close[0] !== ')') {
			throw rest_api_filter_error('INVALID_FILTER', 'missing ")" for "(" at position ' . $token[2], ['position' => $token[2]]);
		}

		$state['pos']++;

		return $node;
	}

	if ($token[0] !== 'word' && $token[0] !== 'str') {
		throw rest_api_filter_error('INVALID_FILTER', 'unexpected "' . $token[1] . '" at position ' . $token[2], ['position' => $token[2]]);
	}

	$state['pos']++;

	if (++$state['terms'] > REST_API_FILTER_MAX_TERMS) {
		throw rest_api_filter_error('FILTER_TOO_COMPLEX', 'the filter has more than ' . REST_API_FILTER_MAX_TERMS . ' restrictions', ['max_terms' => REST_API_FILTER_MAX_TERMS]);
	}

	$op = rest_api_filter_peek($state);

	if ($op === null || $op[0] !== 'op') {
		return rest_api_filter_text($token[1], $state['fields']);
	}

	$state['pos']++;

	$arg = rest_api_filter_peek($state);

	if ($arg === null || ($arg[0] !== 'word' && $arg[0] !== 'str')) {
		throw rest_api_filter_error('INVALID_FILTER', 'a value must follow "' . $op[1] . '" at position ' . $op[2], ['position' => $op[2]]);
	}

	$state['pos']++;

	if ($token[0] !== 'word') {
		throw rest_api_filter_error('INVALID_FILTER', 'a field name must come before "' . $op[1] . '", not a quoted string', ['position' => $token[2]]);
	}

	return rest_api_filter_restriction($token[1], $op[1], $arg[1], $arg[0] === 'str', $state['fields']);
}

/**
 * A global restriction: free text matched against the searchable fields.
 *
 * @param string                     $text   Text.
 * @param array<string,RestApiField> $fields Visible fields.
 *
 * @return array{op:'text',value:string}
 *
 * @throws Rest_Api_Error
 */
function rest_api_filter_text(string $text, array $fields) : array {
	$searchable = array_keys(array_filter($fields, function (array $field): bool {
		return !empty($field['search']);
	}));

	if (!cacti_sizeof($searchable)) {
		throw rest_api_filter_error('UNSUPPORTED_OPERATOR', 'this collection has no searchable fields, so "' . substr($text, 0, 64) . '" needs a field and comparator, as in field = value');
	}

	if (strlen($text) > 128) {
		throw rest_api_filter_error('INVALID_VALUE', 'search text is longer than 128 characters');
	}

	return ['op' => 'text', 'value' => $text];
}

/**
 * Validate one field comparison and convert its value.
 *
 * @param string                     $name   Field name.
 * @param string                     $symbol Comparator.
 * @param string                     $raw    Value text.
 * @param bool                       $quoted True for a quoted string value.
 * @param array<string,RestApiField> $fields Visible fields.
 *
 * @return array{op:'cmp',field:string,cmp:string,value:mixed}
 *
 * @throws Rest_Api_Error
 */
function rest_api_filter_restriction(string $name, string $symbol, string $raw, bool $quoted, array $fields) : array {
	if (strpos($name, '.') !== false) {
		throw rest_api_filter_error('UNKNOWN_FIELD', 'field traversal such as "' . $name . '" is not supported; every field is top level');
	}

	$key = rest_api_field_key($name, $fields);

	if ($key === null) {
		throw rest_api_filter_error('UNKNOWN_FIELD', 'cannot filter on "' . $name . '"', ['field' => $name, 'valid_fields' => rest_api_json_names(array_keys(array_filter($fields, function (array $field): bool {
			return cacti_sizeof($field['ops']) > 0;
		})))]);
	}

	$name  = $key;
	$label = rest_api_json_name($key);
	$field = $fields[$name];
	$ops   = $field['ops'];

	if (!cacti_sizeof($ops)) {
		throw rest_api_filter_error('UNSUPPORTED_OPERATOR', 'field "' . $label . '" cannot be filtered', ['field' => $label]);
	}

	$is_string = $field['type'] === 'string';

	if ($symbol === ':' && $raw === '*' && !$quoted) {
		return ['op' => 'cmp', 'field' => $name, 'cmp' => 'has', 'value' => null];
	}

	// unquoted null tests for SQL NULL; "null" in quotes is the text
	if ($raw === 'null' && !$quoted) {
		if ($symbol !== '=' && $symbol !== '!=') {
			throw rest_api_filter_error('INVALID_VALUE', 'null can only be compared with = or !=', ['field' => $label]);
		}

		return ['op' => 'cmp', 'field' => $name, 'cmp' => $symbol === '=' ? 'null' : 'notnull', 'value' => null];
	}

	if ($symbol === ':' && $is_string) {
		$cmp   = 'like';
		$value = '%' . rest_api_cast_filter_value('string', 'like', $raw, $label) . '%';
	} else {
		$cmp = match ($symbol) {
			'!='    => 'ne',
			'<'     => 'lt',
			'<='    => 'lte',
			'>'     => 'gt',
			'>='    => 'gte',
			default => ($is_string && strpos($raw, '*') !== false) ? 'like' : 'eq',
		};

		$value = rest_api_cast_filter_value($field['type'], $cmp, $raw, $label);
	}

	$allowed = $cmp === 'eq' ? (in_array('eq', $ops, true) || in_array('in', $ops, true)) : in_array($cmp, $ops, true);

	if (!$allowed) {
		throw rest_api_filter_error('UNSUPPORTED_OPERATOR', '"' . $symbol . '"' . ($cmp === 'like' ? ' with a wildcard' : '') . ' is not supported on "' . $label . '". Allowed: ' . implode(' ', rest_api_filter_symbols($ops, $field['type'])), ['field' => $label]);
	}

	return ['op' => 'cmp', 'field' => $name, 'cmp' => $cmp, 'value' => $value];
}

/**
 * AIP-160 comparators a field accepts, for documentation and errors.
 *
 * @param array<string> $ops  Field operators (eq, ne, in, like, gt, gte, lt, lte).
 * @param string        $type Field type.
 *
 * @return array<string>
 */
function rest_api_filter_symbols(array $ops, string $type) : array {
	if (!cacti_sizeof($ops)) {
		return [];
	}

	$map = ['eq' => '=', 'in' => '=', 'ne' => '!=', 'lt' => '<', 'lte' => '<=', 'gt' => '>', 'gte' => '>='];
	$out = [];

	foreach ($ops as $op) {
		if (isset($map[$op])) {
			$out[$map[$op]] = true;
		}
	}

	if (in_array('like', $ops, true) && $type === 'string') {
		$out[':'] = true;
	}

	$out[':*'] = true;

	return array_keys($out);
}

/**
 * Translate a filter tree to a SQL condition, appending bound values.
 *
 * @param RestApiFilterNode          $node   Filter node.
 * @param array<string,RestApiField> $fields Visible fields.
 * @param array<int,mixed>           $params Bound parameters, appended to.
 *
 * @return string
 */
function rest_api_filter_sql(array $node, array $fields, array &$params) : string {
	switch ($node['op']) {
		case 'and':
		case 'or':
			$parts = [];

			/** @var RestApiFilterNode $arg */
			foreach ($node['args'] as $arg) {
				$parts[] = rest_api_filter_sql($arg, $fields, $params);
			}

			return '(' . implode($node['op'] === 'and' ? ' AND ' : ' OR ', $parts) . ')';
		case 'not':
			// NULL inside a comparison would make NOT drop the row; PHP evaluation keeps it
			/** @var RestApiFilterNode $arg */
			$arg = $node['arg'];

			return 'NOT COALESCE(' . rest_api_filter_sql($arg, $fields, $params) . ', 0)';
		case 'text':
			$search  = [];
			$pattern = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $node['value']) . '%';

			foreach ($fields as $field) {
				if (!empty($field['search'])) {
					$search[] = '(' . ($field['sql'] ?? '') . ') LIKE ?';
					$params[] = $pattern;
				}
			}

			return '(' . implode(' OR ', $search) . ')';
	}

	$expr = '(' . ($fields[$node['field']]['sql'] ?? '') . ')';
	$type = $fields[$node['field']]['type'];

	if ($node['cmp'] === 'has' || $node['cmp'] === 'null' || $node['cmp'] === 'notnull') {
		// a value is present as rest_api_format_row() publishes it: an empty string, or a zero date, is null
		if ($type === 'string') {
			$present = '(' . $expr . ' IS NOT NULL AND ' . $expr . " != '')";
		} elseif ($type === 'datetime') {
			$present = '(' . $expr . ' IS NOT NULL AND CAST(' . $expr . " AS CHAR) != '' AND CAST(" . $expr . " AS CHAR) NOT LIKE '0000-00-00%')";
		} else {
			$present = '(' . $expr . ' IS NOT NULL)';
		}

		if ($node['cmp'] === 'has') {
			return $present;
		}

		// a string member is never null in the published row, so only a missing value is null
		if ($type === 'string') {
			return $expr . ($node['cmp'] === 'null' ? ' IS NULL' : ' IS NOT NULL');
		}

		return $node['cmp'] === 'null' ? '(NOT ' . $present . ')' : $present;
	}

	$sql_ops  = ['eq' => '=', 'ne' => '!=', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<=', 'like' => 'LIKE'];
	$params[] = $node['value'];

	return $expr . ' ' . $sql_ops[$node['cmp']] . ' ?';
}

/**
 * Regular expression equivalent of a SQL LIKE pattern built by
 * rest_api_cast_filter_value().
 *
 * @param string $pattern LIKE pattern.
 *
 * @return string
 */
function rest_api_filter_like_regex(string $pattern) : string {
	$regex = '';
	$len   = strlen($pattern);

	for ($i = 0; $i < $len; $i++) {
		$c = $pattern[$i];

		if ($c === '\\' && $i + 1 < $len) {
			$regex .= preg_quote($pattern[++$i], '/');
		} elseif ($c === '%') {
			$regex .= '.*';
		} elseif ($c === '_') {
			$regex .= '.';
		} else {
			$regex .= preg_quote($c, '/');
		}
	}

	return '/^' . $regex . '$/is';
}

/**
 * Evaluate a filter tree against a formatted row (handler resources).
 *
 * @param RestApiFilterNode          $node   Filter node.
 * @param array<string,mixed>        $row    Formatted row.
 * @param array<string,RestApiField> $fields Visible fields.
 *
 * @return bool
 */
function rest_api_filter_match(array $node, array $row, array $fields) : bool {
	switch ($node['op']) {
		case 'and':
			/** @var RestApiFilterNode $arg */
			foreach ($node['args'] as $arg) {
				if (!rest_api_filter_match($arg, $row, $fields)) {
					return false;
				}
			}

			return true;
		case 'or':
			/** @var RestApiFilterNode $arg */
			foreach ($node['args'] as $arg) {
				if (rest_api_filter_match($arg, $row, $fields)) {
					return true;
				}
			}

			return false;
		case 'not':
			/** @var RestApiFilterNode $arg */
			$arg = $node['arg'];

			return !rest_api_filter_match($arg, $row, $fields);
		case 'text':
			foreach ($fields as $name => $field) {
				if (!empty($field['search']) && stripos(rest_api_str($row[$name] ?? ''), $node['value']) !== false) {
					return true;
				}
			}

			return false;
	}

	$value = $row[$node['field']] ?? null;
	$type  = $fields[$node['field']]['type'];

	if ($node['cmp'] === 'has') {
		return $value !== null && $value !== '';
	}

	if ($node['cmp'] === 'null' || $node['cmp'] === 'notnull') {
		return ($value === null) === ($node['cmp'] === 'null');
	}

	if ($value === null) {
		return false;
	}

	if ($type === 'bool') {
		$value = $value ? 1 : 0;
	} elseif ($type === 'datetime') {
		$value = date('Y-m-d H:i:s', (int) strtotime(rest_api_str($value)));
	}

	$want = $node['value'];

	// strings compare as text, case insensitively like the SQL collation; never as numbers ("01" is not "1")
	if ($type === 'string' && $node['cmp'] !== 'like') {
		$cmp = strcmp(strtolower(rest_api_str($value)), strtolower(rest_api_str($want)));

		return match ($node['cmp']) {
			'eq'    => $cmp === 0,
			'ne'    => $cmp !== 0,
			'gt'    => $cmp > 0,
			'gte'   => $cmp >= 0,
			'lt'    => $cmp < 0,
			default => $cmp <= 0,
		};
	}

	return match ($node['cmp']) {
		'eq'    => $value == $want,
		'ne'    => $value != $want,
		'gt'    => $value > $want,
		'gte'   => $value >= $want,
		'lt'    => $value < $want,
		'lte'   => $value <= $want,
		default => (bool) preg_match(rest_api_filter_like_regex(rest_api_str($want)), rest_api_str($value)),
	};
}

/**
 * Simple conditions every matching row satisfies: the field comparisons
 * joined by AND at the top of the tree. Handlers may use them to fetch
 * fewer rows; restapi still applies the whole filter afterwards.
 *
 * @param RestApiFilterNode|null $node Filter tree.
 *
 * @return array{filters:array<int,array{0:string,1:string,2:array<int,mixed>}>,search:string}
 */
function rest_api_filter_hints(?array $node) : array {
	$out = ['filters' => [], 'search' => ''];

	if ($node === null) {
		return $out;
	}

	/** @var array<int,RestApiFilterNode> $nodes */
	$nodes = $node['op'] === 'and' ? $node['args'] : [$node];
	$texts = [];

	foreach ($nodes as $item) {
		if ($item['op'] === 'cmp' && !in_array($item['cmp'], ['has', 'null', 'notnull'], true)) {
			$out['filters'][] = [$item['field'], $item['cmp'], [$item['value']]];
		} elseif ($item['op'] === 'text') {
			$texts[] = $item['value'];
		}
	}

	if (count($texts) === 1) {
		$out['search'] = $texts[0];
	}

	return $out;
}
