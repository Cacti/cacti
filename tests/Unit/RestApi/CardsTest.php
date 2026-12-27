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

describe('severity against a limit', function () {
	it('is up below the warning share, warn from it and down at the limit', function () {
		expect(rest_api_card_severity(79, 100))->toBe('up');
		expect(rest_api_card_severity(80, 100))->toBe('warn');
		expect(rest_api_card_severity(99.9, 100))->toBe('warn');
		expect(rest_api_card_severity(100, 100))->toBe('down');
		expect(rest_api_card_severity(5, 0))->toBe('none');
	});

	it('clamps the percentage of a limit to 0-100', function () {
		expect(rest_api_card_percent(30, 60))->toBe(50.0);
		expect(rest_api_card_percent(90, 60))->toBe(100.0);
		expect(rest_api_card_percent(-5, 60))->toBe(0.0);
		expect(rest_api_card_percent(5, 0))->toBe(0.0);
	});

	it('reports the worst severity', function () {
		expect(rest_api_card_worst(['up', 'warn', 'none']))->toBe('warn');
		expect(rest_api_card_worst(['up', 'down', 'warn']))->toBe('down');
		expect(rest_api_card_worst(['up']))->toBe('up');
		expect(rest_api_card_worst([]))->toBe('none');
	});
});

describe('card layout', function () {
	$catalog = ['summary' => 'Summary', 'peak' => 'Peak', 'trend' => 'Trend'];

	it('keeps the saved order, drops unknown and repeated cards and appends new ones', function () use ($catalog) {
		$layout = rest_api_cards_normalize(['order' => ['trend', 'gone', 'trend', 7], 'hidden' => ['peak', 'peak', 'gone']], $catalog);

		expect($layout)->toBe(['order' => ['trend', 'summary'], 'hidden' => ['peak']]);
		expect(rest_api_cards_normalize('not a layout', $catalog))->toBe(['order' => ['summary', 'peak', 'trend'], 'hidden' => []]);
	});

	it('reads the layout saved for the user', function () use ($catalog) {
		expect(rest_api_cards_layout('usage', $catalog)['order'])->toBe(['summary', 'peak', 'trend']);

		$GLOBALS['rest_api_test_settings']['user:' . rest_api_cards_setting('usage')] = json_encode(['order' => ['peak'], 'hidden' => ['trend']]);

		expect(rest_api_cards_layout('usage', $catalog))->toBe(['order' => ['peak', 'summary'], 'hidden' => ['trend']]);
	});

	it('treats every card missing from the reported order as removed', function () use ($catalog) {
		expect(rest_api_cards_parse('{"order":["trend","summary","evil"]}', $catalog))->toBe(['order' => ['trend', 'summary'], 'hidden' => ['peak']]);
	});

	it('rejects a malformed layout', function () use ($catalog) {
		expect(rest_api_cards_parse('nonsense', $catalog))->toBeNull();
		expect(rest_api_cards_parse('{"hidden":[]}', $catalog))->toBeNull();
		expect(rest_api_cards_parse('{"order":"summary"}', $catalog))->toBeNull();
	});
});

