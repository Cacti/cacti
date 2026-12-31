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
 * do not change. The session reads its own choices back, also where a page
 * asks for the stored value, and one lookup of the guest account serves the
 * whole request. A signed-in user's choice is stored as before. A command line
 * script, or code that names the guest account explicitly, can still change
 * the stored guest settings, and so can an administrator in User Management.
 *
 * set_user_setting(), clear_user_setting(), read_user_setting() and the guest
 * account lookup from lib/functions.php run unchanged in this namespace,
 * where the database, the request and the page checks are stubs. The pages
 * that save a choice run their own code on top of them: the SpikeKill menu,
 * the saved graph filter, the New Graphs choices and the language selector.
 */

namespace CactiGuestSharedSettingsFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 4) . '/lib/user_setting_validation.php';

const GUEST   = 3;
const MEMBER  = 7;
const ADMIN   = 1;
const VISITOR = 9;

function db_table_exists($table, $log = true, $db_conn = false) {
	return true;
}

/* the settings_user table: an INSERT binds user, name and value, a DELETE binds name and user */
function db_execute_prepared($sql, $params = array()) {
	if (strpos($sql, 'DELETE') === 0) {
		unset($GLOBALS['guest_settings']['rows'][$params[1]][$params[0]]);
	} else {
		$GLOBALS['guest_settings']['rows'][$params[0]][$params[1]] = $params[2];
	}

	return true;
}

function db_fetch_row_prepared($sql, $params = array()) {
	[$name, $user] = $params;

	return isset($GLOBALS['guest_settings']['rows'][$user][$name]) ? array('value' => $GLOBALS['guest_settings']['rows'][$user][$name]) : array();
}

/* the user_auth lookup of get_guest_account(), which binds the guest_user setting twice */
function db_fetch_cell_prepared($sql, $params = array()) {
	$GLOBALS['guest_settings']['lookups']++;

	$accounts = array('guest' => GUEST, 'visitor' => VISITOR);

	return $accounts[$params[0]] ?? '';
}

function read_config_option($name, $force = false) {
	return $name == 'guest_user' ? $GLOBALS['guest_settings']['guest_user'] : 'default';
}

function read_user_group_setting($name, $user) {
	return false;
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['guest_settings']['request'][$name] ?? $default;
}

function get_filter_request_var($name, $filter = FILTER_VALIDATE_INT, $options = array()) {
	return get_nfilter_request_var($name);
}

function get_request_var($name, $default = '') {
	return get_nfilter_request_var($name, $default);
}

function isset_request_var($name) {
	return isset($GLOBALS['guest_settings']['request'][$name]);
}

/* the request method, the token and the Graph Settings permission belong to the page */
function csrf_require_post() {
}

function set_request_var($name, $value) {
	$GLOBALS['guest_settings']['request'][$name] = $value;
}

function kill_session_var($name) {
	unset($_SESSION[$name]);
}

function reset_user_perms($user) {
}

function raise_message($id) {
	$GLOBALS['guest_settings']['messages'][] = $id;
}

function is_view_allowed($view = 'show_tree') {
	return true;
}

function __($text) {
	return $text;
}

foreach (array('get_guest_account', 'is_guest_session_user', 'save_user_settings', 'set_user_setting', 'set_graph_config_option', 'clear_user_setting', 'read_user_setting') as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/functions.php', $function, __NAMESPACE__);
}

\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/html.php', 'html_spikekill_actions', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/html.php', 'html_spikekill_setting', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 4) . '/graphs_new.php', 'save_default_query_option', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 4) . '/graphs_new.php', 'save_user_filter', __NAMESPACE__);

/* The settings stored for one account, by name. */
function stored($user) {
	return $GLOBALS['guest_settings']['rows'][$user] ?? array();
}

/* Sign in as one account with a new session and the given request. */
function visit($user, $request = array()) {
	$_SESSION                             = array('sess_user_id' => $user);
	$GLOBALS['guest_settings']['request'] = $request;
}

/* The save action of graph_view.php. */
function save_graph_filter() {
	\cacti_fixture_source_block(dirname(__DIR__, 4) . '/graph_view.php', __NAMESPACE__, '/^case \'save\':\n(.*?)^\tbreak;\ncase \'tree\':/ms');
}

