<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 3) . '/include/global.php';

beforeEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	$this->config        = $config;
	$this->session       = $_SESSION ?? [];
	$this->cookie        = $_COOKIE;
	$this->zone          = [ini_get('date.timezone'), getenv('TZ')];
	$this->timespans     = $GLOBALS['timespans'] ?? null;
	$this->connectionKey = "$database_hostname:$database_port:$database_default";
	$this->previous      = $database_sessions[$this->connectionKey] ?? null;
	$this->db            = new FakeMySQLPDO();

	$database_sessions[$this->connectionKey] = $this->db;

	$config[OPTIONS_CLI]['log_validation'] = '';
});

afterEach(function () {
	global $config, $database_sessions;

	$config               = $this->config;
	$_SESSION             = $this->session;
	$_COOKIE              = $this->cookie;
	$GLOBALS['timespans'] = $this->timespans;

	ini_set('date.timezone', $this->zone[0]);
	putenv($this->zone[1] === false ? 'TZ' : 'TZ=' . $this->zone[1]);

	if ($this->previous === null) {
		unset($database_sessions[$this->connectionKey]);
	} else {
		$database_sessions[$this->connectionKey] = $this->previous;
	}
});

test('title_trim measures the limit in characters', function () {
	expect(title_trim('Größe über', 10))->toBe('Größe über')
		->and(title_trim('Größe über', 5))->toBe('Größe...');
});

test('padleft repeats any pad up to the minimum length', function (string $pad, string $value, int $min, string $expected) {
	expect(padleft($pad, $value, $min))->toBe($expected);
})->with([
	['0', '5', 2, '05'],
	['0', '5', 4, '0005'],
	['x', '5', 3, 'xx5'],
	[' ', '', 2, '  '],
	['0', '12', 2, '12'],
	['', '5', 3, '5'],
]);

test('percentiles of an empty list are false', function () {
	expect(calculate_percentiles([]))->toBeFalse()
		->and(calculate_percentiles([], 95, true))->toBeFalse()
		->and(calculate_percentiles([1, 2, 3], 50))->toEqual(2);
});

test('a timespan below the shortest one uses the shortest one', function () {
	$GLOBALS['timespans'] = [3600 => 'Hour', 86400 => 'Day', 604800 => 'Week'];

	expect(get_nearest_timespan(600))->toBe(3600)
		->and(get_nearest_timespan(3600))->toBe(3600)
		->and(get_nearest_timespan(90000))->toBe(86400)
		->and(get_nearest_timespan(9999999))->toBe(604800);
});

test('get_last_line returns the last line once', function (string $content, string $expected) {
	$file = tempnam(sys_get_temp_dir(), 'cacti-last-');
	file_put_contents($file, $content);

	try {
		expect(get_last_line($file))->toBe($expected);
	} finally {
		unlink($file);
	}
})->with([
	'newline at the end' => ["first\nlast\n", 'last'],
	'no newline'         => ["first\nlast", 'last'],
	'one line'           => ['only', 'only'],
	'blank lines after'  => ["first\r\nlast\r\n\r\n", 'last'],
	'only newlines'      => ["\n\n", ''],
	'empty'              => ['', ''],
]);

test('cacti_pton rejects a netmask outside the address length', function () {
	expect(cacti_pton('192.0.2.1/-1'))->toBeFalse()
		->and(cacti_pton('192.0.2.1/33'))->toBeFalse()
		->and(cacti_pton('192.0.2.1/24')['subnet'])->toBe("\xff\xff\xff\x00");
});

test('get_sequence returns zero for an item that does not exist', function () {
	$this->db->exec('CREATE TABLE vdef_items (id INTEGER PRIMARY KEY, vdef_id INTEGER, sequence INTEGER)');
	$this->db->exec('INSERT INTO vdef_items VALUES (4, 1, 2)');

	expect(get_sequence(4, 'sequence', 'vdef_items', 'vdef_id=1'))->toBe(2)
		->and(get_sequence(0, 'sequence', 'vdef_items', 'vdef_id=1'))->toBe(3)
		->and(get_sequence(99, 'sequence', 'vdef_items', 'vdef_id=1'))->toBe(0);
});

