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

beforeEach(function (): void {
	rest_api_test_reset();
});

function rest_api_test_filter_fields() : array {
	return rest_api_normalize_resource(rest_api_core_resources()['devices'])['fields'];
}

function rest_api_test_filter(string $filter) : ?array {
	return rest_api_filter_parse($filter, rest_api_test_filter_fields());
}

function rest_api_test_cmp(string $field, string $cmp, mixed $value) : array {
	return ['op' => 'cmp', 'field' => $field, 'cmp' => $cmp, 'value' => $value];
}

describe('AIP-160 parsing', function () {
	it('treats an empty filter as no filter', function () {
		expect(rest_api_test_filter(''))->toBeNull();
		expect(rest_api_test_filter("  \t "))->toBeNull();
	});

	it('converts each comparator and value type', function (string $filter, array $node) {
		expect(rest_api_test_filter($filter))->toBe($node);
	})->with([
		'int equality'     => ['status = 3', rest_api_test_cmp('status', 'eq', 3)],
		'not equal'        => ['status != 3', rest_api_test_cmp('status', 'ne', 3)],
		'less'             => ['status < 3', rest_api_test_cmp('status', 'lt', 3)],
		'less or equal'    => ['status<=3', rest_api_test_cmp('status', 'lte', 3)],
		'greater'          => ['availability > 99.5', rest_api_test_cmp('availability', 'gt', 99.5)],
		'greater or equal' => ['status >= -1', rest_api_test_cmp('status', 'gte', -1)],
		'bool'             => ['disabled = false', rest_api_test_cmp('disabled', 'eq', 0)],
		'quoted string'    => ['location = "NYC, Floor 2"', rest_api_test_cmp('location', 'eq', 'NYC, Floor 2')],
		'escaped quote'    => ['location = "a \"b\""', rest_api_test_cmp('location', 'eq', 'a "b"')],
		'single quotes'    => ["location = 'x y'", rest_api_test_cmp('location', 'eq', 'x y')],
		'wildcard'         => ['description = core-*_1%', rest_api_test_cmp('description', 'like', 'core-%\\_1\\%')],
		'has substring'    => ['description:core', rest_api_test_cmp('description', 'like', '%core%')],
		'has on an int'    => ['status:3', rest_api_test_cmp('status', 'eq', 3)],
		'presence'         => ['location:*', rest_api_test_cmp('location', 'has', null)],
		'is null'          => ['site = null', rest_api_test_cmp('site', 'null', null)],
		'is not null'      => ['availability != null', rest_api_test_cmp('availability', 'notnull', null)],
		'quoted null text' => ['location = "null"', rest_api_test_cmp('location', 'eq', 'null')],
		'text'             => ['core', ['op' => 'text', 'value' => 'core']],
		'quoted text'      => ['"core router"', ['op' => 'text', 'value' => 'core router']],
	]);

	it('reads dates in quotes and as unix time', function () {
		expect(rest_api_test_filter('last_updated >= "2026-12-01T08:00:00Z"'))
			->toBe(rest_api_test_cmp('last_updated', 'gte', date('Y-m-d H:i:s', (int) strtotime('2026-12-01T08:00:00Z'))));
		expect(rest_api_test_filter('last_updated < 1800000000'))
			->toBe(rest_api_test_cmp('last_updated', 'lt', date('Y-m-d H:i:s', 1800000000)));
	});

	it('binds OR tighter than AND, as AIP-160 specifies', function () {
		expect(rest_api_test_filter('status = 1 OR status = 2 disabled = false'))->toBe(['op' => 'and', 'args' => [
			['op' => 'or', 'args' => [rest_api_test_cmp('status', 'eq', 1), rest_api_test_cmp('status', 'eq', 2)]],
			rest_api_test_cmp('disabled', 'eq', 0),
		]]);

		expect(rest_api_test_filter('status = 1 AND status = 2 OR disabled = false'))->toBe(['op' => 'and', 'args' => [
			rest_api_test_cmp('status', 'eq', 1),
			['op' => 'or', 'args' => [rest_api_test_cmp('status', 'eq', 2), rest_api_test_cmp('disabled', 'eq', 0)]],
		]]);
	});

	it('negates with NOT or a leading minus and groups with parentheses', function () {
		expect(rest_api_test_filter('NOT disabled = true'))->toBe(['op' => 'not', 'arg' => rest_api_test_cmp('disabled', 'eq', 1)]);
		expect(rest_api_test_filter('-description:core'))->toBe(['op' => 'not', 'arg' => rest_api_test_cmp('description', 'like', '%core%')]);
		expect(rest_api_test_filter('(status = 1 OR status = 2) AND -(location:*)'))->toBe(['op' => 'and', 'args' => [
			['op' => 'or', 'args' => [rest_api_test_cmp('status', 'eq', 1), rest_api_test_cmp('status', 'eq', 2)]],
			['op' => 'not', 'arg' => rest_api_test_cmp('location', 'has', null)],
		]]);
	});

	it('rejects malformed and unsupported filters on the filter field', function (string $filter, string $reason) {
		try {
			rest_api_test_filter($filter);
		} catch (Rest_Api_Error $e) {
			expect($e->status)->toBe(400);
			expect($e->reason)->toBe($reason);
			expect($e->field)->toBe('filter');
			expect($e->getMessage())->toStartWith('filter: ');

			return;
		}

		throw new RuntimeException('expected a Rest_Api_Error for ' . $filter);
	})->with([
		'unterminated string'  => ['location = "abc', 'INVALID_FILTER'],
		'stray bang'           => ['status ! 3', 'INVALID_FILTER'],
		'stray close'          => ['status = 3)', 'INVALID_FILTER'],
		'missing close'        => ['(status = 3', 'INVALID_FILTER'],
		'missing value'        => ['status =', 'INVALID_FILTER'],
		'operator first'       => ['= 3', 'INVALID_FILTER'],
		'trailing AND'         => ['status = 3 AND', 'INVALID_FILTER'],
		'quoted field'         => ['"status" = 3', 'INVALID_FILTER'],
		'traversal'            => ['site.name = x', 'UNKNOWN_FIELD'],
		'unknown field'        => ['snmp_community = public', 'UNKNOWN_FIELD'],
		'unsupported op'       => ['description > a', 'UNSUPPORTED_OPERATOR'],
		'not filterable'       => ['notes = x', 'UNSUPPORTED_OPERATOR'],
		'wildcard without like'=> ['status_text = u*', 'UNSUPPORTED_OPERATOR'],
		'not an integer'       => ['status = abc', 'INVALID_VALUE'],
		'not a number'         => ['availability > high', 'INVALID_VALUE'],
		'not a boolean'        => ['disabled = maybe', 'INVALID_VALUE'],
		'not a date'           => ['last_updated > "someday"', 'INVALID_VALUE'],
		'null with <'          => ['status < null', 'INVALID_VALUE'],
		'value too long'       => ['location = ' . str_repeat('x', 256), 'INVALID_VALUE'],
		'text too long'        => [str_repeat('x', 129), 'INVALID_VALUE'],
		'too long'             => [str_repeat('status = 3 ', 200), 'FILTER_TOO_COMPLEX'],
		'too many terms'       => [implode(' OR ', array_fill(0, 51, 'status = 3')), 'FILTER_TOO_COMPLEX'],
		'too deep'             => [str_repeat('(', 10) . 'status = 3' . str_repeat(')', 10), 'FILTER_TOO_COMPLEX'],
		'NOT chain too deep'   => [str_repeat('NOT ', 10) . 'status = 3', 'FILTER_TOO_COMPLEX'],
		'minus chain too deep' => [str_repeat('-', 10) . 'status = 3', 'FILTER_TOO_COMPLEX'],
	]);

	it('allows NOT chains up to the nesting bound', function () {
		expect(rest_api_test_filter(str_repeat('NOT ', REST_API_FILTER_MAX_DEPTH) . 'status = 3')['op'])->toBe('not');
	});

	it('refuses free text on a collection without searchable fields', function () {
		$fields = ['id' => ['type' => 'int', 'ops' => ['eq'], 'search' => false]];

		expect(fn () => rest_api_filter_parse('router', $fields))->toThrow(Rest_Api_Error::class, 'no searchable fields');
	});

	it('lists the comparators of a field', function () {
		expect(rest_api_filter_symbols(['eq', 'ne', 'in', 'like'], 'string'))->toBe(['=', '!=', ':', ':*']);
		expect(rest_api_filter_symbols(['eq', 'in', 'gt', 'gte', 'lt', 'lte'], 'int'))->toBe(['=', '>', '>=', '<', '<=', ':*']);
		expect(rest_api_filter_symbols(['like'], 'int'))->toBe([':*']);
		expect(rest_api_filter_symbols([], 'string'))->toBe([]);
	});
});

