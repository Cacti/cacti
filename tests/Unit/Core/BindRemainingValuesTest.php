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
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+

declare(strict_types=1);

/**
 * Library queries that must bind their values and check the identifiers they
 * interpolate. Each probe runs the production function in a child process with
 * the database layer replaced by a stub that records the SQL and parameters.
 */

/**
 * Return the source of the named functions from a production file.
 *
 * @param string   $file  Path of the PHP file.
 * @param string[] $names Function names to extract.
 *
 * @return string PHP source without the opening tag.
 */
function bindProbeFunctionSource(string $file, array $names) : string {
	$tokens = token_get_all((string) file_get_contents($file));
	$count  = count($tokens);
	$out    = '';

	foreach ($names as $name) {
		$found = false;

		for ($i = 0; $i < $count; $i++) {
			if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
				continue;
			}

			$j = $i + 1;

			while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
				$j++;
			}

			if (!is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING || $tokens[$j][1] !== $name) {
				continue;
			}

			$depth = 0;
			$src   = '';

			for ($k = $i; $k < $count; $k++) {
				$tok  = $tokens[$k];
				$src .= is_array($tok) ? $tok[1] : $tok;

				if ($tok === '{' || (is_array($tok) && in_array($tok[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
					$depth++;
				} elseif ($tok === '}') {
					$depth--;

					if ($depth === 0) {
						break;
					}
				}
			}

			$out  .= $src . "\n";
			$found = true;

			break;
		}

		expect($found)->toBeTrue("function $name not found in $file");
	}

	return $out;
}

/**
 * Run a probe body against extracted production functions.
 *
 * The stub layer records every query in $GLOBALS['queries'] as
 * [sql, params]; $GLOBALS['cell'], ['row'] and ['assoc'] hold canned results.
 *
 * @param string   $file  Production file the functions come from.
 * @param string[] $names Functions to extract.
 * @param string   $body  Probe statements; must set $result.
 *
 * @return array<string, mixed>
 */
function bindProbeRun(string $file, array $names, string $body) : array {
	$stubs = <<<'PHP'
error_reporting(E_ALL);
set_error_handler(function ($no, $str) { $GLOBALS['warnings'][] = $str; return true; });
$GLOBALS['queries'] = [];
$GLOBALS['warnings'] = [];
$GLOBALS['logs'] = [];
$GLOBALS['cell'] = 0;
$GLOBALS['row'] = [];
$GLOBALS['assoc'] = [];
define('POLLER_VERBOSITY_DEVDBG', 6);
define('POLLER_VERBOSITY_DEBUG', 5);
define('POLLER_COMMAND_PURGE', 1);
function cacti_sizeof($v) { return is_array($v) ? count($v) : 0; }
function cacti_log($m, $o = false, $f = '', $l = 0) { $GLOBALS['logs'][] = $m; }
function read_config_option($n, $force = false) { return ''; }
function array_rekey($array, $key, $value) {
	$ret = [];
	foreach ((array) $array as $item) { $ret[$item[$key]] = $item[$value]; }
	return $ret;
}
function bindProbeRecord($sql, $params) { $GLOBALS['queries'][] = ['sql' => preg_replace('/\s+/', ' ', $sql), 'params' => $params]; }
function db_fetch_cell($sql, $col = '', $conn = false) { bindProbeRecord($sql, []); return $GLOBALS['cell']; }
function db_fetch_cell_prepared($sql, $params = [], $log = true, $conn = false) { bindProbeRecord($sql, $params); return $GLOBALS['cell']; }
function db_fetch_row($sql, $conn = false) { bindProbeRecord($sql, []); return $GLOBALS['row']; }
function db_fetch_row_prepared($sql, $params = [], $log = true, $conn = false) { bindProbeRecord($sql, $params); return $GLOBALS['row']; }
function db_fetch_assoc($sql, $conn = false) { bindProbeRecord($sql, []); return is_callable($GLOBALS['assoc']) ? ($GLOBALS['assoc'])($sql) : $GLOBALS['assoc']; }
function db_fetch_assoc_prepared($sql, $params = [], $log = true, $conn = false) { bindProbeRecord($sql, $params); return is_callable($GLOBALS['assoc']) ? ($GLOBALS['assoc'])($sql) : $GLOBALS['assoc']; }
function db_execute($sql, $log = true, $conn = false) { bindProbeRecord($sql, []); return true; }
function db_execute_prepared($sql, $params = [], $log = true, $conn = false) { bindProbeRecord($sql, $params); return true; }
PHP;

	$source = bindProbeFunctionSource($file, $names);
	$script = "<?php\n" . $stubs . "\n" . $source . "\n" . $body . "\necho json_encode(['result' => \$result, 'queries' => \$GLOBALS['queries'], 'warnings' => \$GLOBALS['warnings'], 'logs' => \$GLOBALS['logs']]);\n";
	$tmp    = tempnam(sys_get_temp_dir(), 'cacti_bind_probe_');

	file_put_contents($tmp, $script);

	try {
		$proc = proc_open([PHP_BINARY, '-d', 'display_errors=1', $tmp], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		expect(is_resource($proc))->toBeTrue();

		$stdout = (string) stream_get_contents($pipes[1]);
		$stderr = (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		proc_close($proc);

		$decoded = json_decode($stdout, true);
		expect(is_array($decoded))->toBeTrue("Invalid probe output: $stdout / $stderr");

		return $decoded;
	} finally {
		@unlink($tmp);
	}
}

/**
 * Join every recorded statement for substring checks.
 *
 * @param array<int, array{sql: string, params: array}> $queries Recorded queries.
 *
 * @return string
 */
function bindProbeAllSql(array $queries) : string {
	return implode("\n", array_column($queries, 'sql'));
}

$bindRoot = (string) realpath(__DIR__ . '/../../..');

test('get_next_sequence binds the group value and checks identifiers', function () use ($bindRoot) : void {
	$body = <<<'PHP'
$GLOBALS['row'] = ['seq' => ''];
$ok  = get_next_sequence(0, 'sequence', 'color_template_items', 'color_template_id = ?', 'color_template_id', array(7));
$GLOBALS['mark'] = count($GLOBALS['queries']);
$bad = get_next_sequence(0, 'bad field', 'color_template_items', 'color_template_id = ?', 'color_template_id', array(7));
$bad2 = get_next_sequence(0, 'sequence', 'bad table', 'color_template_id = ?', 'color_template_id', array(7));
$bad3 = get_next_sequence(0, "seq\nnext line" . str_repeat('x', 100), 'color_template_items', 'color_template_id = ?', 'color_template_id', array(7));
$result = ['ok' => $ok, 'bad' => $bad, 'bad2' => $bad2, 'bad3' => $bad3, 'mark' => $GLOBALS['mark']];
PHP;

	$out = bindProbeRun($bindRoot . '/lib/aggregate.php', ['get_next_sequence'], $body);

	expect($out['result']['ok'])->toBe(1);
	expect($out['queries'][0]['sql'])->toContain('color_template_id = ?');
	expect($out['queries'][0]['params'])->toBe([7]);

	// a field or table name that is not a plain identifier never reaches the database
	expect($out['result']['bad'])->toBe(1);
	expect($out['result']['bad2'])->toBe(1);
	expect($out['result']['bad3'])->toBe(1);
	expect(count($out['queries']))->toBe($out['result']['mark']);

	// a rejected name is logged so the caller can see why it got 1
	$rejected = array_values(array_filter($out['logs'], static fn (string $m) : bool => str_contains($m, 'not a plain identifier')));
	expect($rejected)->toHaveCount(3);

	// only the first 64 printable characters of a rejected name are logged
	expect($rejected[2])->toEndWith(': seq?next line' . str_repeat('x', 51));
});

test('color template item save passes the template id to get_next_sequence as a bound value', function () use ($bindRoot) : void {
	$source = (string) file_get_contents($bindRoot . '/color_templates_items.php');

	// justification: the page runs its dispatcher on include, so the call site is checked by text
	expect($source)->not->toContain("'color_template_id=' . get_nfilter_request_var");
	expect($source)->toContain("'color_template_id = ?'");
});

test('get_graph_parent returns 0 for a missing item and binds the lookup values', function () use ($bindRoot) : void {
	$body = <<<'PHP'
$GLOBALS['row'] = [];
$missing = get_graph_parent(999, 'next');
$GLOBALS['mark'] = count($GLOBALS['queries']);

$GLOBALS['row'] = ['sequence' => '4', 'local_graph_id' => '0', 'graph_template_id' => '12'];
$GLOBALS['cell'] = 31;
$tpl = get_graph_parent(5, 'previous');
$GLOBALS['mark2'] = count($GLOBALS['queries']);

$GLOBALS['row'] = ['sequence' => '4', 'local_graph_id' => '88', 'graph_template_id' => '12'];
$graph = get_graph_parent(5, 'next');
$badDir = get_graph_parent(5, 'sideways');
$result = ['missing' => $missing, 'tpl' => $tpl, 'graph' => $graph, 'badDir' => $badDir, 'mark' => $GLOBALS['mark'], 'mark2' => $GLOBALS['mark2']];
PHP;

	$out = bindProbeRun($bindRoot . '/lib/functions.php', ['get_graph_parent'], $body);

	expect($out['warnings'])->toBe([]);
	expect($out['result']['missing'])->toBe(0);
	// only the lookup of the item itself ran for the missing item
	expect($out['result']['mark'])->toBe(1);

	$tplQuery = $out['queries'][$out['result']['mark'] + 1];
	expect($tplQuery['sql'])->toContain('sequence < ?');
	expect($tplQuery['sql'])->toContain('ORDER BY sequence DESC');
	expect($tplQuery['sql'])->toContain('local_graph_id = 0');
	expect($tplQuery['params'])->toBe(['4', '12']);
	expect($out['result']['tpl'])->toBe(31);

	$graphQuery = $out['queries'][$out['result']['mark2'] + 1];
	expect($graphQuery['sql'])->toContain('sequence > ?');
	expect($graphQuery['params'])->toBe(['4', '88']);

	// an unknown direction never builds a query
	expect($out['result']['badDir'])->toBe(0);
	expect(count($out['queries']))->toBe($out['result']['mark2'] + 1 + 1 + 1);
});

test('api_device_purge_from_remote sends only positive integer ids to the remote database', function () use ($bindRoot) : void {
	$body = <<<'PHP'
$GLOBALS['config'] = ['poller_id' => 1];
function remote_poller_up($id) { return true; }
function poller_push_to_remote_db_connect($id, $x) { return 'conn'; }
function raise_message() {}
function __($t, $a = null) { return $t; }
api_device_purge_from_remote(array('5 extra', '7', 'abc', '0', '-3', 9), 3);
$empty = api_device_purge_from_remote(array('abc'), 3);
$result = ['empty' => $empty];
PHP;

	$out = bindProbeRun($bindRoot . '/lib/api_device.php', ['api_device_purge_from_remote'], $body);
	$sql = bindProbeAllSql($out['queries']);

	expect($sql)->not->toContain('extra');
	expect($sql)->not->toContain('abc');
	expect($sql)->not->toContain('IN ()');
	expect($sql)->toContain('id IN (7, 9)');

	// the poller_command queue rows are written once per valid id
	$inserts = array_values(array_filter($out['queries'], static fn (array $q) : bool => str_contains($q['sql'], 'INSERT INTO poller_command')));
	expect(array_column($inserts, 'params'))->toBe([[3, 1, 7], [3, 1, 9]]);
});

test('api_aggregate_convert_template binds positive integer graph ids and converts nothing when one is invalid', function () use ($bindRoot) : void {
	$body = <<<'PHP'
function get_nfilter_request_var($n) { return 3; }
function aggregate_transaction($fn) { return $fn(); }
function aggregate_sql_save($save, $table) { return 88; }
function push_out_aggregates($a, $b, $c) { return true; }
function set_config_option($n, $v) {}
function raise_message($n) {}
$_SESSION['sess_user_id'] = 1;
$GLOBALS['row'] = ['id' => 3, 'graph_template_id' => 12, 'gprint_prefix' => '', 'gprint_format' => '', 'graph_type' => 1, 'total' => 0, 'total_type' => 0, 'total_prefix' => '', 'order_type' => 0];
$GLOBALS['cell'] = 1;
$GLOBALS['assoc'] = function ($sql) { return str_contains($sql, 'DISTINCT task_item_id') ? [['task_item_id' => 4]] : []; };
$invalid = array();
foreach (array('5 extra', '0', '-2', 'abc') as $bad) {
	$invalid[] = api_aggregate_convert_template(array('6', $bad));
}
$GLOBALS['mark'] = count($GLOBALS['queries']);
$result = ['invalid' => $invalid, 'valid' => api_aggregate_convert_template(array('6')), 'mark' => $GLOBALS['mark']];
PHP;

	$out = bindProbeRun($bindRoot . '/lib/aggregate.php', ['api_aggregate_convert_template'], $body);

	// one id that is not a positive integer fails the whole conversion before any query
	expect($out['result']['invalid'])->toBe([false, false, false, false]);
	expect($out['result']['mark'])->toBe(0);
	expect($out['result']['valid'])->toBeTrue();

	$member = array_values(array_filter($out['queries'], static fn (array $q) : bool => str_contains($q['sql'], 'local_graph_id != ?')));
	expect($member)->toHaveCount(1);
	expect($member[0]['params'])->toBe([6]);

	// every lookup receives the integer id, never the raw value
	$graphLookups = array_values(array_filter($out['queries'], static fn (array $q) : bool => str_contains($q['sql'], 'FROM graph_local WHERE id = ?')));
	expect(array_column($graphLookups, 'params'))->toBe([[6]]);
});

test('aggregate_reorder_ds_graph builds no IN () list when no data source is found', function () use ($bindRoot) : void {
	$body = <<<'PHP'
define('AGGREGATE_ORDER_NONE', 0);
define('AGGREGATE_ORDER_DS_GRAPH', 1);
define('AGGREGATE_ORDER_BASE_GRAPH', 2);
$GLOBALS['config'] = [];
$GLOBALS['cell'] = 44;
$GLOBALS['assoc'] = [];
$result = aggregate_reorder_ds_graph(0, 12, '77 extra', 3, 4);
PHP;

	$out = bindProbeRun($bindRoot . '/lib/api_aggregate.php', ['aggregate_reorder_ds_graph'], $body);

	expect($out['result'])->toBeTrue();
	expect(bindProbeAllSql($out['queries']))->not->toContain('IN ()');
	expect(bindProbeAllSql($out['queries']))->not->toContain('extra');
});

test('draw_aggregate_graph_items_list selects items with a bound graph or template id', function () use ($bindRoot) : void {
	$body = <<<'PHP'
function html_escape($s) { return $s; }
$GLOBALS['config'] = ['include_path' => sys_get_temp_dir()];
$GLOBALS['assoc'] = [];
$GLOBALS['mark'] = 0;
// probe only needs the item query, which runs before any output
ob_start();
try { draw_aggregate_graph_items_list(0, '9 extra', array()); } catch (Throwable $e) {}
try { draw_aggregate_graph_items_list('8 extra', 0, array()); } catch (Throwable $e) {}
try { draw_aggregate_graph_items_list(8, 9, array()); } catch (Throwable $e) {}
ob_end_clean();
$result = true;
PHP;

	file_put_contents(sys_get_temp_dir() . '/global_arrays.php', "<?php\n");
	$out = bindProbeRun($bindRoot . '/lib/api_aggregate.php', ['draw_aggregate_graph_items_list'], $body);
	@unlink(sys_get_temp_dir() . '/global_arrays.php');

	$items = array_values(array_filter($out['queries'], static fn (array $q) : bool => str_contains($q['sql'], 'FROM graph_templates_item AS gti')));
	expect($items)->toHaveCount(3);
	expect(bindProbeAllSql($items))->not->toContain('extra');
	expect($items[0]['sql'])->toContain('gti.graph_template_id = ?');
	expect($items[0]['params'])->toBe(['9 extra']);
	expect($items[1]['sql'])->toContain('gti.local_graph_id = ?');
	expect($items[1]['params'])->toBe(['8 extra']);

	// a graph id together with a template id still produces a valid WHERE clause
	expect($items[2]['sql'])->toContain('WHERE gti.local_graph_id = ?');
	expect($items[2]['params'])->toBe([8]);
});