test('a browser time zone that is not an offset is ignored', function (string $cookie) {
	global $config;

	$config[OPTIONS_CLI]['client_timezone_support'] = '1';
	$_SESSION                                       = [SESS_USER_ID => 1, OPTIONS_USER => ['client_timezone_support' => '1']];
	$_COOKIE['CactiTimeZone']                       = $cookie;

	cacti_time_zone_set();

	expect($_SESSION)->not->toHaveKey(SESS_BROWSER_PHP_TZ)->and(ini_get('date.timezone'))->toBe($this->zone[0]);

	$_COOKIE['CactiTimeZone'] = '330';
	cacti_time_zone_set();
	expect($_SESSION[SESS_BROWSER_PHP_TZ])->toBe('Asia/Kolkata');
})->with(['', 'abc', '1e999', '99999']);

test('a list posted for a field with a pattern fails validation', function () {
	$_SESSION = [];

	expect(form_input_validate(['12'], 'latitude', '^[0-9]+$', true))->toBe(['12']);
	expect($_SESSION[SESS_ERROR_FIELDS])->toHaveKey('latitude')
		->and($_SESSION[SESS_FIELD_VALUES]['latitude'])->toBe('')
		->and(is_error_message())->toBeTrue();

	// Fields without a pattern, such as multiple selections, still accept a list
	$_SESSION = [];
	expect(form_input_validate(['12'], 'hosts', '', true))->toBe(['12']);
	expect($_SESSION)->not->toHaveKey(SESS_ERROR_FIELDS)
		->and($_SESSION[SESS_FIELD_VALUES]['hosts'])->toBe(['12']);

	expect(form_input_validate('12', 'latitude', '^[0-9]+$', true))->toBe('12');
	expect($_SESSION)->not->toHaveKey(SESS_ERROR_FIELDS);
});

describe('data source paths', function () {
	beforeEach(function () {
		$this->db->exec('CREATE TABLE host (id INTEGER, description TEXT)');
		$this->db->exec('CREATE TABLE data_local (id INTEGER, host_id INTEGER, snmp_query_id INTEGER)');
		$this->db->exec('CREATE TABLE data_template_data (local_data_id INTEGER, name TEXT, data_source_path TEXT)');
		$this->db->exec("INSERT INTO host VALUES (205, 'router')");
		$this->db->exec('INSERT INTO data_local VALUES (900001, 205, 0)');
	});

	test('the stored and the expanded path are kept apart', function () {
		$this->db->exec("INSERT INTO data_template_data VALUES (900002, 'Traffic', '<path_rra>/a.rrd')");

		expect(get_data_source_path(900002, false))->toBe('<path_rra>/a.rrd')
			->and(get_data_source_path(900002, true))->toBe(CACTI_PATH_RRA . '/a.rrd')
			->and(get_data_source_path(900002, false))->toBe('<path_rra>/a.rrd');

		// Both answers come from the cache once they have been read
		$this->db->exec('DELETE FROM data_template_data');
		expect(get_data_source_path(900002, true))->toBe(CACTI_PATH_RRA . '/a.rrd');
	});

	test('the number of hash directories is a whole number', function (string $setting, int $directory) {
		global $config;

		// generate_data_source_path() keeps the layout for the process, so each value runs in a slice
		$config[OPTIONS_CLI]['extended_paths']        = 'on';
		$config[OPTIONS_CLI]['extended_paths_type']   = 'hash_device';
		$config[OPTIONS_CLI]['extended_paths_hashes'] = $setting;

		$namespace = 'HashDirectory' . bin2hex(random_bytes(4));
		cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/functions.php', 'generate_data_source_path', $namespace);

		expect(($namespace . '\generate_data_source_path')(900001))->toBe("<path_rra>/$directory/205/900001.rrd");
	})->with([['0.5', 5], ['2.5', 1], ['20', 5], ['0', 5], ['-3', 5], ['many', 5], ['', 5]]);
});