describe('AIP-160 SQL', function () {
	it('translates every node with bound values only', function () {
		$fields = rest_api_test_filter_fields();
		$params = [];
		$tree   = rest_api_test_filter('(status = 3 OR -location:*) AND status_last_error:* AND core');

		$sql = rest_api_filter_sql($tree, $fields, $params);

		expect($sql)->toStartWith("(((h.status) = ? OR NOT COALESCE(((h.location) IS NOT NULL AND (h.location) != ''), 0)) AND ((h.status_last_error) IS NOT NULL AND (h.status_last_error) != '') AND ((h.description) LIKE ? OR (h.hostname) LIKE ?");
		expect($params[0])->toBe(3);
		expect(array_unique(array_slice($params, 1)))->toBe(['%core%']);

		$params = [];

		expect(rest_api_filter_sql(rest_api_test_filter('status:*'), $fields, $params))->toBe('((h.status) IS NOT NULL)');
		expect($params)->toBe([]);

		expect(rest_api_filter_sql(rest_api_test_filter('site = null'), $fields, $params))->toBe('(s.name) IS NULL');
		expect(rest_api_filter_sql(rest_api_test_filter('NOT site != null'), $fields, $params))->toBe('NOT COALESCE((s.name) IS NOT NULL, 0)');
		expect($params)->toBe([]);

		expect(rest_api_filter_sql(rest_api_test_filter('description = "50%_*"'), $fields, $params))->toBe('(h.description) LIKE ?');
		expect($params)->toBe(['50\\%\\_%']);
	});

	it('treats a zero or empty date as null, as the published row does', function () {
		$fields  = rest_api_test_filter_fields();
		$params  = [];
		$present = "((h.status_fail_date) IS NOT NULL AND CAST((h.status_fail_date) AS CHAR) != '' AND CAST((h.status_fail_date) AS CHAR) NOT LIKE '0000-00-00%')";

		expect(rest_api_filter_sql(rest_api_test_filter('status_fail_date:*'), $fields, $params))->toBe($present);
		expect(rest_api_filter_sql(rest_api_test_filter('status_fail_date != null'), $fields, $params))->toBe($present);
		expect(rest_api_filter_sql(rest_api_test_filter('status_fail_date = null'), $fields, $params))->toBe('(NOT ' . $present . ')');
		expect($params)->toBe([]);
	});
});

