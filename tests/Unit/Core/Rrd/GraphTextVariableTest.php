<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Graph text may hold several variables and can be searched for them more than
 * once. A value that replaces a variable is plain text, whatever it contains.
 */

require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 4) . '/lib/variables.php';
require_once dirname(__DIR__, 4) . '/lib/rrd.php';

beforeEach(function () {
	$this->placeholderSessions = $GLOBALS['database_sessions'] ?? [];
	$key                       = $GLOBALS['database_hostname'] . ':' . $GLOBALS['database_port'] . ':' . $GLOBALS['database_default'];
	$database                  = new class extends FakeMySQLPDO {
		public function prepare(string $query, array $options = []): PDOStatement|false {
			return parent::prepare(str_replace('SQL_NO_CACHE', '', $query), $options);
		}
	};
	$GLOBALS['database_sessions'][$key] = $database;

	$database->exec('CREATE TABLE host (id INTEGER, poller_id INTEGER, site_id INTEGER, hostname TEXT, description TEXT, notes TEXT, location TEXT, polling_time TEXT, avg_time TEXT, cur_time TEXT, availability TEXT, snmp_community TEXT, snmp_version TEXT, snmp_username TEXT, snmp_password TEXT, snmp_auth_protocol TEXT, snmp_priv_passphrase TEXT, snmp_priv_protocol TEXT, snmp_context TEXT, snmp_engine_id TEXT, snmp_port TEXT, snmp_timeout TEXT, snmp_sysDescr TEXT, snmp_sysObjectID TEXT, snmp_sysContact TEXT, snmp_sysLocation TEXT, snmp_sysName TEXT, snmp_sysUpTimeInstance TEXT, ping_retries TEXT, max_oids TEXT, external_id TEXT)');
	$database->exec('CREATE TABLE data_local (id INTEGER, host_id INTEGER)');
	$database->exec('CREATE TABLE poller (id INTEGER, disabled TEXT, name TEXT, notes TEXT, status INTEGER, log_level INTEGER, timezone TEXT, hostname TEXT,
		dbdefault TEXT, dbhost TEXT, dbuser TEXT, dbpass TEXT, dbport INTEGER, dbretries INTEGER, dbssl TEXT, dbsslkey TEXT, dbsslcert TEXT, dbsslca TEXT, dbsslcapath TEXT, dbsslverifyservercert TEXT,
		total_time REAL, max_time REAL, min_time REAL, avg_time REAL, total_polls INTEGER, processes INTEGER, threads INTEGER, sync_interval INTEGER, devices INTEGER,
		snmp INTEGER, script INTEGER, server INTEGER, last_update TEXT, last_status TEXT, last_sync TEXT, requires_sync TEXT, added_later TEXT)');
	$database->exec('CREATE TABLE sites (id INTEGER, name TEXT, city TEXT, notes TEXT)');
	$database->exec('CREATE TABLE host_snmp_cache (host_id INTEGER, snmp_query_id INTEGER, snmp_index TEXT, field_name TEXT, field_value TEXT)');
	$database->exec('CREATE TABLE data_template_data (id INTEGER, local_data_id INTEGER)');
	$database->exec('CREATE TABLE data_input_fields (id INTEGER, data_name TEXT, input_output TEXT, type_code TEXT)');
	$database->exec('CREATE TABLE data_input_data (data_input_field_id INTEGER, data_template_data_id INTEGER, value TEXT)');

	$database->exec('INSERT INTO host (id, poller_id, site_id, description, snmp_sysUpTimeInstance) VALUES (1, 2, 3, \'Router |query_ifDescr| |host_id|\', \'0\')');
	$database->exec('INSERT INTO data_local VALUES (10, 1)');
	$database->exec("INSERT INTO poller (id, name, notes, hostname, threads, dbdefault, dbhost, dbuser, dbpass, dbport, dbsslkey, added_later)
		VALUES (2, 'East |poller_hostname|', NULL, 'east.example', 4, 'db-value', 'db-value', 'db-value', 'db-value', 3306, 'db-value', 'later-value')");
	$database->exec("INSERT INTO sites VALUES (3, 'Site |site_city|', 'Paris', NULL)");
	$database->exec("INSERT INTO host_snmp_cache VALUES (1, 1, '1', 'ifAlias', 'Uplink |query_ifDescr| |input_label| |poller_name|'), (1, 1, '1', 'ifDescr', 'eth0')");
	$database->exec('INSERT INTO data_template_data VALUES (20, 10)');
	$database->exec("INSERT INTO data_input_fields VALUES (30, 'label', 'in', ''), (31, 'other', 'in', NULL), (32, 'snmp_community', 'in', ''), (33, 'renamed', 'in', 'snmp_password')");
	$database->exec("INSERT INTO data_input_data VALUES (30, 20, 'Label |input_other| |site_name|'), (31, 20, 'Other'), (32, 20, 'secret-value'), (33, 20, 'secret-value')");

	$this->graph = ['host_id' => 0, 'local_graph_id' => 5];
	$this->item  = ['local_data_id' => 10, 'data_source_host_id' => 1, 'snmp_query_id' => 1, 'snmp_index' => '1'];
});

afterEach(function () {
	$GLOBALS['database_sessions'] = $this->placeholderSessions;
});

test('each collector column is either offered to graph text or left alone', function (array $graph, int $localDataId) {
	expect(substitute_poller_data('|poller_id| |poller_hostname| |poller_threads|', $graph, $localDataId))->toBe('2 east.example 4');

	foreach (['dbdefault', 'dbhost', 'dbuser', 'dbpass', 'dbport', 'dbretries', 'dbssl', 'dbsslkey', 'dbsslcert', 'dbsslca', 'dbsslcapath', 'dbsslverifyservercert', 'added_later'] as $column) {
		expect(substitute_poller_data('|poller_' . $column . '|', $graph, $localDataId))->toBe('|poller_' . $column . '|');
	}
})->with([
	'by device'      => [['local_graph_id' => 5, 'host_id' => 1], 0],
	'by data source' => [[], 10],
]);

test('a collector column without a value leaves empty text', function () {
	expect(substitute_poller_data('[|poller_notes|]', [], 10))->toBe('[]');
});

test('a value stays text in the helper that inserts it', function () {
	expect(substitute_poller_data('|poller_name|', [], 10))->toBe('East poller_hostname|')
		->and(substitute_site_data('|site_name|', [], 10))->toBe('Site site_city|')
		->and(substitute_site_data('|site_name|', ['local_graph_id' => 5, 'host_id' => 1], 0))->toBe('Site site_city|')
		->and(substitute_data_input_data('|input_label|', [], 10, 0, true))->toBe('Label input_other| site_name|')
		->and(substitute_snmp_query_data('|query_ifAlias|', 1, 1, '1'))->toBe('Uplink query_ifDescr| input_label| poller_name|')
		->and(substitute_host_data('|host_description|', '|', '|', 1))->toBe('Router query_ifDescr| host_id|');
});

test('graph text is the same however often it is searched', function () {
	$text     = '|host_description| / |query_ifAlias| / |input_label| / |poller_name| / |site_name| / |query_ifDescr|';
	$expected = 'Router query_ifDescr| host_id| / Uplink query_ifDescr| input_label| poller_name| / Label input_other| site_name| / East poller_hostname| / Site site_city| / eth0';
	$once     = rrd_substitute_host_query_data($text, $this->graph, $this->item);

	expect($once)->toBe($expected)
		->and(rrd_substitute_host_query_data($once, $this->graph, $this->item))->toBe($expected);
});

test('a title still resolves a device variable in an input value', function () {
	expect(substitute_data_input_data('|input_label|', [], 10))->toBe('Label input_other| |site_name|');
});

test('other graph text behaves as before', function (string $text, string $expected) {
	expect(rrd_substitute_host_query_data($text, $this->graph, $this->item))->toBe($expected);
})->with([
	'repeated and adjacent'             => ['|query_ifDescr||query_ifDescr| |query_IFDESCR|', 'eth0eth0 eth0'],
	'unknown'                           => ['|query_unknown| |site_unknown| 5|6', '|query_unknown| |site_unknown| 5|6'],
	'unfinished, then a known variable' => ['|host_x and |query_ifDescr| |query_', '|host_x and eth0 |query_'],
]);

test('an input value with a length limit is shortened', function () {
	expect(substitute_data_input_data('|input_label|', [], 10, 5))->toBe('Label');
});

test('only the start of a variable is removed from a value', function (string $value, string $expected) {
	expect(plain_variable_value($value))->toBe($expected);
})->with([
	'plain text'       => ['Uplink a|b | c', 'Uplink a|b | c'],
	'repeated pipes'   => ['||host_id|', 'host_id|'],
	'any case'         => ['|HOST_id| |Query_x|', 'HOST_id| Query_x|'],
	'not a variable'   => ['|hostname| |95:bits:0:max:2|', '|hostname| |95:bits:0:max:2|'],
	'invalid encoding' => ["\xff|host_id|", "\xffhost_id|"],
]);

test('script arguments receive device values as they were entered', function () {
	$GLOBALS['database_sessions'][array_key_last($GLOBALS['database_sessions'])]->exec("UPDATE host SET snmp_community = 'a|host_b'");

	expect(substitute_host_data('|host_snmp_community|', '|', '|', 1, true))->toBe('a|host_b')
		->and(substitute_host_data('|host_description|', '|', '|', 1, true))->toBe('Router |query_ifDescr| |host_id|')
		->and((string) file_get_contents(dirname(__DIR__, 4) . '/lib/data_query.php'))->toContain("substitute_host_data(\$part, '|', '|', \$host_id, true)");
});

test('comments and horizontal rules use the text that is already resolved', function () {
	$source = (string) file_get_contents(dirname(__DIR__, 4) . '/lib/rrd.php');

	expect($source)->not->toMatch('/(?:rrdtool_resolve_graph_text|rrd_substitute_host_query_data)\(\$graph_variables\[\'(?:text_format|value)\'\]/');
});

test('neighbouring values cannot form a credential variable', function () {
	$GLOBALS['database_sessions'][array_key_last($GLOBALS['database_sessions'])]->exec("INSERT INTO host_snmp_cache VALUES (1, 1, '1', 'left', 'A |'), (1, 1, '1', 'right', 'input_snmp_community|')");

	expect(rrd_substitute_host_query_data('|query_left||query_right|', $this->graph, $this->item))->not->toContain('secret-value')
		->and(substitute_data_input_data('|input_SNMP_community|', [], 10))->toBe('|input_SNMP_community|')
		->and(substitute_data_input_data('|input_renamed|', [], 10))->toBe('|input_renamed|');
});

test('credential variables are removed from visible text', function () {
	expect(strip_credential_variables('[|input_snmp_community|] [|INPUT_SNMP_PASSWORD|] [|host_snmp_community|] |input_label|'))->toBe('[] [] [] |input_label|');

	$functions = (string) file_get_contents(dirname(__DIR__, 4) . '/lib/functions.php');

	expect($functions)->toContain("substitute_data_input_data(strip_credential_variables(\$data['name']), [], \$local_data_id)")
		->toContain("substitute_data_input_data(strip_credential_variables(\$graph['title']), \$graph, 0)");
});
