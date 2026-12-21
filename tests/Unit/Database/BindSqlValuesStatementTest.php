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

namespace CactiBindSqlValuesUnit;

/*
 * Runs each statement that moved to a *_prepared() call against recording
 * database stubs, without a database. The unchanged statement text is served
 * at its own path and line numbers, so coverage is credited to the production
 * file. tests/integration/BindSqlValuesMariaDbTest.php runs the same
 * statements against MariaDB.
 */

/** Serves registered source text in place of a file for one include. */
final class ServedSource {
	/** @var array<string, string> */
	public static array $files = [];

	public mixed $context;

	private string $data = '';

	private int $position = 0;

	public function stream_open(string $path, string $mode, int $options, ?string &$opened_path) : bool {
		if (!isset(self::$files[$path])) {
			return false;
		}
		$this->data  = self::$files[$path];
		$opened_path = $path;

		return true;
	}

	public function stream_read(int $count) : string {
		$chunk = substr($this->data, $this->position, $count);
		$this->position += strlen($chunk);

		return $chunk;
	}

	public function stream_eof() : bool {
		return $this->position >= strlen($this->data);
	}

	/** @return array<string, int> */
	public function stream_stat() : array {
		return ['size' => strlen($this->data)];
	}

	/** @return array<string, int>|false */
	public function url_stat(string $path, int $flags) : array|false {
		return isset(self::$files[$path]) ? ['size' => strlen(self::$files[$path])] : false;
	}

	public function stream_set_option(int $option, int $arg1, ?int $arg2) : bool {
		return false;
	}

	public function stream_close() : void {
	}
}

/**
 * Runs group 1 of $pattern from $file, in this namespace, with $locals in scope.
 *
 * @param  array<string, mixed> $locals
 * @return array<string, mixed> the locals after the statement ran
 */
function run_source(string $file, string $pattern, array $locals = []) : array {
	$path   = dirname(__DIR__, 3) . '/' . $file;
	$source = file_get_contents($path);

	if ($source === false || preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE) !== 1) {
		throw new \RuntimeException('Cannot locate a unique statement in ' . $file);
	}
	[$code, $offset] = $matches[1][0];

	ServedSource::$files[$path] = '<?php namespace ' . __NAMESPACE__ . ';' . str_repeat("\n", substr_count(substr($source, 0, $offset), "\n")) . $code;

	extract($locals, EXTR_SKIP);
	stream_wrapper_unregister('file');
	stream_wrapper_register('file', ServedSource::class);

	try {
		include $path;
	} finally {
		stream_wrapper_restore('file');
		unset(ServedSource::$files[$path]);
	}

	return get_defined_vars();
}

/** @return array<string, mixed> */
function run_statement(string $file, string $start, array $locals = []) : array {
	return run_source($file, '/^\t*(' . preg_quote($start, '/') . '.*?\);)$/ms', $locals);
}

function load_function(string $file, string $name) : void {
	if (!function_exists(__NAMESPACE__ . '\\' . $name)) {
		run_source($file, '/^(function ' . preg_quote($name, '/') . '\(.*?^\})/ms');
	}
}

function record(string $sql, array $params) : mixed {
	$GLOBALS['bind_sql_unit']['queries'][] = [$sql, $params];

	return array_shift($GLOBALS['bind_sql_unit']['results']);
}

function db_execute_prepared(string $sql, array $params = [], bool $log = true, mixed $db_conn = false, string $execute_name = 'Exec', mixed $default_value = true, string $return_func = 'no_return_function', mixed $return_params = [], float $timeout = 0) : mixed {
	record($sql, $params);

	return true;
}

function db_fetch_cell_prepared(string $sql, array $params = [], string $col_name = '', bool $log = true, mixed $db_conn = false, float $timeout = 0) : mixed {
	return record($sql, $params);
}

function db_fetch_assoc_prepared(string $sql, array $params = [], bool $log = true, mixed $db_conn = false, float $timeout = 0) : mixed {
	return record($sql, $params) ?? [];
}

// kill_spikes() runs removespikes.php for each file; record the command instead.
function exec(string $command) : string {
	$GLOBALS['bind_sql_unit']['commands'][] = $command;

	return 'NOTE: Spikes Found and Remediated';
}

