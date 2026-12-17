<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

/*
 * CactiTableFilter builds the page filter bar. These tests run three of its
 * private builders through reflection: the default filter definition, the
 * JavaScript function written for each filter button, and the request
 * validation that gives every filter field a value.
 */

require_once dirname(__DIR__, 3) . '/Helpers/CactiStubs.php';
require_once CACTI_PATH_INCLUDE . '/global.php';

/** A filter built without its constructor, which reads page state. */
function filter_builder_instance(array $properties = []) : CactiTableFilter {
	$filter = (new ReflectionClass(CactiTableFilter::class))->newInstanceWithoutConstructor();

	foreach ($properties as $name => $value) {
		(new ReflectionProperty($filter, $name))->setValue($filter, $value);
	}

	return $filter;
}

function filter_builder_call(CactiTableFilter $filter, string $method, mixed ...$args) : mixed {
	return (new ReflectionMethod($filter, $method))->invoke($filter, ...$args);
}

describe('create_default', function () : void {
	it('defines a search box, a rows selector, two buttons and a name sort', function () : void {
		$filter = filter_builder_instance(['rows_label' => 'Per Page', 'item_rows' => [10 => '10', 20 => '20']]);
		$array  = filter_builder_call($filter, 'create_default');
		$row    = $array['rows'][0];

		expect($row['filter']['method'])->toBe('textbox')
			->and($row['filter']['filter'])->toBe(FILTER_CALLBACK)
			->and($row['filter']['filter_options'])->toBe(['options' => 'sanitize_search_string'])
			->and($row['rows']['friendly_name'])->toBe('Per Page')
			->and($row['rows']['array'])->toBe([10 => '10', 20 => '20'])
			->and($row['rows']['default'])->toBe('-1')
			->and(array_keys($array['buttons']))->toBe(['go', 'clear'])
			->and($array['sort'])->toBe(['sort_column' => 'name', 'sort_direction' => 'ASC']);
	});
});

describe('make_function', function () : void {
	it('wraps a button url in a loadUrl call', function () : void {
		$js = filter_builder_call(filter_builder_instance(), 'make_function', 'go', ['url' => 'host.php?a=1'], 'strURL');

		expect($js)->toContainInOrder('function goFunction () {', 'clearTimeout(myRefresh);', "loadUrl({ url: 'host.php?a=1' });", '};')
			->and($js)->not->toContain('Pace.stop');
	});

	it('shows the status text and finishes with finalize for a url with a status', function () : void {
		$js = filter_builder_call(filter_builder_instance(), 'make_function', 'run', ['url' => 'x.php', 'status' => 'Working'], 'strURL');

		expect($js)->toContainInOrder("$('#text').text('Working');", "pulsate('#text');", "loadUrl({ url: 'x.php', funcEnd: 'finishFinalize' });");
	});

	it('loads the filter action when the button has no url', function () : void {
		$js = filter_builder_call(filter_builder_instance(), 'make_function', 'apply', [], 'strURL');

		expect($js)->toContainInOrder('function applyFunction () {', 'loadUrl({ url: strURL });', 'Pace.stop();');
	});

	it('calls the given callback instead of loading a url', function () : void {
		$js = filter_builder_call(filter_builder_instance(), 'make_function', 'save', ['callback' => 'saveAll()'], 'strURL');

		expect($js)->toContain('saveAll();')
			->and($js)->not->toContain('loadUrl');
	});

	it('uses the status with the default action', function () : void {
		$js = filter_builder_call(filter_builder_instance(), 'make_function', 'purge', ['status' => 'Purging'], 'strURL');

		expect($js)->toContainInOrder("$('#text').text('Purging');", "loadUrl({ url: strURL, funcEnd: 'finishFinalize' });", 'Pace.stop();');
	});
});

describe('sanitize_filter_variables', function () : void {
	beforeEach(function () : void {
		$this->saved = [$_REQUEST, $_POST, $_GET, $_SESSION ?? null];
		$_REQUEST    = [];
		$_POST       = [];
		$_GET        = [];
		$_SESSION    = [];

		$this->filter = filter_builder_instance([
			'session_var'  => 'sess_fbtest',
			'filter_array' => [
				'rows' => [[
					'filter' => ['method' => 'textbox', 'filter' => FILTER_CALLBACK, 'filter_options' => ['options' => 'sanitize_search_string'], 'default' => '', 'pageset' => true],
					'rows'   => ['method' => 'drop_array', 'filter' => FILTER_VALIDATE_INT, 'default' => '-1', 'pageset' => true],
					'go'     => ['method' => 'submit'],
				]],
				'sort' => ['sort_column' => 'name', 'sort_direction' => 'ASC'],
			],
		]);
	});

	afterEach(function () : void {
		[$_REQUEST, $_POST, $_GET, $session] = $this->saved;

		if ($session === null) {
			unset($_SESSION);
		} else {
			$_SESSION = $session;
		}
	});

	it('gives every field its default when the request is empty', function () : void {
		filter_builder_call($this->filter, 'sanitize_filter_variables');

		expect(get_request_var('filter'))->toBe('')
			->and((string) get_request_var('rows'))->toBe('-1')
			->and((int) get_request_var('page'))->toBe(1)
			->and(get_request_var('sort_column'))->toBe('name')
			->and(get_request_var('sort_direction'))->toBe('ASC');
	});

	it('does not create a value for a submit button', function () : void {
		filter_builder_call($this->filter, 'sanitize_filter_variables');

		expect(isset_request_var('go'))->toBeFalse();
	});

	it('keeps a valid value from the request', function () : void {
		$_REQUEST = ['rows' => '50', 'page' => '3', 'sort_direction' => 'DESC'];
		filter_builder_call($this->filter, 'sanitize_filter_variables');

		expect((int) get_request_var('rows'))->toBe(50)
			->and((int) get_request_var('page'))->toBe(3)
			->and(get_request_var('sort_direction'))->toBe('DESC');
	});
});
