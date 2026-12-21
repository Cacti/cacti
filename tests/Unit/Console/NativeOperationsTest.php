<?php

declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

use Cacti\Console\Command\MaintenanceFixture as DB;
use Cacti\Console\Testing\ConsoleTester;
use Cacti\Console\Testing\TestRun;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../Helpers/NativeCommands.php';

require_once dirname(__DIR__, 2) . '/fixtures/Console/IsolatedBootstrap.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NativeOperationsTest extends TestCase {
	private ConsoleTester $tester;

	protected function setUp(): void {
		parent::setUp();
		require_once dirname(__DIR__, 2) . '/fixtures/Console/NativeOperationsFixture.php';
		$this->tester = native_console_tester(dirname(__DIR__, 3));
	}

	private function command(int $status, string ...$words): TestRun {
		$run = $this->tester->run(array_values($words));
		self::assertSame($status, $run->status, implode(' ', $words) . "\n" . $run->errors . $run->output);

		return $run;
	}

	private function poller(int $id): void {
		define('Cacti\Console\Command\POLLER_ID', $id);
	}

	public function testAnalyze(): void {
		$this->poller(2);
		// a dotted name is one table, not a database and a table, so it is skipped too
		DB::$rows = ['SHOW TABLES' => [['table' => 'host'], ['table' => 'invalid name'], ['table' => 'cacti.host']]];
		$run      = $this->command(0, 'database:analyze', '--local');
		self::assertStringContainsString('without writing to the binlog Successful', $run->output);
		self::assertSame(2, substr_count($run->output, 'WARNING: Skipping a table whose name is not a plain identifier'));
		self::assertSame([], DB::$actions);
		DB::$success = false;
		DB::$binlog  = false;
		self::assertStringContainsString("'host' Failed", $this->command(0, 'database:analyze')->output);
		self::assertSame(['switch'], DB::$actions);
		self::assertSame([['ANALYZE NO_WRITE_TO_BINLOG TABLE `host`', []], ['ANALYZE TABLE `host`', []]], DB::$writes);
	}

	public function testConversionPrerequisites(): void {
		$this->poller(2);
		$cmd = 'database:convert-tables';
		self::assertStringContainsString('Must select', $this->command(1, $cmd)->output);
		self::assertStringContainsString('same time', $this->command(1, $cmd, '--skip-innodb=host', '--table=poller')->output);
		self::assertStringContainsString('same time', $this->command(1, $cmd, '-n=host', '--table=poller')->output);
		self::assertStringContainsString('does not Exist', $this->command(1, $cmd, '--innodb', '--skip-innodb=absent')->output);
		DB::$rows = ['SHOW ENGINES' => [['Engine' => 'InnoDB', 'Support' => 'OFF']]];
		self::assertStringContainsString('Engine is not enabled', $this->command(1, $cmd, '--innodb')->output);
		DB::$rows = ['SHOW ENGINES' => [], 'innodb_file_per_table' => ['Value' => 'OFF']];
		self::assertStringContainsString('file_per_table not enabled', $this->command(1, $cmd, '--innodb')->output);
		self::assertSame([], DB::$writes);
	}

	public function testTableConversions(): void {
		$this->poller(2);
		$cmd      = 'database:convert-tables';
		$table    = ['ENGINE' => 'MyISAM', 'TABLE_COLLATION' => 'latin1', 'TABLE_ROWS' => 50, 'ROW_FORMAT' => 'Compact'];
		DB::$rows = ['SHOW ENGINES' => [], 'innodb_file_per_table' => ['Value' => 'ON'], 'information_schema.TABLES' => $table];
		$this->command(0, $cmd, '--local', '--innodb', '--skip-innodb=poller', '--utf8', '--dynamic', '--force');
		self::assertStringContainsString('ROW_FORMAT=Dynamic, CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci, ENGINE=InnoDB', DB::$writes[0][0]);
		self::assertStringNotContainsString('ENGINE=', DB::$writes[1][0]);
		self::assertStringContainsString('too many rows', $this->command(0, $cmd, '--utf8', '--size=10')->output);
		$this->command(0, $cmd, '--latin1');
		DB::$rows['information_schema.TABLES'] = ['ROW_FORMAT' => 'Page'] + $table;
		$this->command(0, $cmd, '--dynamic', '--utf8');
		self::assertCount(2, DB::$writes);
		DB::$success = false;
		self::assertStringContainsString('Failed', $this->command(1, $cmd, '--rebuild', '--latin1', '--table=host', '--force')->output);
		self::assertStringContainsString('CHARACTER SET latin1', DB::$writes[2][0]);
		DB::$rows['information_schema.TABLES'] = [];
		$this->command(1, $cmd, '--installer', '--utf8', '--table=missing');
		self::assertStringContainsString("Table 'missing' does not exist", end(DB::$logs));
	}

	public function testConversionSkipsTableNamesThatAreNotPlainIdentifiers(): void {
		$this->poller(1);
		$table    = ['ENGINE' => 'InnoDB', 'TABLE_COLLATION' => 'latin1', 'TABLE_ROWS' => 5, 'ROW_FORMAT' => 'Dynamic'];
		DB::$rows = ['information_schema.TABLES' => $table];
		$run      = $this->command(0, 'database:convert-tables', '--utf8', '--table=host`; DROP TABLE user_auth; --');
		self::assertStringContainsString('WARNING: Skipping a table whose name is not a plain identifier', $run->output);
		self::assertSame([], DB::$writes);
	}

	public function testColumnMigration(): void {
		$this->poller(2);
		$medium   = ['Type' => 'mediumint(8) unsigned', 'Extra' => ''];
		DB::$rows = ['SHOW TABLES'    => [['name' => 'graph_local'], ['name' => 'plugin_stats'], ['name' => 'invalid name']],
			'FROM `graph_templates_item' => [
				['Field' => 'id', 'Extra' => 'auto_increment'] + $medium,
				['Field' => 'local_graph_id', 'Default' => '0'] + $medium,
				['Field' => 'task_item_id', 'Null' => 'NO'] + $medium,
				['Field' => 'local_graph_template_item_id', 'Type' => 'int(10) unsigned']
			// another table may keep its own wider or signed id column, so only its mediumint is widened
			], 'FROM `plugin_stats' => [['Field' => 'local_graph_id', 'Null' => 'YES'] + $medium, ['Field' => 'graph_id', 'Type' => 'bigint(20)', 'Null' => 'NO', 'Default' => '0', 'Extra' => '']],
			'SHOW COLUMNS' => false];
		$run = $this->command(0, 'database:fix-mediumint', '--debug');
		self::assertStringContainsString('already converted', $run->output);
		self::assertStringContainsString('adjusted on 2 Tables', $run->output);
		self::assertStringContainsString('AUTO_INCREMENT', DB::$writes[0][0]);
		self::assertSame(['0'], DB::$writes[0][1]);
		self::assertStringEndsWith('NOT NULL', DB::$writes[0][0]);
		self::assertStringEndsWith('DEFAULT NULL', DB::$writes[1][0]);
		self::assertStringNotContainsString('graph_id`', str_replace('local_graph_id`', '', DB::$writes[1][0]));
		self::assertStringContainsString('Column graph_id in Table plugin_stats is not a mediumint.', $run->output);
		DB::$rows = ['SHOW TABLES' => false, 'SHOW COLUMNS' => []];
		self::assertStringContainsString('adjusted on 0 Tables', $this->command(0, 'database:fix-mediumint', '--local')->output);
	}

	public function testTemplateRepairs(): void {
		$this->poller(2);
		$cmd      = 'template:repair';
		DB::$rows = ['FROM data_template_rrd' => [], 'FROM graph_template_input' => []];
		self::assertStringContainsString('No Damaged Graph Templates', $this->command(0, $cmd)->output);
		DB::$rows = ['FROM data_template_rrd' => [['id' => 1, 'data_template_id' => 3, 'local_data_template_rrd_id' => 0]],
			'FROM graph_template_input'          => [['id' => 2, 'graph_template_id' => 4]], 'SELECT name' => 'Traffic'];
		self::assertStringContainsString("'Traffic' is Damaged", $this->command(0, $cmd)->output);
		self::assertSame([], DB::$writes);
		$this->command(0, $cmd, '--execute');
		self::assertSame([['data-hash', 1], ['graph-hash', 2]], array_column(DB::$writes, 1));
	}

	public function testBrokenGraphReportAndRemoval(): void {
		$this->poller(2);
		$cmd      = 'graph:remove-broken';
		DB::$rows = ['GROUP_CONCAT' => []];
		self::assertStringContainsString('There are no', $this->command(0, $cmd)->output);
		DB::$rows = ['GROUP_CONCAT' => [['name' => 'Traffic', 'graphs' => 2, 'local_graph_ids' => '7, 9']]];
		self::assertStringContainsString('7, 9', $this->command(0, $cmd, '--report')->output);
		self::assertSame(['switch', 'switch'], DB::$actions);
		$this->command(0, $cmd, '--remove');
		self::assertSame([[[7 => 7], 2], [[9 => 9], 2]], array_slice(DB::$actions, -2));
	}

	public function testSiteFiltersAndDms(): void {
		$cmd      = 'site:add';
		DB::$rows = ['FROM sites' => []];
		$this->command(0, $cmd, '--list-sites');
		self::assertSame('Main', DB::$actions[0][7]['name']);

		foreach (['device', 'ip'] as $kind) {
			self::assertStringContainsString("Invalid $kind-map-regex", $this->command(1, $cmd, '--name=Main', "--$kind-map-regex=/(/")->errors);
		}
		DB::$writes = [];
		$run        = $this->command(0, $cmd, '--name=Main', "--latitude=30°30'0S", "--longitude=20°15'0W", '--notes=%GOOGLE_MAPS_URL%', '--device-map-regex=Edge', '--ip-map-regex=192.0.2.1');
		self::assertStringContainsString('1 devices matched', $run->output);
		self::assertCount(1, DB::$writes);
		self::assertStringContainsString('-30.500000,-20.250000', DB::$writes[0][1][11]);
		DB::$rows = ['FROM sites' => [['id' => 7, 'name' => 'Main'] + array_fill_keys(explode(' ', 'address1 address2 city state postal_code country timezone latitude longitude alternate_id'), 'original')]];
		$run      = $this->command(0, $cmd, '--name=Main', '--device-map-wildcard=eD%', '--ip-map-wildcard=192.0.2.2', '--do-map');
		self::assertStringContainsString('Updating existing site', $run->output);
		self::assertSame('original', DB::$writes[1][1][1]);
		self::assertSame([[7, 1], [7, 2]], array_slice(array_column(DB::$writes, 1), 2));
	}

	private const GEOCODE = ['site:add', '--name=Main', '--addr1=1 High St', '--city=Le Mans', '--country=France', '--latitude=1', '--longitude=2', '--geocode', '--geocode-api-key=k3y'];

	private const GEOCODE_URL = 'https://maps.googleapis.com/maps/api/geocode/json?address=1+High+St,,Le+Mans,France&key=k3y';

	// what the operator sees: the key is never printed
	private const SHOWN_URL = 'https://maps.googleapis.com/maps/api/geocode/json?address=1+High+St,,Le+Mans,France&key=REDACTED';

	public function testRemoteTemplateAudit(): void {
		$this->poller(2);
		self::assertStringContainsString('main Data Collector', $this->command(1, 'graph-template:audit-inputs')->errors);
	}

	public function testUnbootstrappedVersions(): void {
		DB::$versionLoaded = false;
		$version           = trim(file_get_contents(dirname(__DIR__, 3) . '/include/cacti_version'));

		foreach (['security:refresh-csrf', 'site:add'] as $cmd) {
			self::assertStringContainsString($version, $this->command(0, $cmd, '--version')->output);
		}
		self::assertStringContainsString('1.2.31', $this->command(0, 'system:version', '--debug')->output);
	}

	public function testGeocodingSetsTheCoordinates(): void {
		DB::$rows = ['FROM sites' => [], 'geocode' => '{"results":[{"geometry":{"location":{"lat":48.5,"lng":-0.25}}}]}'];
		$run      = $this->command(0, ...[...self::GEOCODE, '--notes=%GOOGLE_MAPS_URL%']);
		self::assertStringContainsString('Geocoded Coordinates: 48.5,-0.25', $run->output);
		self::assertSame(['48.5', '-0.25'], array_slice(DB::$writes[0][1], 8, 2));
		self::assertSame('https://www.google.com/maps?&q=48.5,-0.25', DB::$writes[0][1][11]);
		self::assertSame(self::GEOCODE_URL, DB::$requests[0][CURLOPT_URL]);
		self::assertTrue(DB::$requests[0][CURLOPT_SSL_VERIFYPEER]);
		self::assertSame(10, DB::$requests[0][CURLOPT_TIMEOUT]);
		self::assertArrayNotHasKey(CURLOPT_PROXY, DB::$requests[0]);
		// the address of the request is shown only when asked for
		self::assertStringNotContainsString('Geocode URL', $run->output);
		self::assertSame([], DB::$logs);
	}

	public function testVerboseAndDebugShowTheGeocodingRequest(): void {
		DB::$rows = ['FROM sites' => [], 'geocode' => '{"results":[{"geometry":{"location":{"lat":48.5,"lng":-0.25}}}]}'];
		$verbose  = $this->command(0, ...[...self::GEOCODE, '--verbose', '--proxy=http://ops:pr0@xy@192.0.2.8:3128']);
		self::assertStringContainsString('Geocode URL: ' . self::SHOWN_URL, $verbose->output);
		self::assertStringContainsString('Using HTTPS proxy: http://192.0.2.8:3128', $verbose->output);
		self::assertStringNotContainsString('Result was:', $verbose->output);
		self::assertStringNotContainsString('k3y', $verbose->output . $verbose->errors);
		self::assertStringNotContainsString('pr0', $verbose->output . $verbose->errors);
		self::assertStringNotContainsString('xy@', $verbose->output);
		self::assertSame('http://ops:pr0@xy@192.0.2.8:3128', DB::$requests[0][CURLOPT_PROXY]);
		// a service may echo the request back; the debug dump hides the key there too
		DB::$rows['geocode'] = '{"request":"key=k3y","results":[{"geometry":{"location":{"lat":48.5,"lng":-0.25}}}]}';
		$debug               = $this->command(0, ...[...self::GEOCODE, '--debug', '--proxy=[bad']);
		self::assertStringContainsString('Geocode URL: ' . self::SHOWN_URL, $debug->output);
		self::assertStringContainsString('Using HTTPS proxy: [bad', $debug->output);
		self::assertStringContainsString('Result was: stdClass Object', $debug->output);
		self::assertStringNotContainsString('k3y', $debug->output . $debug->errors);
	}

	public function testGeocodingWithoutAnAnswerStillSavesTheSite(): void {
		DB::$rows = ['FROM sites' => [], 'geocode' => '{"results":[]}'];
		self::assertStringContainsString('Error: Query to URL: ' . self::SHOWN_URL . ' failed.', $this->command(0, ...self::GEOCODE)->output);
		DB::$rows['geocode'] = false;
		self::assertStringContainsString('Error: cURL request failed: no route', $this->command(0, ...self::GEOCODE)->output);
		self::assertSame([['', ''], ['', '']], array_map(static fn (array $write): array => array_slice($write[1], 8, 2), DB::$writes));
	}

	public function testGeocodingNeedsAKeyAndCurl(): void {
		DB::$rows = ['FROM sites' => []];
		self::assertStringContainsString('--geocode-api-key must be given', $this->command(1, 'site:add', '--name=Main', '--geocode')->errors);
		DB::$curl = false;
		self::assertStringContainsString('cURL must be enabled', $this->command(1, ...self::GEOCODE)->errors);
		self::assertSame([[], []], [DB::$writes, DB::$requests]);
	}

	public function testSiteMessagesGoToTheLogOnRequestEvenWhenQuiet(): void {
		DB::$rows = ['FROM sites' => []];
		$run      = $this->command(0, 'site:add', '--name=Main', '--device-map-regex=Edge', '--log');
		self::assertSame([
			'Adding new site: Main',
			'Dry run - checking filters to map devices to site ID: 7',
			'Success: 1 devices matched filters for site Main.',
			' 0. Edge [1]',
		], DB::$logs);
		self::assertSame(['ADD_SITE:'], array_values(array_unique(DB::$categories)));
		self::assertStringContainsString('  0. Edge [1]', $run->output);
		DB::$logs = [];
		$quiet    = $this->command(0, 'site:add', '--name=Main', '--quiet', '--log');
		self::assertSame('', $quiet->output);
		self::assertSame(['Adding new site: Main'], DB::$logs);
	}

	public function testTableRendering(): void {
		$this->poller(2);
		$cmd      = 'developer:sql-table-to-php';
		$args     = [$cmd, '--table=host'];
		DB::$rows = ['SHOW tables' => []];
		self::assertStringContainsString('Obtaining list of tables', $this->command(1, ...$args)->errors);
		DB::$rows = ['SHOW tables' => [['table' => 'host']], 'SHOW FULL' => []];
		$absent = $this->command(1, $cmd, '--table=absent');
		self::assertStringContainsString('was not found', $absent->errors);
		self::assertSame('', $absent->output);
		self::assertStringContainsString('Obtaining list of columns', $this->command(1, ...$args)->errors);
		$column                = ['Type' => 'varchar(50)', 'Null' => 'NO', 'Default' => '', 'Extra' => '', 'Comment' => ''];
		DB::$rows['SHOW FULL'] = [
			['Field' => 'id', 'Type' => 'int unsigned', 'Extra' => 'auto_increment', 'Comment' => 'Identifier'] + $column,
			['Field' => 'name'] + $column, ['Field' => 'city', 'Default' => "''"] + $column, ['Field' => 'state', 'Default' => 'CA'] + $column,
			['Field' => 'updated', 'Default' => 'current_timestamp()', 'Extra' => 'on update current_timestamp', 'Type' => 'timestamp'] + $column
		];
		DB::$rows['SHOW INDEX']                = [['Column_name' => 'id', 'Key_name' => 'PRIMARY', 'Seq_in_index' => 1, 'Non_unique' => 0], ['Column_name' => 'name', 'Key_name' => 'by_name', 'Seq_in_index' => 1, 'Non_unique' => 0], ['Column_name' => 'state', 'Key_name' => 'by_state', 'Seq_in_index' => 1, 'Non_unique' => 1]];
		DB::$rows['information_schema.TABLES'] = ['ENGINE' => 'InnoDB', 'TABLE_COMMENT' => 'Devices', 'ROW_FORMAT' => 'Dynamic', 'CHARACTER_SET_NAME' => 'utf8mb4'];
		$create                                = $this->command(0, ...$args);

		foreach (['db_table_create', 'unsigned', 'InnoDB', 'Devices', 'by_state', 'by_name'] as $expected) {
			self::assertStringContainsString($expected, $create->output);
		}
		self::assertStringContainsString('api_plugin_db_table_create', $this->command(0, ...[...$args, '--plugin=example'])->output);
		self::assertStringContainsString('db_update_table', $this->command(0, ...[...$args, '--update'])->output);

		// a unique index, the character set and the row format are part of the table
		self::assertStringEndsWith(
			<<<'PHP'
			$data['keys'][] = array('name' => 'by_name', 'unique' => true, 'columns' => array('name'));
			$data['keys'][] = array('name' => 'by_state', 'columns' => array('state'));
			$data['type'] = 'InnoDB';
			$data['charset'] = 'utf8mb4';
			$data['comment'] = 'Devices';
			$data['row_format'] = 'Dynamic';
			db_table_create ('host', $data);

			PHP,
			$create->output
		);
		DB::$rows['information_schema.TABLES']['TABLE_COMMENT'] = '';
		self::assertStringNotContainsString("\$data['comment']", $this->command(0, ...$args)->output);
	}

	public function testTemplateAssociations(): void {
		$this->poller(2);
		$graph = ['graph-template:add', '--host-id=7', '--graph-template-id=4'];
		$query = ['data-query:add', '--host-id=7', '--data-query-id=4', '--reindex-method=uptime'];
		$data  = ['data-source:add', '--host-id=7', '--data-template-id=4'];

		foreach ([$graph, $query] as $words) {
			$this->command(0, $words[0], '--list-hosts', '--quiet');
			self::assertSame(['hosts', true], end(DB::$actions));
		}
		$this->command(0, $graph[0], '--list-graph-templates');
		self::assertSame('Traffic', end(DB::$actions));
		$this->command(0, $query[0], '--list-data-queries');
		self::assertSame('Interfaces', end(DB::$actions));
		DB::$rows = ['SELECT hostname' => 'edge', 'SELECT name' => 'Traffic', 'SELECT host_id' => false, 'SELECT dt.id' => 4, 'SELECT id FROM host' => 7];
		self::assertStringContainsString('Success', $this->command(0, ...$graph)->output);
		self::assertContains(['template', 7, 4], DB::$actions);
		self::assertContains(['device_state', 7, true], DB::$actions);
		self::assertStringContainsString('Success', $this->command(0, ...$query)->output);
		self::assertSame([[7, 4], [7, 4, 1]], array_column(DB::$writes, 1));
		self::assertStringContainsString('DS[12]', $this->command(0, ...$data)->output);
		self::assertSame(['push', 7, 12], end(DB::$actions));
		DB::$success = false;
		DB::$actions = [];

		foreach ([$graph, $query, $data] as $words) {
			self::assertStringContainsString('Failed', $this->command(1, ...$words)->errors);
		}
		// nothing follows an association that was not written
		self::assertNotContains(['template', 7, 4], DB::$actions);

		// saved, but a hook reported a problem
		DB::$success = true;
		DB::$flagged = true;

		foreach ([$graph, $query] as $words) {
			self::assertStringContainsString('Failed', $this->command(1, ...$words)->errors);
		}
		DB::$flagged = false;
	}

	public function testAutomationTargets(): void {
		$this->poller(2);
		$cmd      = 'automation:apply-rules';
		DB::$rows = ['SELECT id FROM host' => []];
		self::assertStringContainsString('No devices', $this->command(0, $cmd, '--hostname=edge', '--debug')->output);
		DB::$rows = ['SELECT id FROM host' => [['id' => 7], ['id' => 9]]];
		$run      = $this->command(0, $cmd, '--ids=7 9', '--hostname=edge', '--description=Router', '--debug');
		self::assertStringContainsString('Found 2 devices', $run->output);
		self::assertSame([['automate', 7], ['automate', 9]], array_slice(DB::$actions, -2));

		foreach (['IN (7,9)', 'h.hostname RLIKE', 'h.description RLIKE'] as $fragment) {
			self::assertStringContainsString($fragment, end(DB::$queries));
		}
	}

	public function testTemplateAudit(): void {
		$this->poller(1);
		$cmd      = 'graph-template:audit-inputs';
		DB::$rows = ['SELECT id, column_name' => [['id' => 1, 'column_name' => 'color_id']], 'SELECT gtid' => [], 'SELECT input' => []];
		self::assertStringContainsString('audit passed', $this->command(0, $cmd)->output);
		DB::$rows['SELECT id, column_name'][] = ['id' => 2, 'column_name' => 'absent'];
		self::assertStringContainsString('no changes', $this->command(2, $cmd)->errors);
		self::assertSame([], DB::$writes);
	}

	public function testSimpleSiteAndUnsupportedColumn(): void {
		$this->poller(1);
		DB::$rows = ['FROM sites' => [], 'SHOW TABLES' => [['table' => 'unsupported']], 'SHOW COLUMNS' => []];
		// without arguments the script printed its help and wrote nothing
		self::assertStringContainsString('usage: cacti site:add', $this->command(0, 'site:add')->output);
		self::assertSame([], DB::$writes);
		$this->command(0, 'site:add', '--name=Main');
		self::assertSame('Main', DB::$writes[0][1][0]);
		self::assertStringContainsString('0 Tables', $this->command(0, 'database:fix-mediumint')->output);
		self::assertCount(1, DB::$writes);
	}

	public function testTreeCreationAndListings(): void {
		$this->poller(2);
		$cmd = 'tree:add';

		foreach ([['--list-sites'], ['--list-hosts'], ['--list-trees'], ['--list-nodes', '--tree-id=12'], ['--list-graphs', '--host-id=1']] as $args) {
			$this->command(0, $cmd, ...$args);
		}
		self::assertContains(['nodes', 12], DB::$actions);
		self::assertContains(['graphs', 1], DB::$actions);
		$args     = [$cmd, '--type=tree', '--name=Network', '--sort-method=natural'];
		DB::$rows = ['FROM graph_tree' => 12];
		self::assertStringContainsString('already exists', $this->command(1, ...$args)->errors);
		DB::$rows    = ['FROM graph_tree' => false];
		DB::$success = false;
		self::assertStringContainsString('Failed to save', $this->command(1, ...$args)->errors);
		DB::$success = true;
		self::assertStringContainsString('tree-id: (12)', $this->command(0, ...$args)->output);
		self::assertSame(['sort', 12], end(DB::$actions));
	}

	public function testTreeNodeConstraints(): void {
		$this->poller(1);
		$node     = ['tree:add', '--type=node', '--tree-id=12'];
		DB::$rows = ['FROM graph_tree_items' => false, 'FROM graph_tree' => 12, 'FROM graph_local' => []];

		foreach ([
			[['--node-type=header', '--parent-node=9'], 'parent-node'],
			[['--node-type=header'], 'supply a name'],
			[['--node-type=graph'], 'No such graph'],
			[['--node-type=site'], 'No such site'],
			[['--node-type=host'], 'No such host'],
			[['--node-type=host', '--host-id=1', '--host-group-style=3'], 'Host Group Style']
		] as [$options,$expected]) {
			self::assertStringContainsString($expected, $this->command(1, ...[...$node, ...$options])->errors);
		}
		DB::$rows['FROM graph_local'] = [['id' => 4]];

		foreach (['header' => '--name=Traffic', 'site' => '--site-id=7', 'host' => '--host-id=1', 'graph' => '--graph-id=4'] as $type => $option) {
			self::assertStringContainsString('node-id: (15)', $this->command(0, ...[...$node, '--node-type=' . $type, $option])->output);
			self::assertSame(12, end(DB::$actions)[1]);
			// No twelfth argument: api_tree_item_save() returns the id of a node
			// that already exists, which cli/add_tree.php has always reported.
			self::assertCount(11, end(DB::$actions));
		}
		DB::$success = false;
		self::assertStringContainsString('Failed to add', $this->command(1, ...[...$node, '--node-type=site', '--site-id=7'])->errors);
	}

	public function testTemplateImportPreview(): void {
		global $messages,$import_messages;
		$this->poller(2);
		$cmd      = 'template:import';
		DB::$rows = ['FROM data_source_profiles' => 0];
		self::assertStringContainsString('No valid', $this->command(1, $cmd)->errors);
		DB::$rows = ['WHERE id' => 0, 'FROM data_source_profiles' => 5];
		self::assertStringContainsString('no filename', $this->command(1, $cmd)->errors);
		self::assertStringContainsString('not readable', $this->command(1, $cmd, '--filename=absent')->errors);
		$path = tempnam(sys_get_temp_dir(), 'cacti-xml');

		try {
			file_put_contents($path, '<template/>');
			DB::$files = [$path];
			$run       = $this->command(0, $cmd, '--filename=' . $path, '--preview', '--with-profile', '--profile-id=9', '--remove-orphans', '--replace-svalues');
			self::assertStringContainsString('exclusive', $run->errors);
			self::assertStringContainsString('System Default', $run->errors);
			self::assertContains(['<template/>', 5, true, true], DB::$actions);
			self::assertSame(['preview', true], end(DB::$actions));
			$messages        = ['bad' => ['message' => 'invalid template']];
			$import_messages = ['bad'];
			DB::$success     = false;
			self::assertStringContainsString('invalid template', $this->command(1, $cmd, '--filename=' . $path)->errors);
		} finally {
			unlink($path);
		}
	}

	public function testColdBootstrapSharesGlobalsOnce(): void {
		$root = dirname(__DIR__, 2) . '/fixtures/Console';
		require_once $root . '/ColdBootstrap.php';
		\Cacti\Console\CactiBootstrap::bootCli($root . '/Cold');
		\Cacti\Console\CactiBootstrap::bootCli($root . '/Cold');
		self::assertSame(1, $GLOBALS['consoleBootCount']);
		self::assertSame('console_fixture', $GLOBALS['database_default']);
		self::assertSame([600 => 'Ten minutes'], $GLOBALS['heartbeats']);
		self::assertSame(['name' => 'fixture'], $GLOBALS['fields_data_input_field_edit_1']);
		self::assertSame([0 => 'Fixture ordering'], $GLOBALS['tree_sort_types']);
	}

	public function testAutomationRejectsFailedIdParsing(): void {
		DB::$success = false;
		self::assertStringContainsString('must specify', $this->command(1, 'automation:apply-rules', '--ids=1 2')->errors);
		self::assertSame([],DB::$actions);
	}
}
