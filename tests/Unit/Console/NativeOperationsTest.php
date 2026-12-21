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

}
