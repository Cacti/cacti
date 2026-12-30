<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Every anonymous visitor uses the one guest account, so a choice made in a
 * guest session stays in that session and the settings stored for the account
 * do not change. A signed-in user's choice is stored as before, and so is a
 * change that an administrator or a command line script makes to the guest
 * account.
 *
 * The settings are stored in an in-memory SQLite database installed as the
 * default connection. db_table_exists() remembers the answer it gave before
 * that database existed, so set_user_setting(), clear_user_setting() and
 * read_user_setting() also run as unchanged copies with that one check
 * answered. A guest session ends before the check, so the functions of
 * lib/functions.php run in place for it. The pages that save a choice run
 * their own code on top of the copies: the SpikeKill menu, the saved graph
 * filter, the New Graphs choices and the language selector.
 */

namespace CactiGuestSharedSettingsFixture;

require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 4) . '/lib/auth.php';
require_once dirname(__DIR__, 4) . '/lib/html_graph.php';

const GUEST  = 9203;
const MEMBER = 9207;
const ADMIN  = 9201;

// the request method and token checks belong to the page, not to the stored settings
function csrf_require_post() : void {
}

// db_table_exists() remembers the answer it gave before this database was installed
function db_table_exists(string $table) : bool {
	return true;
}

foreach (['set_user_setting', 'clear_user_setting', 'read_user_setting'] as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/functions.php', $function, __NAMESPACE__);
}

\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/html_graph.php', 'html_save_graph_settings', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/html.php', 'html_spikekill_actions', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 4) . '/graphs_new.php', 'save_default_query_option', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 4) . '/graphs_new.php', 'save_user_filter', __NAMESPACE__);

/**
 * The settings stored for one account, by name.
 *
 * @return array<string, string>
 */
function stored(int $user) : array {
	return array_column(db_fetch_assoc_prepared('SELECT name, value FROM settings_user WHERE user_id = ? ORDER BY name', [$user]), 'value', 'name');
}

/**
 * Sign in as one account with a new session and the given request.
 *
 * @param array<string, string> $request
 */
function visit(int $user, array $request = []) : void {
	global $_CACTI_REQUEST;

	$_SESSION       = [SESS_USER_ID => $user];
	$_CACTI_REQUEST = [];
	$_REQUEST       = [];
	$_POST          = [];
	$_GET           = [];

	foreach ($request as $name => $value) {
		srv($name, $value);
	}
}

// The lines of include/global_languages.php that store the language a visitor picks.
function choose_language(int $user, string $user_locale) : void {
	$file   = dirname(__DIR__, 4) . '/include/global_languages.php';
	$range  = \cacti_fixture_source_range($file, '/save customized language setting/', '/^\} elseif \(!empty\(\$_SESSION\[\'sess_user_language\'\]\)/');
	$config = [];

	visit($user);

	$slice = \cacti_fixture_source_lines($file, [[$range[0], $range[1] - 1]], __NAMESPACE__);

	try {
		require $slice;
	} finally {
		unlink($slice);
	}
}

beforeEach(function () {
	global $database_sessions, $database_hostname, $database_port, $database_default, $config, $_CACTI_REQUEST, $item_rows;

	$this->saved = [$database_sessions, $database_hostname, $database_port, $database_default, $config, $_SESSION ?? null, $_CACTI_REQUEST ?? [], $_REQUEST, $_POST, $_GET, $item_rows ?? null];

	// the page sizes the saved graph filter accepts
	$item_rows = [10 => '10', 20 => '20'];

	static $conn = null;

	// one connection for the file, so the per-connection table cache stays valid
	if ($conn === null) {
		$conn = new \FakeMySQLPDO();

		foreach ([
			'CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, graph_settings TEXT, locked TEXT DEFAULT \'\', enabled TEXT DEFAULT \'on\')',
			'CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT, graph_settings TEXT)',
			'CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)',
			'CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT, PRIMARY KEY (user_id, name))',
			'CREATE TABLE settings_user_group (group_id INTEGER, name TEXT, value TEXT)',
			'CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)',
			'INSERT INTO user_auth (id, username, graph_settings) VALUES (' . GUEST . ", 'guest', 'on'), (" . MEMBER . ", 'member', 'on'), (" . ADMIN . ", 'admin', 'on')",
		] as $sql) {
			$conn->exec($sql);
		}
	}

	$conn->exec('DELETE FROM settings_user');

	$database_hostname                                                        = 'guest-shared-settings';
	$database_port                                                            = '0';
	$database_default                                                         = 'unit_test_db';
	$database_sessions["$database_hostname:$database_port:$database_default"] = $conn;

	$config[OPTIONS_CLI]['guest_user'] = 'guest';
});

afterEach(function () {
	global $database_sessions, $database_hostname, $database_port, $database_default, $config, $_CACTI_REQUEST, $item_rows;

	[$database_sessions, $database_hostname, $database_port, $database_default, $config, $session, $_CACTI_REQUEST, $_REQUEST, $_POST, $_GET, $item_rows] = $this->saved;

	if ($session === null) {
		unset($_SESSION);
	} else {
		$_SESSION = $session;
	}
});

