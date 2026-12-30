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

/*
 * get_current_page() must name the script that is running, also when the server
 * variables name another one.
 */

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

foreach (['resolve_executed_script', 'get_page_scripts', 'get_executed_script', 'get_current_page'] as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/functions.php', $function, 'CurrentPageResolution');
}

/**
 * Wait until PHP's built-in server announces on $stderr that it listens.
 *
 * PHP may write startup warnings first, for example when Xdebug turns JIT off.
 *
 * @param resource $stderr
 */
function current_page_await_server($stderr, float $timeout = 10.0) : void {
	$output   = '';
	$deadline = microtime(true) + $timeout;

	while (!preg_match('/Development Server \(.+\) started/', $output)) {
		$read      = [$stderr];
		$write     = $except = null;
		$remaining = (int) max(0, ($deadline - microtime(true)) * 1000000);
		$chunk     = stream_select($read, $write, $except, 0, $remaining) ? (string) fread($stderr, 8192) : '';

		// nothing to read: the time is up or the server has exited
		if ($chunk === '') {
			throw new RuntimeException('The test server did not start: ' . ($output === '' ? 'no output' : trim($output)));
		}

		$output .= $chunk;
	}
}

/**
 * Serve $files with PHP's built-in server and return the body of one request.
 *
 * @param array<string, string> $files   Contents by file name.
 * @param list<string>          $options Extra PHP options; {dir} is the document root.
 */
function current_page_served(array $files, string $path, array $options = [], ?string $router = null) : string {
	$dir = sys_get_temp_dir() . '/cacti-current-page-' . bin2hex(random_bytes(6));
	mkdir($dir);
	$dir = (string) realpath($dir);

	$root      = dirname(__DIR__, 3);
	$functions = "<?php\nfunction cacti_log(string \$message) : void { print 'LOGGED '; }\n";

	foreach (['RequestCoverage', 'SourceSlice'] as $helper) {
		$functions .= 'require_once ' . var_export($root . '/tests/Helpers/' . $helper . '.php', true) . ";\n";
	}

	foreach (['resolve_executed_script', 'get_page_scripts', 'get_executed_script', 'get_current_page'] as $function) {
		$functions .= 'cacti_fixture_source_function(' . var_export($root . '/lib/functions.php', true) . ", '" . $function . "', '');\n";
	}

	$files['functions.inc'] = $functions;

	foreach ($files as $name => $code) {
		file_put_contents($dir . '/' . $name, $code);
	}

	$socket = stream_socket_server('tcp://127.0.0.1:0');
	$port   = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
	fclose($socket);

	$command = array_merge([PHP_BINARY], str_replace('{dir}', $dir, $options), ['-S', '127.0.0.1:' . $port, '-t', $dir]);

	if ($router !== null) {
		$command[] = $dir . '/' . $router;
	}

	$process = proc_open($command, [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['pipe', 'w']], $pipes);

	try {
		current_page_await_server($pipes[2]);

		return (string) file_get_contents('http://127.0.0.1:' . $port . '/' . $path);
	} finally {
		proc_terminate($process);
		proc_close($process);
		array_map('unlink', glob($dir . '/*') ?: []);
		rmdir($dir);
	}
}

beforeEach(function () : void {
	$this->saved_server = $_SERVER;
	$this->dir          = sys_get_temp_dir() . '/cacti-executed-script-' . bin2hex(random_bytes(6));

	mkdir($this->dir);

	foreach (['page.php', 'other.php', 'auth.php', 'router.php'] as $file) {
		touch($this->dir . '/' . $file);
	}

	symlink($this->dir . '/page.php', $this->dir . '/alias.php');
	symlink($this->dir, $this->dir . '/linked');
});

afterEach(function () : void {
	$_SERVER = $this->saved_server;

	array_map('unlink', glob($this->dir . '/*') ?: []);
	rmdir($this->dir);
});

it('keeps the named script only while it is running', function (string $named, array $running, string $expected) : void {
	$at     = fn (string $file) : string => $file === '' ? '' : $this->dir . '/' . $file;
	$script = CurrentPageResolution\resolve_executed_script($at($named), array_map($at, $running));

	expect($script)->toBe($at($expected));
})->with([
	'the page itself'                      => ['page.php', ['auth.php', 'page.php'], 'page.php'],
	'a page a front controller includes'   => ['page.php', ['auth.php', 'page.php', 'router.php'], 'page.php'],
	'a symlinked page'                     => ['alias.php', ['auth.php', 'page.php'], 'alias.php'],
	'a page in a symlinked directory'      => ['linked/page.php', ['auth.php', 'page.php'], 'linked/page.php'],
	'another existing script'              => ['other.php', ['auth.php', 'page.php'], 'page.php'],
	'a script that does not exist'         => ['missing.php', ['auth.php', 'page.php'], 'page.php'],
	'no named script'                      => ['', ['auth.php', 'page.php'], 'page.php'],
	'nothing known to be running'          => ['page.php', [], ''],
	'unresolvable names never match'       => ['missing.php', ['gone.php'], 'gone.php'],
	'an unresolvable but identical name'   => ['gone.php', ['gone.php'], 'gone.php'],
]);