describe('AIP-160 in PHP', function () {
	it('evaluates every node the way the SQL does', function () {
		$fields = rest_api_normalize_resource(['name' => 'x', 'fields' => [
			'id'      => ['type' => 'int'],
			'name'    => ['type' => 'string', 'search' => true],
			'seen'    => ['type' => 'datetime'],
			'enabled' => ['type' => 'bool'],
			'note'    => ['type' => 'string'],
		]])['fields'];

		$rows = [
			['id' => 1, 'display_name' => 'a%1', 'seen' => '2026-01-01T00:00:00+00:00', 'enabled' => true, 'note' => 'x'],
			['id' => 2, 'display_name' => 'b_2', 'seen' => '2026-06-01T00:00:00+00:00', 'enabled' => false, 'note' => ''],
			['id' => 3, 'display_name' => 'Core', 'seen' => null, 'enabled' => true, 'note' => null],
		];

		$ids = function (string $filter) use ($rows, $fields): array {
			$tree = rest_api_filter_parse($filter, $fields);

			return array_column(array_filter($rows, fn (array $row): bool => rest_api_filter_match($tree, $row, $fields)), 'id');
		};

		expect($ids('id = 2'))->toBe([2]);
		expect($ids('id != 2'))->toBe([1, 3]);
		expect($ids('id > 1'))->toBe([2, 3]);
		expect($ids('id >= 2'))->toBe([2, 3]);
		expect($ids('id < 3'))->toBe([1, 2]);
		expect($ids('id <= 1'))->toBe([1]);
		expect($ids('id = 1 OR id = 3'))->toBe([1, 3]);
		expect($ids('NOT id = 1'))->toBe([2, 3]);
		expect($ids('enabled = true'))->toBe([1, 3]);
		expect($ids('seen >= "2026-03-01"'))->toBe([2]);
		expect($ids('note:*'))->toBe([1]);
		expect($ids('note = null'))->toBe([3]);
		expect($ids('seen != null'))->toBe([1, 2]);
		expect($ids('display_name = "a%*"'))->toBe([1]);
		expect($ids('display_name = "b?2"'))->toBe([]);
		expect($ids('display_name:_'))->toBe([2]);
		expect($ids('display_name = core'))->toBe([3]);
		expect($ids('display_name != CORE'))->toBe([1, 2]);
		expect($ids('display_name = C*'))->toBe([3]);
		expect($ids('CORE'))->toBe([3]);
		expect($ids('nothing'))->toBe([]);
	});

	it('compares strings as text, never as numbers', function () {
		$fields = rest_api_normalize_resource(['name' => 'x', 'fields' => [
			'id'   => ['type' => 'int'],
			'code' => ['type' => 'string', 'ops' => ['eq', 'ne', 'gt', 'gte', 'lt', 'lte']],
		]])['fields'];

		$rows = [['id' => 1, 'code' => '01'], ['id' => 2, 'code' => '1'], ['id' => 3, 'code' => '10'], ['id' => 4, 'code' => '9']];

		$ids = function (string $filter) use ($rows, $fields): array {
			$tree = rest_api_filter_parse($filter, $fields);

			return array_column(array_filter($rows, fn (array $row): bool => rest_api_filter_match($tree, $row, $fields)), 'id');
		};

		expect($ids('code = "1"'))->toBe([2]);
		expect($ids('code != "1"'))->toBe([1, 3, 4]);
		expect($ids('code > "1"'))->toBe([3, 4]);
		expect($ids('code >= "10"'))->toBe([3, 4]);
		expect($ids('code < "1"'))->toBe([1]);
		expect($ids('code <= "1"'))->toBe([1, 2]);
		expect($ids('id = 1'))->toBe([1]);
	});

	it('builds an anchored, escaped regular expression from a LIKE pattern', function () {
		expect(rest_api_filter_like_regex('a\\%b%c_'))->toBe('/^a%b.*c.$/is');
		expect(rest_api_filter_like_regex('x.y\\'))->toBe('/^x\\.y\\\\$/is');
	});
});

