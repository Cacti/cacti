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
 * tests/tools/plugin-harness/cacti-stubs.php writes core function stubs for
 * plugin unit tests and checks a plugin's own stubs against core (#9106).
 * Generated stubs declare Cacti function names, so every test loads them in a
 * child PHP process and never in the suite.
 */

const PLUGIN_STUB_KIT_SCRIPT = __DIR__ . '/../../tools/plugin-harness/cacti-stubs.php';

/**
 * @param list<string> $args
 *
 * @return array{status: int, stdout: string, stderr: string}
 */
function plugin_stub_kit_run(array $args) : array {
	$process = proc_open(array_merge([PHP_BINARY, '-d', 'display_errors=stderr'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

	if (!is_resource($process)) {
		throw new RuntimeException('Cannot start PHP');
	}

	$stdout = stream_get_contents($pipes[1]);
	$stderr = stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	return ['status' => proc_close($process), 'stdout' => (string) $stdout, 'stderr' => (string) $stderr];
}

/** @param array<string, string> $files */
function plugin_stub_kit_tree(array $files) : string {
	$root = sys_get_temp_dir() . '/cacti-stub-kit-' . bin2hex(random_bytes(6));

	foreach ($files + ['lib/.keep' => '', 'include/.keep' => ''] as $path => $contents) {
		if (!is_dir(dirname($root . '/' . $path))) {
			mkdir(dirname($root . '/' . $path), 0700, true);
		}

		file_put_contents($root . '/' . $path, $contents);
	}

	return $root;
}

function plugin_stub_kit_remove(string $path) : void {
	if (is_dir($path) && !is_link($path)) {
		foreach (array_diff(scandir($path), ['.', '..']) as $entry) {
			plugin_stub_kit_remove($path . '/' . $entry);
		}

		rmdir($path);
	} elseif (file_exists($path) || is_link($path)) {
		unlink($path);
	}
}

/**
 * Generates stubs for $tree and runs $script in a child process after loading them.
 *
 * @return array{status: int, stdout: string, stderr: string}
 */
function plugin_stub_kit_with_stubs(string $tree, string $script) : array {
	$generated = plugin_stub_kit_run([PLUGIN_STUB_KIT_SCRIPT, 'generate', $tree, $tree . '/stubs.php']);

	if ($generated['status'] !== 0) {
		return $generated;
	}

	file_put_contents($tree . '/probe.php', "<?php\nrequire __DIR__ . '/stubs.php';\n" . $script);

	return plugin_stub_kit_run([$tree . '/probe.php']);
}

const PLUGIN_STUB_KIT_REFLECT = <<<'PHP'
	$describe = static function (string $name) : string {
		$function = new ReflectionFunction($name);
		$params   = [];

		foreach ($function->getParameters() as $param) {
			$params[] = trim(($param->hasType() ? $param->getType() . ' ' : '') . ($param->isPassedByReference() ? '&' : '') . ($param->isVariadic() ? '...' : '') . '$' . $param->getName()
				. ($param->isDefaultValueAvailable() ? ' = ' . var_export($param->getDefaultValue(), true) : ''));
		}

		return $name . '(' . implode(', ', $params) . ')' . ($function->hasReturnType() ? ' : ' . $function->getReturnType() : '');
	};
	PHP;

describe('the Cacti stub generator', function () {
	afterEach(function () {
		if (isset($this->tree)) {
			plugin_stub_kit_remove($this->tree);
		}
	});

	it('copies parameters, defaults, references, variadics and return types', function () {
		$this->tree = plugin_stub_kit_tree(['lib/sample.php' => <<<'PHP'
			<?php
			use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
			use Symfony\Component\Notifier\{Recipient\RecipientInterface as Recipient, Notifier};
			use function Kit\Helpers\countable;

			function sample_plain($a, $b = 'x', $c = array(1, 2)) {
				return $a;
			}

			function sample_typed(?int $id, array|string $items = [], bool ...$flags) : ?string {
				return null;
			}

			function sample_reference(array &$rows, $limit = 10) : void {
			}

			function sample_imported(EsmtpTransport $transport, Recipient|array $to, Notifier\Channel $channel, ?Countable $rows = null) : EsmtpTransport {
				return $transport;
			}
			PHP]);

		$run = plugin_stub_kit_with_stubs($this->tree, PLUGIN_STUB_KIT_REFLECT . <<<'PHP'
			foreach (['sample_plain', 'sample_typed', 'sample_reference', 'sample_imported'] as $name) {
				print $describe($name) . "\n";
			}
			PHP);

		expect($run['stderr'])->toBe('');
		expect($run['stdout'])->toBe(
			"sample_plain(\$a, \$b = 'x', \$c = array (\n  0 => 1,\n  1 => 2,\n))\n" .
			"sample_typed(?int \$id, array|string \$items = array (\n), bool ...\$flags) : ?string\n" .
			"sample_reference(array &\$rows, \$limit = 10) : void\n" .
			'sample_imported(Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport $transport, Symfony\Component\Notifier\Recipient\RecipientInterface|array $to, '
			. "Symfony\\Component\\Notifier\\Notifier\\Channel \$channel, ?Countable \$rows = NULL) : Symfony\\Component\\Mailer\\Transport\\Smtp\\EsmtpTransport\n"
		);
	});

	it('stubs only top level global functions, from lib and include but not their vendor trees', function () {
		$this->tree = plugin_stub_kit_tree([
			'lib/top.php'                => "<?php\nfunction kit_top() {\n\tfunction kit_nested() {}\n}\nclass KitClass {\n\tfunction kit_method() {}\n}\n\$kit_closure = function () {};\nif (true) {\n\tfunction kit_conditional() {}\n}\n",
			'lib/spaced.php'             => "<?php\nnamespace Kit\\Space;\nfunction kit_spaced() {}\n",
			'include/global_extra.php'   => "<?php\nfunction kit_include() {}\n",
			'include/vendor/package.php' => "<?php\nfunction kit_vendor() {}\n",
			'plugins/other/setup.php'    => "<?php\nfunction kit_plugin() {}\n",
		]);

		$run = plugin_stub_kit_with_stubs($this->tree, <<<'PHP'
			foreach (['kit_top', 'kit_conditional', 'kit_include', 'kit_nested', 'kit_method', 'kit_spaced', 'kit_vendor', 'kit_plugin'] as $name) {
				print $name . '=' . (function_exists($name) ? 'stub' : 'none') . "\n";
			}
			PHP);

		expect($run['stderr'])->toBe('');
		expect($run['stdout'])->toBe("kit_top=stub\nkit_conditional=stub\nkit_include=stub\nkit_nested=none\nkit_method=none\nkit_spaced=none\nkit_vendor=none\nkit_plugin=none\n");
	});

	it('leaves a function to a definition loaded first and skips polyfills of PHP functions', function () {
		$this->tree = plugin_stub_kit_tree(['lib/polyfill.php' => "<?php\nfunction str_contains(\$haystack, \$needle) {}\nfunction kit_defined_first() {}\n"]);

		$generated = plugin_stub_kit_run([PLUGIN_STUB_KIT_SCRIPT, 'generate', $this->tree]);

		expect($generated['status'])->toBe(0);
		expect($generated['stdout'])->not->toContain("function_exists('str_contains')");

		file_put_contents($this->tree . '/stubs.php', $generated['stdout']);
		file_put_contents($this->tree . '/probe.php', "<?php\nfunction kit_defined_first() { return 'real'; }\nrequire __DIR__ . '/stubs.php';\nprint kit_defined_first();\n");

		expect(plugin_stub_kit_run([$this->tree . '/probe.php'])['stdout'])->toBe('real');
	});

	it('returns configured, queued and closure results and records each call', function () {
		$this->tree = plugin_stub_kit_tree(['lib/calls.php' => <<<'PHP'
			<?php
			function kit_cell($sql, $params = []) {}
			function kit_count() : int {}
			function kit_maybe() : ?array {}
			function kit_log($message) : void {}
			PHP]);

		$run = plugin_stub_kit_with_stubs($this->tree, <<<'PHP'
			var_dump(kit_cell('SELECT 1'), kit_maybe());
			cacti_stub_set('kit_cell', 'set');
			cacti_stub_queue('KIT_CELL', 'first', 'second');
			print kit_cell('a') . ' ' . kit_cell('b', [1]) . ' ' . kit_cell('c') . "\n";
			cacti_stub_set('kit_count', fn () => count(cacti_stub_calls('kit_cell')));
			print kit_count() . "\n";
			kit_log('logged');
			print json_encode(cacti_stub_calls('kit_cell')) . json_encode(cacti_stub_calls('kit_log')) . "\n";
			cacti_stub_reset();
			print json_encode(cacti_stub_calls('kit_cell')) . "\n";
			try {
				kit_count();
			} catch (LogicException $e) {
				print $e->getMessage() . "\n";
			}
			PHP);

		expect($run['stderr'])->toBe('');
		expect($run['stdout'])->toBe("NULL\nNULL\nfirst second set\n4\n" . '[["SELECT 1"],["a"],["b",[1]],["c"]][["logged"]]' . "\n[]\nThe Cacti stub kit_count() has no configured result\n");
	});

	it('generates loadable stubs whose signatures match this checkout', function () {
		$root = dirname(__DIR__, 3);
		$out  = sys_get_temp_dir() . '/cacti-stub-kit-core-' . bin2hex(random_bytes(6)) . '.php';

		try {
			expect(plugin_stub_kit_run([PLUGIN_STUB_KIT_SCRIPT, 'generate', $root, $out])['status'])->toBe(0);
			expect(plugin_stub_kit_run(['-l', $out])['status'])->toBe(0);

			$check = plugin_stub_kit_run([PLUGIN_STUB_KIT_SCRIPT, 'check', $root, $out]);

			expect($check['stdout'])->toBe("Stub signatures match Cacti\n");
			expect($check['status'])->toBe(0);
			expect(file_get_contents($out))->toContain("// lib/functions.php\nif (!function_exists('read_config_option')) {\n\tfunction read_config_option(");
		} finally {
			plugin_stub_kit_remove($out);
		}
	});
});

describe('the Cacti stub check', function () {
	beforeEach(function () {
		$this->tree = plugin_stub_kit_tree(['lib/core.php' => "<?php\nfunction kit_fetch(\$sql, \$params = [], &\$rows = null, ...\$rest) {}\n"]);
	});

	afterEach(function () {
		plugin_stub_kit_remove($this->tree);
	});

	it('passes a plugin stub that matches core and ignores types and unknown functions', function () {
		file_put_contents($this->tree . '/plugin-stubs.php', "<?php\nif (!function_exists('kit_fetch')) {\n\tfunction kit_fetch(string \$sql, array \$params = [1], ?array &\$rows = null, mixed ...\$rest) : array { return []; }\n}\nfunction kit_plugin_only(\$x) {}\n");

		$run = plugin_stub_kit_run([PLUGIN_STUB_KIT_SCRIPT, 'check', $this->tree, $this->tree . '/plugin-stubs.php']);

		expect($run['stdout'])->toBe("Stub signatures match Cacti\n");
		expect($run['status'])->toBe(0);
	});

	it('reports each kind of parameter drift', function (string $params, string $problem) {
		file_put_contents($this->tree . '/plugin-stubs.php', "<?php\nfunction kit_fetch(" . $params . ") {}\n");

		$run = plugin_stub_kit_run([PLUGIN_STUB_KIT_SCRIPT, 'check', $this->tree, $this->tree . '/plugin-stubs.php']);

		expect($run['status'])->toBe(1);
		expect($run['stdout'])->toContain($problem);
		expect($run['stdout'])->toEndWith(" stub parameters differ from Cacti\n");
	})->with([
		'renamed'          => ['$query, $params = [], &$rows = null, ...$rest', "parameter 1 name is 'query', core has 'sql'"],
		'missing'          => ['$sql, $params = []', 'parameter $rows is missing'],
		'extra'            => ['$sql, $params = [], &$rows = null, ...$rest, $more = 1', 'parameter $more is not in core'],
		'not by reference' => ['$sql, $params = [], $rows = null, ...$rest', 'parameter 3 reference is false, core has true'],
		'not variadic'     => ['$sql, $params = [], &$rows = null, $rest = []', 'parameter 4 variadic is false, core has true'],
		'required'         => ['$sql, $params, &$rows = null, ...$rest', 'parameter 2 optional is false, core has true'],
	]);

	it('fails on an unreadable stub file or a directory that is not Cacti', function () {
		$missing  = plugin_stub_kit_run([PLUGIN_STUB_KIT_SCRIPT, 'check', $this->tree, $this->tree . '/absent.php']);
		$notCacti = plugin_stub_kit_run([PLUGIN_STUB_KIT_SCRIPT, 'check', $this->tree . '/lib', $this->tree . '/lib/core.php']);
		$noFiles  = plugin_stub_kit_run([PLUGIN_STUB_KIT_SCRIPT, 'check', $this->tree]);

		expect($missing['status'])->toBe(2);
		expect($missing['stderr'])->toContain('Cannot read');
		expect($notCacti['status'])->toBe(2);
		expect($noFiles['status'])->toBe(2);
	});
});