it('counts only the page itself as the running script', function (array $frames, bool $router, array $expected) : void {
	$trace = array_map(static fn (array $frame) : array => array_filter(['file' => $frame[0], 'function' => $frame[1]]), $frames);

	expect(CurrentPageResolution\get_page_scripts($trace, $router))->toBe($expected);
})->with([
	'page that calls a function file' => [[['plugins.php', 'get_executed_script'], ['auth.php', 'plugin_check'], ['page.php', 'require']], false, ['page.php']],
	'web server page'                 => [[['functions.php', 'get_executed_script'], ['page.php', 'get_current_page']], false, ['page.php']],
	'router that includes a page'     => [[['plugins.php', 'get_executed_script'], ['auth.php', 'plugin_check'], ['page.php', 'require'], ['router.php', 'include']], true, ['page.php', 'router.php']],
	'router with an include helper'   => [[['page.php', 'get_executed_script'], ['serve.php', 'require'], ['router.php', 'serve_page']], true, ['page.php', 'router.php']],
	'router that calls a function'    => [[['functions.php', 'get_executed_script'], ['router.php', 'get_current_page']], true, ['router.php']],
	'callback started by PHP'         => [[['page.php', 'get_executed_script'], [null, '{closure}']], false, []],
]);

it('does not accept a named script with a null byte', function () : void {
	$page = $this->dir . '/page.php';

	expect(CurrentPageResolution\resolve_executed_script($this->dir . "/other.php\0", [$page]))->toBe($page);
});

const CURRENT_PAGE_PRINT = "<?php require_once __DIR__ . '/functions.inc'; print get_current_page();";

it('names the running page in a web request', function (string $path, array $options, ?string $router, string $expected) : void {
	$files = [
		'page.php'        => CURRENT_PAGE_PRINT,
		'other.php'       => CURRENT_PAGE_PRINT,
		'prepend.php'     => '<?php $prepended = true;',
		'include.php'     => "<?php require __DIR__ . '/page.php';",
		'mismatch.php'    => "<?php \$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/other.php'; require __DIR__ . '/page.php';",
		'pass.php'        => '<?php return false;',
		// the coverage helper must register its shutdown function after this one
		'unseen.php'      => "<?php register_shutdown_function(static function () { print var_export(get_current_page(), true); }); require_once __DIR__ . '/functions.inc';",
		'late_router.php' => "<?php require __DIR__ . '/late.php';",
		'helper.php'      => "<?php require_once __DIR__ . '/functions.inc'; function page_from_helper() { return get_current_page(); }",
		'calls.php'       => "<?php require __DIR__ . '/helper.php'; print page_from_helper();",
		'nested.php'      => "<?php require __DIR__ . '/page.php';",
		'called.php'      => "<?php \$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/helper.php'; require __DIR__ . '/calls.php';",
		'included.php'    => "<?php \$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/page.php'; require __DIR__ . '/nested.php';",
		'late.php'        => "<?php require_once __DIR__ . '/functions.inc'; get_current_page(); register_shutdown_function(static function () { print get_current_page(); });",
	];

	expect(current_page_served($files, $path, $options, $router))->toBe($expected);
})->with([
	'plain page'                              => ['page.php', [], null, 'page.php'],
	'page after an auto_prepend_file'         => ['page.php', ['-d', 'auto_prepend_file={dir}/prepend.php'], null, 'page.php'],
	'page after a PHP startup warning'        => ['page.php', ['-d', 'log_errors=1', '-d', 'extension=cacti_missing'], null, 'page.php'],
	'page served past a router'               => ['page.php', [], 'pass.php', 'page.php'],
	'page included by a router'               => ['page.php', [], 'include.php', 'page.php'],
	'SCRIPT_FILENAME names a script not run'  => ['page.php', [], 'mismatch.php', 'mismatch.php'],
	'shutdown function'                       => ['late.php', [], null, 'late.php'],
	'page first asked for after it ended'     => ['unseen.php', [], null, 'LOGGED false'],
	'shutdown function of an included page'   => ['late.php', [], 'late_router.php', 'late.php'],
	'SCRIPT_FILENAME names a function file'   => ['page.php', [], 'called.php', 'called.php'],
	'SCRIPT_FILENAME names an included file'  => ['page.php', [], 'included.php', 'included.php'],
]);

it('names the script on the command line', function (string $script_name, string $script_filename, string $page) : void {
	$_SERVER['SCRIPT_NAME']     = $script_name;
	$_SERVER['SCRIPT_FILENAME'] = $script_filename;

	expect(CurrentPageResolution\get_current_page())->toBe($page);
})->with([
	'command line script'         => ['cli/add_device.php', 'cli/add_device.php', 'add_device.php'],
	'SCRIPT_NAME names another'   => ['/cacti/index.php', '/var/www/html/cacti/graph_view.php', 'graph_view.php'],
	'plugin page'                 => ['/cacti/plugins/monitor/monitor.php', '/opt/plugins/monitor/monitor.php', 'monitor.php'],
	'no SCRIPT_FILENAME'          => ['/cacti/graph_view.php', '', 'graph_view.php'],
]);

it('still returns the full SCRIPT_NAME path when basename is false', function () : void {
	$_SERVER['SCRIPT_NAME']     = '/cacti/graph_view.php';
	$_SERVER['SCRIPT_FILENAME'] = '/var/www/html/cacti/graph_view.php';

	expect(CurrentPageResolution\get_current_page(false))->toBe('/cacti/graph_view.php');
});