describe('card markup', function () {
	it('wraps a body in the shared card chrome', function () {
		$html = rest_api_card_chrome('peak', 'Peak <Rate>', 2, 'warn', '<b>body</b>');

		expect($html)->toStartWith("<section class='ccCard ccW2' data-card='peak' data-severity='warn'");
		expect($html)->toContain("<h2 class='ccTitle'>Peak &lt;Rate&gt;</h2>");
		expect($html)->toContain("data-tool='maximize'")->toContain("data-tool='refresh'")->toContain("data-tool='remove'");
		expect($html)->toContain("<div class='ccCardBody'><b>body</b></div>");
	});

	it('keeps the span on the grid and the severity to known values', function () {
		expect(rest_api_card_chrome('a', 'A', 12, 'bogus', ''))->toContain("class='ccCard ccW8' data-card='a' data-severity='none'");
		expect(rest_api_card_chrome('a', 'A', 0, 'up', ''))->toContain("class='ccCard ccW1' data-card='a' data-severity='up'");
	});

	it('renders the cards in layout order and offers the removed ones', function () {
		$catalog = ['summary' => 'Summary', 'peak' => 'Peak <1>', 'trend' => 'Trend'];
		$html    = rest_api_cards_grid('usage', $catalog, ['order' => ['trend', 'summary'], 'hidden' => ['peak']], fn (string $key): string => '[' . $key . ']', ['window' => 15]);

		expect($html)->toContain("<option value='peak'>Peak &lt;1&gt;</option>");
		expect($html)->not->toContain("<option value='trend'>");
		expect($html)->toContain("data-dash='usage'");
		expect($html)->toContain("data-params='{&quot;window&quot;:15}'");
		expect($html)->toContain('[trend][summary]</div>');
	});

	it('puts the page pickers first and the refresh controls last in the toolbar', function () {
		$GLOBALS['rest_api_test_settings']['user:rest_api_cards_status_refresh'] = '60';

		$html = rest_api_cards_grid('status', ['a' => 'A'], ['order' => ['a'], 'hidden' => []], fn (string $key): string => '', [], '<i>lead</i>');

		expect($html)->toStartWith("<div class='ccToolbar restApiCardsToolbar'><i>lead</i><label")
			->and($html)->toContain("<option value='60' selected>")
			->and($html)->toContain("id='rest_api_cards_refresh_now'")
			->and($html)->toContain("data-refresh='60'");
	});
});

describe('auto-refresh interval', function () {
	it('offers No Refresh and the intervals shorter than a day', function () {
		$GLOBALS['page_refresh_interval'] = [30 => '30 Seconds', 300 => '5 Minutes', 9999999 => 'Never'];

		expect(rest_api_cards_refresh_options())->toBe([0 => 'No Refresh', 30 => '30 Seconds', 300 => '5 Minutes']);

		unset($GLOBALS['page_refresh_interval']);

		expect(array_keys(rest_api_cards_refresh_options()))->toBe([0, 30, 60, 300]);
	});

	it('accepts only offered intervals', function () {
		expect(rest_api_cards_refresh_parse('0'))->toBe(0)
			->and(rest_api_cards_refresh_parse('300'))->toBe(300)
			->and(rest_api_cards_refresh_parse('45'))->toBeNull()
			->and(rest_api_cards_refresh_parse('9999999'))->toBeNull()
			->and(rest_api_cards_refresh_parse('-30'))->toBeNull()
			->and(rest_api_cards_refresh_parse('1e2'))->toBeNull();
	});

	it('falls back to No Refresh for a saved value that is no longer offered', function () {
		$GLOBALS['rest_api_test_settings']['user:rest_api_cards_usage_refresh'] = '45';

		expect(rest_api_cards_refresh('usage'))->toBe(0)
			->and(rest_api_cards_refresh('status'))->toBe(0);
	});
});

describe('requests per minute', function () {
	it('places each minute in its own column for short windows', function () {
		$now    = 1_800_000_030;
		$minute = 1_800_000_000;
		$series = rest_api_card_series([$minute - 14 * 60 => 4, $minute - 60 => 9, $minute => 2, $minute + 60 => 5, $minute - 20 * 60 => 99], 15, $now);

		expect($series)->toHaveCount(15);
		expect($series[0])->toBe(4.0);
		expect($series[13])->toBe(9.0);
		expect($series[14])->toBe(2.0);
		expect(array_sum($series))->toBe(15.0);
	});

	it('keeps the current minute in its own column at an exact minute boundary', function () {
		$now    = 1_800_000_000;
		$totals = [];

		// the Usage query returns six minutes here: both ends of the window
		for ($m = 0; $m <= 5; $m++) {
			$totals[$now - $m * 60] = 1;
		}

		expect(rest_api_card_series($totals, 5, $now))->toBe([1.0, 1.0, 1.0, 1.0, 1.0]);
		expect(array_keys(rest_api_card_in_window($totals, 5, $now)))->toBe([$now, $now - 60, $now - 120, $now - 180, $now - 240]);
	});

	it('averages per minute over wider columns for long windows', function () {
		$now    = 1_800_000_000;
		$first  = $now - 1439 * 60;
		$series = rest_api_card_series([$first => 48, $first + 60 => 24, $first - 60 => 1000], 1440, $now);

		expect($series)->toHaveCount(60);
		expect($series[0])->toBe(3.0);
		expect(array_sum($series))->toBe(3.0);
	});
});