/* Save the User Settings tab of the guest account in User Management; returns the messages shown. */
function save_guest_in_user_management($as) {
	visit($as, array('save_component_graph_settings' => '1', 'id' => GUEST, 'num_columns' => '5', 'thumbnail_section_preview' => 'on'));

	$previous = $GLOBALS['settings_user'] ?? null;

	$GLOBALS['settings_user'] = array('general' => array(
		'num_columns'               => array('method' => 'drop_array', 'default' => '2', 'array' => array('2' => '2', '5' => '5')),
		'thumbnail_section_preview' => array('method' => 'checkbox'),
	));

	/* the copied function looks for user_setting_validation.php beside the copy; it is loaded above */
	set_error_handler(function ($level, $message) {
		return strpos($message, 'user_setting_validation.php') !== false;
	}, E_WARNING);

	try {
		\cacti_fixture_source_block(dirname(__DIR__, 4) . '/user_admin.php', __NAMESPACE__,
			'/^\t\} elseif \(isset_request_var\(\'save_component_graph_settings\'\)\) \{\n(.*?)^\t\} elseif /ms');
	} finally {
		restore_error_handler();

		$GLOBALS['settings_user'] = $previous;
	}

	return $GLOBALS['guest_settings']['messages'];
}

/* The lines of include/global_languages.php that store the language a visitor picks. */
function choose_language($user, $user_locale) {
	visit($user);

	\cacti_fixture_source_block(dirname(__DIR__, 4) . '/include/global_languages.php', __NAMESPACE__,
		'/save customized language setting.*?\*\/\n(.*?)^\} elseif \(!empty\(\$_SESSION\[\'sess_user_language\'\]\)/ms',
		array('user_locale' => $user_locale, 'config' => array()));
}

beforeEach(function () {
	$this->session = $_SESSION ?? null;

	$GLOBALS['guest_settings'] = array('rows' => array(), 'guest_user' => 'guest', 'request' => array(), 'lookups' => 0, 'messages' => array());
});

afterEach(function () {
	unset($GLOBALS['guest_settings']);

	if ($this->session === null) {
		unset($_SESSION);
	} else {
		$_SESSION = $this->session;
	}
});

describe('a choice made in a guest session', function () {
	it('is not stored on the shared guest account', function () {
		visit(GUEST);

		set_user_setting('default_timespan', '9');

		expect(stored(GUEST))->toBe(array())
			->and($_SESSION['sess_user_config_array'])->toBe(array('default_timespan' => '9'));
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

		set_user_setting('default_timespan', '9');
		set_user_setting('num_columns', '4');

		clear_user_setting('default_timespan');

		/* only the named choice leaves the session, and the stored value applies again */
		expect(stored(GUEST))->toBe(array('default_timespan' => '5'))
			->and($_SESSION['sess_user_config_array'])->toBe(array('num_columns' => '4'))
			->and(read_user_setting('default_timespan', 'default'))->toBe('5');
	});

	it('is read back where a page asks for the stored value', function () {
		visit(GUEST);

		set_user_setting('num_columns', '4');
		set_user_setting('default_timespan', '9');

		$GLOBALS['guest_settings']['request'] = array('action' => 'spikesave', 'setting' => 'rstddev', 'id' => '3');

		html_spikekill_actions();

		expect(html_spikekill_setting('spikekill_deviations'))->toBe('3')
			->and(html_spikekill_setting('spikekill_number'))->toBe('default')
			->and(read_user_setting('num_columns', 'default'))->toBe('4')
			->and(read_user_setting('default_timespan', 'default'))->toBe('9')
			->and(stored(GUEST))->toBe(array());

		/* the next visitor starts from the configured value */
		visit(GUEST);

		expect(html_spikekill_setting('spikekill_deviations'))->toBe('default');
	});

	it('looks the guest account up once', function () {
		/* a guest account that no earlier test has looked up */
		$GLOBALS['guest_settings']['guest_user'] = 'visitor';

		visit(VISITOR);

		foreach (array('default_timespan', 'default_timeshift', 'num_columns', 'preview_graphs_per_page', 'thumbnail_section_preview') as $name) {
			set_user_setting($name, '2');
		}

		clear_user_setting('num_columns');
		read_user_setting('default_timespan', 'default', true);

		expect($GLOBALS['guest_settings']['lookups'])->toBe(1)
			->and(stored(VISITOR))->toBe(array());
	});

	it('is not stored by the SpikeKill menu', function ($setting, $id) {
		visit(GUEST, array('action' => 'spikesave', 'setting' => $setting, 'id' => $id));

		html_spikekill_actions();

		expect(stored(GUEST))->toBe(array());
	})->with('spikekill menu choices');

	it('is not stored by the saved graph filter', function ($section) {
		visit(GUEST, array('section' => $section, 'columns' => '2', 'predefined_timespan' => '7', 'predefined_timeshift' => '7', 'graphs' => '10', 'thumbnails' => 'true'));

		save_graph_filter();

		expect(stored(GUEST))->toBe(array())
			->and(read_user_setting('default_timespan', 'default'))->toBe('7');
	})->with(array('preview', 'tree'));

	it('is not stored by the New Graphs choices', function () {
		visit(GUEST, array('query' => '4', 'item' => '12', 'rows' => '20', 'graph_type' => '-2'));

		ob_start();
		save_default_query_option();
		ob_end_clean();

		save_user_filter();

		expect(stored(GUEST))->toBe(array());
	});

	it('is not stored by User Management, which reports the failed save', function () {
		expect(save_guest_in_user_management(GUEST))->toBe(array(2))
			->and(stored(GUEST))->toBe(array());
	});

	it('is not stored by the language selector', function () {
		choose_language(GUEST, 'de-DE');

		expect(stored(GUEST))->toBe(array());
	});
})->group('security');

