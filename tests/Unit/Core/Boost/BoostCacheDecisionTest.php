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
 * Boost caches a rendered graph only for a plain graph view. The decision and
 * the graph preparation run in a child process because the preparation names
 * its error handler by its global function name.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function boost_caching_probe(array $scenario) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/Core/Boost/BoostCachingStateProbe.php', [json_encode($scenario, JSON_THROW_ON_ERROR)]);
}

describe('boost_determine_caching_state', function () : void {
	it('caches a plain graph view', function (string $action) : void {
		expect(boost_caching_probe(['call' => 'state', 'action' => $action])['result'])->toBeTrue();
	})->with([
		'no action'    => [''],
		'view'         => ['view'],
		'preview'      => ['preview'],
		'tree'         => ['tree'],
	]);

	it('does not cache graph editing, zoom or properties', function (string $action) : void {
		expect(boost_caching_probe(['call' => 'state', 'action' => $action])['result'])->toBeFalse();
	})->with(['properties', 'zoom', 'edit', 'graph_edit']);

	it('does not cache while thold vrules are drawn', function () : void {
		$session = ['sess_config_array' => ['thold_draw_vrules' => 'on']];

		expect(boost_caching_probe(['call' => 'state', 'session' => $session])['result'])->toBeFalse();
	});

	it('caches when the vrules setting is off', function () : void {
		$session = ['sess_config_array' => ['thold_draw_vrules' => 'off']];

		expect(boost_caching_probe(['call' => 'state', 'session' => $session])['result'])->toBeTrue();
	});

	it('does not cache a custom graph', function () : void {
		expect(boost_caching_probe(['call' => 'state', 'session' => ['custom' => true]])['result'])->toBeFalse();
	});

	it('caches when the custom flag is cleared', function () : void {
		expect(boost_caching_probe(['call' => 'state', 'session' => ['custom' => false]])['result'])->toBeTrue();
	});
});

describe('boost_prep_graph_array', function () : void {
	it('asks for output on standard out when the graph is cacheable', function () : void {
		$probe = boost_caching_probe(['call' => 'prep', 'graph' => ['local_graph_id' => 5]]);

		expect($probe['result'])->toBe(['local_graph_id' => 5, 'output_flag' => 1]);
	});

	it('keeps an output flag the caller set', function () : void {
		$probe = boost_caching_probe(['call' => 'prep', 'graph' => ['output_flag' => 4]]);

		expect($probe['result'])->toBe(['output_flag' => 4]);
	});

	it('leaves a graph that prints its source alone', function () : void {
		$graph = ['print_source' => 1];

		expect(boost_caching_probe(['call' => 'prep', 'graph' => $graph])['result'])->toBe($graph);
	});

	it('leaves the graph alone when the view is not cacheable', function () : void {
		$probe = boost_caching_probe(['call' => 'prep', 'action' => 'zoom', 'graph' => ['local_graph_id' => 5]]);

		expect($probe['result'])->toBe(['local_graph_id' => 5]);
	});

	it('restores the caller error level and error handler', function () : void {
		$probe = boost_caching_probe(['call' => 'prep', 'graph' => []]);

		expect($probe['error_level'])->toBeTrue()
			->and($probe['handler_left'])->toBeNull();
	});
});

describe('boost_error_handler', function () : void {
	it('logs a described PHP error once verbosity reaches debug', function (int $errno, string $label) : void {
		$probe = boost_caching_probe(['call' => 'handler', 'verbosity' => 5, 'error' => [$errno, 'boom']]);

		expect($probe['result'])->toBeTrue()
			->and($probe['log'])->toHaveCount(1)
			->and($probe['log'][0][0])->toContain("TYPE:'$label'")->toContain("MESSAGE:'boom'")->toContain("LINE NO:'12'")
			->and($probe['log'][0][1])->toBe('BOOST');
	})->with([
		'warning'    => [E_WARNING, 'Warning'],
		'notice'     => [E_NOTICE, 'Notice'],
		'user error' => [E_USER_ERROR, 'User Error'],
		'deprecated' => [E_DEPRECATED, 'Deprecated Warning'],
	]);

	it('logs nothing below debug verbosity', function () : void {
		$probe = boost_caching_probe(['call' => 'handler', 'verbosity' => 4, 'error' => [E_WARNING, 'boom']]);

		expect($probe['result'])->toBeTrue()
			->and($probe['log'])->toBe([]);
	});

	it('ignores the timezone and by-reference notices', function (string $message) : void {
		$probe = boost_caching_probe(['call' => 'handler', 'verbosity' => 5, 'error' => [E_WARNING, $message]]);

		expect($probe['result'])->toBeTrue()
			->and($probe['log'])->toBe([]);
	})->with([
		'timezone'  => ['date_default_timezone_get(): bad'],
		'reference' => ['Only variables should be passed by reference'],
	]);
});