describe('status figures', function () {
	it('counts keys by status and the users holding a usable key', function () {
		$now  = 1_800_000_000;
		$keys = [
			['user_id' => 1, 'revoked' => '', 'expires' => date('Y-m-d H:i:s', $now + 90 * 86400), 'grace_until' => null],
			['user_id' => 1, 'revoked' => '', 'expires' => date('Y-m-d H:i:s', $now + 86400), 'grace_until' => null],
			['user_id' => 2, 'revoked' => '', 'expires' => null, 'grace_until' => date('Y-m-d H:i:s', $now + 3600)],
			['user_id' => 3, 'revoked' => 'on', 'expires' => null, 'grace_until' => null],
			['user_id' => 4, 'revoked' => '', 'expires' => date('Y-m-d H:i:s', $now - 60), 'grace_until' => null],
		];

		expect(rest_api_card_key_counts($keys, $now))->toBe(['active' => 1, 'expiring' => 1, 'grace' => 1, 'expired' => 1, 'revoked' => 1, 'users' => 2]);
	});

	it('lists the keys of each status the API Keys card counts', function () {
		$now  = 1_800_000_000;
		$keys = [
			['id' => 1, 'user_id' => 1, 'revoked' => '', 'expires' => date('Y-m-d H:i:s', $now + 90 * 86400), 'grace_until' => null],
			['id' => 2, 'user_id' => 1, 'revoked' => '', 'expires' => date('Y-m-d H:i:s', $now + 86400), 'grace_until' => null],
			['id' => 3, 'user_id' => 2, 'revoked' => '', 'expires' => date('Y-m-d H:i:s', $now + 86400), 'grace_until' => date('Y-m-d H:i:s', $now + 3600)],
			['id' => 4, 'user_id' => 2, 'revoked' => '', 'expires' => null, 'grace_until' => date('Y-m-d H:i:s', $now - 60)],
			['id' => 5, 'user_id' => 4, 'revoked' => '', 'expires' => null, 'grace_until' => null],
		];

		$GLOBALS['rest_api_test_settings']['rest_api_key_reminder_days'] = '14';

		$counts = rest_api_card_key_counts($keys, $now);

		foreach (['active' => [1, 5], 'expiring' => [2], 'grace' => [3]] as $status => $ids) {
			$listed = rest_api_card_keys_with_status($keys, $status, $now);

			expect(array_column($listed, 'id'))->toBe($ids);
			expect(count($listed))->toBe($counts[$status]);
		}
	});

	it('counts plugin resources by the Plugin Resources status filter', function () {
		$rows = array_map(fn (string $status): array => ['status' => $status], ['served', 'served', 'hidden', 'unavailable', 'approved', 'pending', 'changed', 'invalid', 'disabled']);

		expect(rest_api_card_resource_counts($rows))->toBe(['served' => 2, 'hidden' => 1, 'unavailable' => 1, 'approved' => 1, 'pending' => 1, 'attention' => 2, 'disabled' => 1]);
		expect(rest_api_card_resource_group('changed'))->toBe('attention');
		expect(rest_api_card_resource_group('pending'))->toBe('pending');
	});

	it('renders a tile with an href as a link to its list, and other tiles as core does', function () {
		$html = rest_api_card_tiles([
			['value' => '3', 'label' => 'Active', 'severity' => 'up', 'href' => '/cacti/plugins/restapi/rest_api.php?tab=keys&status=active', 'title' => 'List "these" keys'],
			['value' => '7', 'label' => 'Users <with> Keys'],
		]);

		expect($html)->toBe('<div class="ccTiles">'
			. '<a class="ccTile ccTile--up restApiDashTileLink" href="/cacti/plugins/restapi/rest_api.php?tab=keys&amp;status=active" title="List &quot;these&quot; keys"><span class="ccTileValue">3</span><span class="ccTileLabel">Active</span></a>'
			. '<div class="ccTile ccTile--none"><span class="ccTileValue">7</span><span class="ccTileLabel">Users &lt;with&gt; Keys</span></div>'
			. '</div>');

		expect(rest_api_card_tiles([['value' => '1', 'label' => 'Linked', 'href' => '/x']]))->toContain('<a class="ccTile ccTile--none restApiDashTileLink" href="/x">');
		expect(rest_api_card_tiles([['value' => '1', 'label' => 'Plain', 'href' => '']]))->toBe('<card_tiles>' . json_encode([['value' => '1', 'label' => 'Plain', 'href' => '']]));
	});

	it('gives a short age', function () {
		expect(rest_api_card_age(-5))->toBe('0 min');
		expect(rest_api_card_age(754))->toBe('12 min');
		expect(rest_api_card_age(3 * 3600 + 10))->toBe('3 h');
		expect(rest_api_card_age(2 * 86400 + 10))->toBe('2 d');
	});
});