function debug(string $message) : void {
}

function read_config_option(string $name, bool $force = false) : mixed {
	return 'php';
}

define(__NAMESPACE__ . '\\CACTI_PATH_CLI', '/cacti/cli');

/** @return array{0: string, 1: array<int, mixed>} */
function only_query() : array {
	expect($GLOBALS['bind_sql_unit']['queries'])->toHaveCount(1);
	[$sql, $params] = $GLOBALS['bind_sql_unit']['queries'][0];
	expect(substr_count($sql, '?'))->toBe(count($params))
		->and(array_is_list($params))->toBeTrue();

	return [$sql, $params];
}

beforeEach(function () : void {
	$GLOBALS['bind_sql_unit'] = ['queries' => [], 'results' => [], 'commands' => []];
});

test('add_data_query binds the host, data query and reindex method', function () : void {
	$GLOBALS['bind_sql_unit']['results'] = ['h7'];
	expect(run_statement('lib/Console/Command/AddDataQueryCommand.php', '$hostName = db_fetch_cell_prepared', ['hostId' => 7])['hostName'])->toBe('h7');
	expect(only_query()[1])->toBe([7]);

	$GLOBALS['bind_sql_unit']['queries'] = [];
	run_statement('lib/Console/Command/AddDataQueryCommand.php', '$dataQueryName = db_fetch_cell_prepared', ['dataQueryId' => 4]);
	expect(only_query()[1])->toBe([4]);

	$link = ['hostId' => 7, 'dataQueryId' => 4, 'reindexMethod' => 1];

	foreach (['$existsAlready = db_fetch_cell_prepared', '$saved = db_execute_prepared('] as $start) {
		$GLOBALS['bind_sql_unit']['queries'] = [];
		run_statement('lib/Console/Command/AddDataQueryCommand.php', $start, $link);
		expect(only_query()[1])->toBe([7, 4, 1]);
	}
});

test('add_graph_template binds the host and graph template', function () : void {
	run_statement('lib/Console/Command/AddGraphTemplateCommand.php', '$hostName = db_fetch_cell_prepared', ['hostId' => 8]);
	expect(only_query()[1])->toBe([8]);

	$GLOBALS['bind_sql_unit']['queries'] = [];
	run_statement('lib/Console/Command/AddGraphTemplateCommand.php', '$graphTemplateName = db_fetch_cell_prepared', ['graphTemplateId' => 2]);
	expect(only_query()[1])->toBe([2]);

	$GLOBALS['bind_sql_unit']['queries'] = [];
	run_statement('lib/Console/Command/AddGraphTemplateCommand.php', '$existsAlready = db_fetch_cell_prepared', ['hostId' => 8, 'graphTemplateId' => 2]);
	expect(only_query()[1])->toBe([2, 8]);

	$GLOBALS['bind_sql_unit']['queries'] = [];
	run_statement('lib/Console/Command/AddGraphTemplateCommand.php', '$saved = db_execute_prepared(', ['hostId' => 8, 'graphTemplateId' => 2]);
	expect(only_query()[1])->toBe([8, 2]);
});

test('add_tree passes a quoted tree name as a value', function () : void {
	run_statement('lib/Console/Command/AddTreeCommand.php', '$existsAlready = db_fetch_cell_prepared', ['name' => "o'tree"]);
	[$sql, $params] = only_query();
	expect($params)->toBe(["o'tree"])
		->and($sql)->not->toContain("o'tree");

	$GLOBALS['bind_sql_unit']['queries'] = [];
	run_statement('lib/Console/Command/AddTreeCommand.php', '$parentExists = db_fetch_cell_prepared', ['treeId' => 2, 'parentNode' => 12]);
	expect(only_query()[1])->toBe([2, 12]);

	$GLOBALS['bind_sql_unit']['queries'] = [];
	run_statement('lib/Console/Command/AddTreeCommand.php', '$graphs = db_fetch_assoc_prepared', ['graphId' => 22]);
	expect(only_query()[1])->toBe([22]);
});