describe('a choice that is still stored', function () {
	it('belongs to a signed-in user', function () {
		visit(MEMBER);

		set_user_setting('default_timespan', '9');

		expect(stored(MEMBER))->toBe(array('default_timespan' => '9'))
			->and(read_user_setting('default_timespan', 'default'))->toBe('9');

		clear_user_setting('default_timespan');

		expect(stored(MEMBER))->toBe(array());
	});

	it('is made by code that names the guest account', function () {
		visit(ADMIN);

		set_user_setting('default_timespan', '5', GUEST);

		expect(stored(GUEST))->toBe(array('default_timespan' => '5'));

		clear_user_setting('default_timespan', GUEST);

		expect(stored(GUEST))->toBe(array());
	});

	it('is made for the guest account by an administrator in User Management', function () {
		expect(save_guest_in_user_management(ADMIN))->toBe(array(1))
			->and(stored(GUEST))->toBe(array('num_columns' => '5', 'thumbnail_section_preview' => 'on'))
			->and(stored(ADMIN))->toBe(array());

		/* the next visitor starts from the new default */
		visit(GUEST);

		expect(read_user_setting('num_columns', 'default'))->toBe('5');
	});

	it('is made for the guest account by a command line script', function () {
		unset($_SESSION);

		set_user_setting('default_timespan', '5', GUEST);

		expect(stored(GUEST))->toBe(array('default_timespan' => '5'));
	});

	it('is made by a signed-in user while no guest account is set', function () {
		$GLOBALS['guest_settings']['guest_user'] = '';

		visit(GUEST);

		set_user_setting('default_timespan', '9');

		expect(stored(GUEST))->toBe(array('default_timespan' => '9'));
	});

	it('is read from the database by a forced read of a signed-in user', function () {
		visit(MEMBER);

		set_user_setting('num_columns', '4');

		$_SESSION['sess_user_config_array']['num_columns'] = 'not stored';

		expect(read_user_setting('num_columns', 'default', true))->toBe('4');
	});

	it('is saved by the SpikeKill menu for a signed-in user', function ($setting, $id, $name) {
		visit(MEMBER, array('action' => 'spikesave', 'setting' => $setting, 'id' => $id));

		html_spikekill_actions();

		expect(stored(MEMBER))->toBe(array($name => $id));
	})->with('spikekill menu choices');

	it('is saved by the graph filter for a signed-in user', function () {
		visit(MEMBER, array('section' => 'preview', 'columns' => '2', 'predefined_timespan' => '7', 'predefined_timeshift' => '7', 'graphs' => '10', 'thumbnails' => 'true'));

		save_graph_filter();

		expect(stored(MEMBER))->toBe(array(
			'default_timespan'          => '7',
			'default_timeshift'         => '7',
			'num_columns'               => '2',
			'preview_graphs_per_page'   => '10',
			'thumbnail_section_preview' => 'on',
		));
	});

	it('is saved by the New Graphs choices and the language selector for a signed-in user', function () {
		visit(MEMBER, array('query' => '4', 'item' => '12', 'rows' => '20', 'graph_type' => '-2'));

		ob_start();
		save_default_query_option();
		ob_end_clean();

		save_user_filter();

		expect(stored(MEMBER))->toBe(array('default_sgg_4' => '12', 'num_rows_table' => '20', 'graph_type' => '-2'));

		choose_language(MEMBER, 'de-DE');

		expect(stored(MEMBER))->toContain('de-DE');
	});
});

dataset('spikekill menu choices', array(
	'method'     => array('ravgnan', 'last', 'spikekill_avgnan'),
	'deviations' => array('rstddev', '3', 'spikekill_deviations'),
	'outliers'   => array('rvarout', '4', 'spikekill_outliers'),
	'percent'    => array('rvarpct', '500', 'spikekill_percent'),
	'kills'      => array('rkills', '5', 'spikekill_number'),
));