describe('user picker callback', function () {
	it('searches enabled users by name with the LIKE wildcards escaped', function () {
		$GLOBALS['rest_api_test_db']['assoc'] = [
			['id' => '4', 'username' => 'api<user>', 'full_name' => 'API User'],
			['id' => '9', 'username' => 'bob', 'full_name' => ''],
		];

		expect(rest_api_user_search('50%_a', 500))->toBe([
			['id' => 4, 'label' => 'api&lt;user&gt; (API User)'],
			['id' => 9, 'label' => 'bob'],
		]);

		[$sql, $params] = end($GLOBALS['rest_api_test_sql']);

		expect($params)->toBe(['%50\%\_a%', '%50\%\_a%']);
		expect($sql)->toContain('enabled = "on"')->toContain('LIMIT 100');
	});
});

describe('OpenAPI list parameters', function () {
	$res    = ['default_fields' => ['id'], 'default_sort' => 'id'];
	$fields = [
		'id'     => ['type' => 'int', 'ops' => ['eq', 'in'], 'sort' => true, 'search' => false],
		'note'   => ['type' => 'string', 'ops' => [], 'sort' => false, 'search' => true],
		'status' => ['type' => 'int', 'ops' => ['eq'], 'sort' => false, 'search' => false],
	];

	it('describes the AIP-160 filter as one string with the comparators of each field', function () use ($res, $fields) {
		$params = array_column(rest_api_openapi_list_params($res, $fields), null, 'name');
		$filter = $params['filter'];

		expect(array_keys($params))->toBe(['readMask', 'filter', 'orderBy', 'pageSize', 'pageToken', 'skip']);
		expect($filter['schema'])->toBe(['type' => 'string', 'maxLength' => REST_API_FILTER_MAX_LENGTH]);
		expect($filter['description'])->toContain('`id` (int): = :*')->toContain('`status` (int): = :*')->toContain('matches any of: note')->not->toContain('`note`');
		expect($filter['example'])->toBe('id = 1');
		expect($params['orderBy']['description'])->toContain('Sortable: id.')->toContain('order_by');
		expect($params['pageSize']['schema']['default'])->toBe(50);
	});

	it('documents field names in their JSON form', function () {
		$fields = [
			'host_id'     => ['type' => 'int', 'ops' => ['eq'], 'sort' => true, 'search' => false],
			'description' => ['type' => 'string', 'ops' => ['eq'], 'sort' => true, 'search' => true],
		];
		$params = array_column(rest_api_openapi_list_params(['default_fields' => ['host_id'], 'default_sort' => 'host_id desc, description'], $fields), null, 'name');

		expect($params['filter']['description'])->toContain('`hostId` (int)')->not->toContain('host_id');
		expect($params['filter']['example'])->toBe('hostId = 1');
		expect($params['orderBy']['description'])->toContain('Sortable: hostId, description. Default: hostId desc, description');
		expect($params['readMask']['schema']['items']['enum'])->toBe(['*', 'hostId', 'description']);
	});

	it('has no filter parameter when no field can be filtered', function () use ($res) {
		$names = array_column(rest_api_openapi_list_params($res, ['id' => ['type' => 'int', 'ops' => [], 'sort' => false, 'search' => false]]), 'name');

		expect($names)->not->toContain('filter');
	});
});