describe('handler hints', function () {
	it('passes only the top level comparisons and a single text term', function () {
		expect(rest_api_filter_hints(null))->toBe(['filters' => [], 'search' => '']);
		expect(rest_api_filter_hints(rest_api_test_filter('status = 3 location:* core')))->toBe(['filters' => [['status', 'eq', [3]]], 'search' => 'core']);
		expect(rest_api_filter_hints(rest_api_test_filter('core edge')))->toBe(['filters' => [], 'search' => '']);
		expect(rest_api_filter_hints(rest_api_test_filter('status = 1 OR status = 2')))->toBe(['filters' => [], 'search' => '']);
		expect(rest_api_filter_hints(rest_api_test_filter('status != 1')))->toBe(['filters' => [['status', 'ne', [1]]], 'search' => '']);
		expect(rest_api_filter_hints(rest_api_test_filter('site = null status = 3')))->toBe(['filters' => [['status', 'eq', [3]]], 'search' => '']);
	});

	it('adds required conditions to a parsed filter', function () {
		expect(rest_api_filter_with(null, []))->toBeNull();
		expect(rest_api_filter_with(null, [['id', 'eq', [4]]]))->toBe(rest_api_test_cmp('id', 'eq', 4));
		expect(rest_api_filter_with(rest_api_test_cmp('status', 'eq', 3), [['host_id', 'eq', [4]]]))->toBe(['op' => 'and', 'args' => [
			rest_api_test_cmp('host_id', 'eq', 4),
			rest_api_test_cmp('status', 'eq', 3),
		]]);
	});
});