test('repair_graphs binds the optional host filter in order', function () : void {
	run_statement('cli/repair_graphs.php', '$graph = db_fetch_assoc_prepared', ['graph_template_id' => 1]);
	expect(only_query()[1])->toBe([1]);

	$GLOBALS['bind_sql_unit']['queries'] = [];
	run_statement('cli/repair_graphs.php', '$graph = db_fetch_assoc_prepared', ['graph_template_id' => 1, 'host_id' => 8]);
	expect(only_query()[1])->toBe([8, 1]);

	$GLOBALS['bind_sql_unit']['queries'] = [];
	run_statement('cli/repair_graphs.php', '$ds = db_fetch_assoc_prepared', ['g' => ['host_id' => 8], 'data_template_id' => 5]);
	expect(only_query()[1])->toBe([8, 5]);

	$GLOBALS['bind_sql_unit']['queries'] = [];
	run_statement('cli/repair_graphs.php', '$rrd_data = db_fetch_assoc_prepared', ['ds' => ['id' => 2]]);
	expect(only_query()[1])->toBe([2]);
});

test('repair_templates binds template ids and hashes', function () : void {
	run_statement('lib/Console/Command/RepairTemplatesCommand.php', "\$name = (string) db_fetch_cell_prepared('SELECT name FROM data_template", ['id' => ['data_template_id' => 5]]);
	expect(only_query()[1])->toBe([5]);

	$GLOBALS['bind_sql_unit']['queries'] = [];
	run_statement('lib/Console/Command/RepairTemplatesCommand.php', "\$name = (string) db_fetch_cell_prepared('SELECT name FROM graph_templates", ['id' => ['graph_template_id' => 3]]);
	expect(only_query()[1])->toBe([3]);

	$GLOBALS['bind_sql_unit']['queries'] = [];
	run_statement('lib/Console/Command/RepairTemplatesCommand.php', "db_execute_prepared('UPDATE data_template_rrd", ['hash' => 'abc', 'template' => ['id' => 20]]);
	expect(only_query()[1])->toBe(['abc', 20]);

	$GLOBALS['bind_sql_unit']['queries'] = [];
	run_statement('lib/Console/Command/RepairTemplatesCommand.php', "db_execute_prepared('UPDATE graph_template_input", ['hash' => 'def', 'template' => ['id' => 41]]);
	expect(only_query()[1])->toBe(['def', 41]);
});

test('rrdresize binds the data template id', function () : void {
	run_statement('cli/rrdresize.php', '$data_template_id__valid = db_fetch_cell_prepared', ['data_template_id' => 5]);
	expect(only_query()[1])->toBe([5]);
});

test('automation devices get one placeholder per selected device', function () : void {
	run_statement('automation_devices.php', '$devices = db_fetch_assoc_prepared', ['iarray' => ['1', '3', '9']]);
	[$sql] = only_query();
	expect($sql)->toContain('IN (?,?,?)');
});

test('spikekill binds keyed template lists as a list', function () : void {
	load_function('poller_spikekill.php', 'kill_spikes');
	$GLOBALS['bind_sql_unit']['results'] = [[['rrd_path' => '/rra/a.rrd'], ['rrd_path' => '/rra/b.rrd']]];
	$found                               = 0;

	expect(kill_spikes([5 => '1', 9 => '3'], $found))->toBe(2)
		->and($found)->toBe(2)
		->and($GLOBALS['bind_sql_unit']['commands'])->toHaveCount(2);

	[$sql, $params] = only_query();
	expect($params)->toBe(['1', '3'])
		->and($sql)->toStartWith('SELECT DISTINCT rrd_path')
		->and(preg_replace('/\s+/', ' ', $sql))->toEndWith('WHERE gt.id IN (?,?)');
});

test('plugin dependency lookup binds the LIKE pattern', function () : void {
	load_function('plugins.php', 'plugin_required_for_others');
	$GLOBALS['bind_sql_unit']['results'] = ['thold,o\'dir'];

	expect(plugin_required_for_others(['plugin' => "o'dir"], 'plugin_list'))->toBe("Thold, O'dir");
	[$sql, $params] = only_query();
	expect($params)->toBe(["%o'dir%"])
		->and($sql)->toContain('FROM plugin_list');

	$GLOBALS['bind_sql_unit']['queries'] = [];
	expect(plugin_required_for_others(['plugin' => 'absent'], 'plugin_list'))->toBeFalse();
});