describe('a choice made in a guest session', function () {
	it('is not stored on the shared guest account', function () {
		visit(GUEST);

		set_user_setting('default_timespan', '9');
		\set_user_setting('default_timeshift', '3');

		expect(stored(GUEST))->toBe([])
			->and($_SESSION[OPTIONS_USER])->toBe(['default_timespan' => '9', 'default_timeshift' => '3']);
	});

	it('stays in that session and does not reach the next visitor', function () {
		visit(GUEST);

		set_user_setting('default_timespan', '9');

		expect(read_user_setting('default_timespan', 'default'))->toBe('9');

		visit(GUEST);

		expect(read_user_setting('default_timespan', 'default'))->toBe('default');
	});

	it('does not remove a setting stored on the shared guest account', function () {
		visit(ADMIN);

		set_user_setting('default_timespan', '5', GUEST);

		visit(GUEST);

		expect(read_user_setting('default_timespan', 'default'))->toBe('5');

		clear_user_setting('default_timespan');
		\clear_user_setting('default_timespan');

		expect(stored(GUEST))->toBe(['default_timespan' => '5'])
			->and(isset($_SESSION[OPTIONS_USER]))->toBeFalse();
	});

	it('is not stored by the SpikeKill menu', function (string $setting, string $id) {
		visit(GUEST, ['action' => 'spikesave', 'setting' => $setting, 'id' => $id]);

		html_spikekill_actions();

		expect(stored(GUEST))->toBe([]);
	})->with('spikekill menu choices');

	it('is not stored by the saved graph filter', function (string $section) {
		visit(GUEST, ['section' => $section, 'columns' => '2', 'predefined_timespan' => '7', 'predefined_timeshift' => '7', 'graphs' => '10', 'thumbnails' => 'true', 'business_hours' => 'true']);

		html_save_graph_settings();

		expect(stored(GUEST))->toBe([])
			->and(read_user_setting('default_timespan', 'default'))->toBe(7);
	})->with(['preview', 'tree']);

	it('is not stored by the New Graphs choices', function () {
		visit(GUEST, ['query' => '4', 'item' => '12', 'rows' => '20', 'graph_type' => '-2']);

		ob_start();
		save_default_query_option();
		ob_end_clean();

		save_user_filter();

		expect(stored(GUEST))->toBe([]);
	});

	it('is not stored by the language selector', function () {
		choose_language(GUEST, 'de-DE');

		expect(stored(GUEST))->toBe([]);
	});
})->group('security');

describe('a choice that is still stored', function () {
	it('belongs to a signed-in user', function () {
		visit(MEMBER);

		set_user_setting('default_timespan', '9');

		expect(stored(MEMBER))->toBe(['default_timespan' => '9'])
			->and(read_user_setting('default_timespan', 'default'))->toBe('9');

		clear_user_setting('default_timespan');

		expect(stored(MEMBER))->toBe([]);
	});

	it('is made for the guest account by an administrator', function () {
		visit(ADMIN);

		set_user_setting('default_timespan', '5', GUEST);

		expect(stored(GUEST))->toBe(['default_timespan' => '5']);

		clear_user_setting('default_timespan', GUEST);

		expect(stored(GUEST))->toBe([]);
	});

	it('is made for the guest account without a session', function () {
		$_SESSION = [];

		set_user_setting('default_timespan', '5', GUEST);

		expect(stored(GUEST))->toBe(['default_timespan' => '5']);
	});

	it('is made by a signed-in user while no guest account is set', function () {
		global $config;

		$config[OPTIONS_CLI]['guest_user'] = '';

		visit(GUEST);

		set_user_setting('default_timespan', '9');

		expect(stored(GUEST))->toBe(['default_timespan' => '9']);
	});

	it('is saved by the SpikeKill menu for a signed-in user', function (string $setting, string $id, string $name) {
		visit(MEMBER, ['action' => 'spikesave', 'setting' => $setting, 'id' => $id]);

		html_spikekill_actions();

		expect(stored(MEMBER))->toBe([$name => $id]);
	})->with('spikekill menu choices');

	it('is saved by the graph filter for a signed-in user', function () {
		visit(MEMBER, ['section' => 'preview', 'columns' => '2', 'predefined_timespan' => '7', 'predefined_timeshift' => '7', 'graphs' => '10', 'thumbnails' => 'true', 'business_hours' => 'true']);

		html_save_graph_settings();

		expect(stored(MEMBER))->toBe([
			'default_timeshift'         => '7',
			'default_timespan'          => '7',
			'num_columns'               => '2',
			'preview_graphs_per_page'   => '10',
			'show_business_hours'       => 'on',
			'thumbnail_section_preview' => 'on',
		]);
	});

	it('is saved by the New Graphs choices and the language selector for a signed-in user', function () {
		visit(MEMBER, ['query' => '4', 'item' => '12', 'rows' => '20', 'graph_type' => '-2']);

		ob_start();
		save_default_query_option();
		ob_end_clean();

		save_user_filter();

		expect(stored(MEMBER))->toBe(['default_sgg_4' => '12', 'graph_type' => '-2', 'num_rows_table' => '20']);

		choose_language(MEMBER, 'de-DE');

		expect(stored(MEMBER))->toContain('de-DE');
	});
});

dataset('spikekill menu choices', [
	'method'      => ['ravgnan', 'last', 'spikekill_avgnan'],
	'deviations'  => ['rstddev', '3', 'spikekill_deviations'],
	'kills'       => ['rkills', '5', 'spikekill_number'],
	'max outlier' => ['rabsmax', '100', 'spikekill_absmax'],
]);
