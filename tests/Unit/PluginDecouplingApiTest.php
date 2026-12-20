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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 |                                                                         |
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once CACTI_PATH_LIBRARY . '/plugin_api.php';

describe('core plugin decoupling APIs', function () {
	beforeEach(function () {
		cacti_plugin_event_reset();
		cacti_registered_query_dirs(null, null, true);
	});

	it('exposes core capability negotiation', function () {
		expect(cacti_supports('device_dataset'))->toBeTrue()
			->and(cacti_supports('safe_process'))->toBeTrue()
			->and(cacti_supports('event_bus'))->toBeTrue()
			->and(cacti_supports('unknown_capability'))->toBeFalse();
	});

	it('builds parameterized device dataset queries without raw SQL concatenation', function () {
		$q = cacti_device_dataset_query(5, [
			'site_id'      => 3,
			'poller_id'    => 2,
			'status'       => 3,
			'enabled_only' => true,
			'host_ids'     => [10, 11],
			'limit'        => 25,
			'offset'       => 50,
		]);

		expect($q['user_id'])->toBe(5)
			->and($q['sql'])->toContain('h.id IN (?, ?)')
			->and($q['sql'])->toContain('h.site_id = ?')
			->and($q['sql'])->toContain('h.poller_id = ?')
			->and($q['sql'])->toContain('h.status = ?')
			->and($q['sql'])->toContain('LIMIT 25 OFFSET 50')
			->and($q['params'])->toBe([10, 11, 3, 2, 3]);
	});

	it('validates argv-only process commands and rejects NUL bytes and non-scalars', function () {
		$ok = cacti_plugin_process_command('/usr/bin/php', ['-q', 'script.php']);
		expect($ok['ok'])->toBeTrue()
			->and($ok['args'])->toBe(['-q', 'script.php']);

		expect(cacti_plugin_process_command('', ['-q'])['ok'])->toBeFalse()
			->and(cacti_plugin_process_command('/usr/bin/php', ["bad\0arg"])['ok'])->toBeFalse()
			->and(cacti_plugin_process_command('/usr/bin/php', [['nested']])['ok'])->toBeFalse();
	});

	it('validates sql_save results, theme tokens, and escaped status pills', function () {
		expect(cacti_sql_save_ok(42))->toBeTrue()
			->and(cacti_sql_save_ok(0))->toBeTrue()
			->and(cacti_sql_save_ok(false))->toBeFalse()
			->and(cacti_sql_save_ok(null))->toBeFalse();

		$tokens = cacti_theme_tokens();
		expect($tokens)->toHaveKeys(['up', 'down', 'recovering', 'disabled']);

		$pill = cacti_status_pill('<script>alert(1)</script>', 'down', 'bad "quote"');
		expect($pill)->toContain('deviceDown')
			->and($pill)->not->toContain('<script>')
			->and($pill)->toContain('&lt;script&gt;');
	});

	it('registers plugin query directories and dispatches inter-plugin events', function () {
		expect(cacti_register_query_dir('bad', '/nonexistent/dir/xyz'))->toBeFalse()
			->and(cacti_register_query_dir('bad_nul', "/tmp\0evil"))->toBeFalse()
			->and(cacti_register_query_dir('core_tests', __DIR__))->toBeTrue()
			->and(cacti_registered_query_dirs())->toHaveKey('core_tests');

		cacti_plugin_event_subscribe('thold.breach', fn (array $p): string => 'seen:' . ($p['id'] ?? 0));
		$res = cacti_plugin_event_emit('thold.breach', ['id' => 99]);

		expect($res)->toBe(['seen:99']);
	});

	it('provides shared PluginTestStubs and canonical CSS tokens', function () {
		require_once dirname(__DIR__) . '/Helpers/PluginTestStubs.php';

		Cacti\Tests\Helpers\PluginTestStubs::reset();
		Cacti\Tests\Helpers\PluginTestStubs::willReturn('db_fetch_cell', 42);

		expect(Cacti\Tests\Helpers\PluginTestStubs::record('db_fetch_cell', 'SELECT 1'))->toBe(42)
			->and(Cacti\Tests\Helpers\PluginTestStubs::callsTo('db_fetch_cell'))->toHaveCount(1)
			->and(is_file(dirname(__DIR__, 2) . '/include/css/cacti-tokens.css'))->toBeTrue();
	});

	it('exposes namespaced Cacti\Plugin\PluginApi entry points', function () {
		expect(Cacti\Plugin\PluginApi::supports('device_dataset'))->toBeTrue()
			->and(Cacti\Plugin\PluginApi::supports('unknown_capability'))->toBeFalse();

		$pill = Cacti\Plugin\PluginApi::statusPill('<b>up</b>', 'up', 'ok');
		expect($pill)->toContain('deviceUp')
			->and($pill)->toContain('&lt;b&gt;up&lt;/b&gt;');

		Cacti\Plugin\PluginApi::subscribe('ns.event', fn (array $p): string => 'ns:' . ($p['v'] ?? ''));
		expect(Cacti\Plugin\PluginApi::emit('ns.event', ['v' => 'ok']))->toBe(['ns:ok']);
	});
});
