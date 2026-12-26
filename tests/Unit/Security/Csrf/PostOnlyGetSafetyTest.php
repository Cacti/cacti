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
 * csrf_require_post() and the $bad_actions guard answer a GET of a POST-only
 * action with an empty 405, which the browser shows as a blank page. Nothing may
 * send the browser there by GET: not a redirect, not a link, not a page load.
 *
 * The POST-only actions are read from the guards themselves, so a new guard is
 * covered without maintaining a list here.
 */

namespace CactiPostOnlyReplay {
	function validate_redirect_url(string $url = '', string $default = 'index.php') : string {
		return $url === '' ? $default : $url;
	}

	function cacti_sizeof(mixed $value) : int {
		return is_array($value) ? count($value) : 0;
	}

	function __(string $text, mixed ...$args) : string {
		return $args ? vsprintf($text, $args) : $text;
	}

	function htmle(mixed $value) : string {
		return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
	}
}

namespace {
	require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

	if (!function_exists('CactiPostOnlyReplay\\csrf_timeout_redirect_url')) {
		cacti_fixture_source_function(dirname(__DIR__, 4) . '/include/csrf.php', 'csrf_timeout_redirect_url', 'CactiPostOnlyReplay');
	}

	beforeAll(function () {
		require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
	});

	/**
	 * The functions in a source that refuse a request that is not a POST: a
	 * csrf_require_post() call or a REQUEST_METHOD check at the top level of
	 * their body.
	 *
	 * @return array<int, string> Function names.
	 */
	function post_only_guarded_functions(string $src) : array {
		$guarded = [];

		if (preg_match_all('/^function\s+(\w+)\s*\([^\n]*\n(.*?)^\}/ms', $src, $functions, PREG_SET_ORDER)) {
			foreach ($functions as $function) {
				if (preg_match('/^ {4}(?:csrf_require_post\(\)|if \([^\n]*REQUEST_METHOD\'\][^\n]*!==\s*\'POST\')/m', $function[2])) {
					$guarded[] = $function[1];
				}
			}
		}

		return $guarded;
	}

	/**
	 * The actions a dispatcher refuses without POST: a case that guards itself
	 * or calls a guarded function, at the top level or indented one level, and
	 * the actions listed in an in_array(grv('action'), [...]) guard.
	 *
	 * @param string             $src     Script source, tabs expanded to four spaces.
	 * @param array<int, string> $guarded Guarded function names.
	 *
	 * @return array<int, string> Action names.
	 */
	function post_only_dispatched_actions(string $src, array $guarded) : array {
		$guard   = '/csrf_require_post\(\)|REQUEST_METHOD\'\][^\n]*!==\s*\'POST\'/';
		$actions = [];

		if (preg_match_all('/in_array\(grv\(\'action\'\), \[([^\]]*)\], true\)\) \{\s*csrf_require_post\(\);/', $src, $blocks)) {
			foreach ($blocks[1] as $block) {
				preg_match_all("/'([^']+)'/", $block, $names);
				array_push($actions, ...$names[1]);
			}
		}

		$lines = explode("\n", $src);
		$count = count($lines);

		for ($i = 0; $i < $count; $i++) {
			if (!preg_match("/^( {4})?case\s+'([\w-]+)'\s*:/", $lines[$i], $match)) {
				continue;
			}

			$indent = $match[1] ?? '';
			$label  = "/^{$indent}case\s+'([\w-]+)'\s*:/";
			$labels = [$match[2]];

			while ($i + 1 < $count && preg_match($label, $lines[$i + 1], $match)) {
				$labels[] = $match[1];
				$i++;
			}

			$block = '';

			for ($j = $i + 1; $j < $count && !preg_match("/^({$indent}(case\s|default\s*:)|\})/", $lines[$j]); $j++) {
				$block .= $lines[$j] . "\n";
			}

			$post_only = preg_match($guard, $block) === 1;

			foreach ($guarded as $function) {
				if (preg_match('/\b' . preg_quote($function, '/') . '\s*\(/', $block)) {
					$post_only = true;
				}
			}

			if ($post_only) {
				array_push($actions, ...$labels);
			}
		}

		return $actions;
	}

	/**
	 * The actions each top-level page script refuses without POST, including
	 * those whose case calls a guarded function in lib/.
	 *
	 * @return array<string, array<int, string>> Script name to action names, '*' for every script.
	 */
	function post_only_actions() : array {
		static $map = null;

		if ($map !== null) {
			return $map;
		}

		$root    = dirname(__DIR__, 4);
		$map     = [];
		$library = [];

		foreach (glob($root . '/lib/*.php') as $path) {
			array_push($library, ...post_only_guarded_functions(str_replace("\t", '    ', file_get_contents($path))));
		}

		foreach (glob($root . '/*.php') as $path) {
			$src     = str_replace("\t", '    ', file_get_contents($path));
			$actions = post_only_dispatched_actions($src, array_merge($library, post_only_guarded_functions($src)));

			if (cacti_sizeof($actions)) {
				$map[basename($path)] = $actions;
			}
		}

		$global = file_get_contents($root . '/include/global.php');
		$start  = strpos($global, '$bad_actions = [');

		preg_match_all("/'([^']+)'/", substr($global, $start, strpos($global, '];', $start) - $start), $bad);

		$map['*'] = $bad[1];

		return $map;
	}

	function post_only_action_is_refused(string $script, string $action) : bool {
		$map = post_only_actions();

		return in_array($action, $map['*'], true) || in_array($action, $map[$script] ?? [], true);
	}

	/**
	 * The actions the page loader sends by POST even when linked by URL, read from
	 * cactiIsPostActionUrl() in include/layout.js.
	 *
	 * @return array<string, array<int, string>> Script name to action names.
	 */
	function post_only_loader_actions() : array {
		$js    = file_get_contents(dirname(__DIR__, 4) . '/include/layout.js');
		$start = strpos($js, 'function cactiIsPostActionUrl(');

		if ($start === false || !preg_match('/var actions = (\{.*?\n\});/s', substr($js, $start), $match)) {
			return [];
		}

		return json_decode($match[1], true) ?? [];
	}

	/**
	 * The text of the call whose opening parenthesis is at $open, through its
	 * matching close, so a URL on a later line of an options object is included.
	 */
	function post_only_call_text(string $src, int $open) : string {
		$depth  = 0;
		$length = strlen($src);

		for ($i = $open; $i < $length; $i++) {
			if ($src[$i] === '(') {
				$depth++;
			} elseif ($src[$i] === ')' && --$depth === 0) {
				break;
			}
		}

		return substr($src, $open, $i - $open + 1);
	}

	/**
	 * The script and action of each local URL in a piece of source.
	 *
	 * @return array<int, array{0: string, 1: string}>
	 */
	function post_only_urls(string $text) : array {
		preg_match_all('/(?<![\w.])([\w]+\.php)\?[^\'"\s]*?\baction=([\w-]+)/', $text, $matches, PREG_SET_ORDER);

		return array_map(fn ($match) => [$match[1], $match[2]], $matches);
	}

	/**
	 * The link classes a source binds a click handler to that sends the link by
	 * POST: postUrl(), submitPageUsingPost() or displayDialog() for any action,
	 * or a page loader call, which POSTs only the actions cactiIsPostActionUrl()
	 * lists.
	 *
	 * @return array<string, bool> Class name to true for any action, false for the loader's.
	 */
	function post_only_link_handlers(string $src) : array {
		$handlers = [];

		preg_match_all('/(\$\(|closest\()\s*([\'"])([^\'"]+)\2\s*\)/', $src, $selectors, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

		foreach ($selectors as $selector) {
			$end = $selector[0][1] + strlen($selector[0][0]);

			if ($selector[1][0] === 'closest(') {
				$open = strrpos(substr($src, 0, $selector[0][1]), 'addEventListener(');
				$body = $open === false ? '' : post_only_call_text($src, $open + strlen('addEventListener'));
			} elseif (preg_match('/\G\s*\.(?:click|rebind|on)\s*\(/', $src, $bind, 0, $end)) {
				$body = post_only_call_text($src, $end + strlen($bind[0]) - 1);
			} else {
				continue;
			}

			$any    = (bool) preg_match('/\b(?:postUrl|submitPageUsingPost|displayDialog)\s*\(/', $body);
			$loader = (bool) preg_match('/\b(?:loadUrl|loadPage)\s*\(/', $body);

			if ($any || $loader) {
				preg_match_all('/\.([\w-]+)/', $selector[3][0], $classes);

				foreach ($classes[1] as $class) {
					$handlers[$class] = ($handlers[$class] ?? false) || $any;
				}
			}
		}

		return $handlers;
	}

	/**
	 * The requests a source makes by GET for a POST-only action:
	 *
	 * - a loadUrl(), loadPage(), loadPageNoHeader() or loadTopTab() call, unless
	 *   cactiIsPostActionUrl() makes the loader POST that action;
	 * - a $.get(), $.getJSON() or location assignment, always a GET;
	 * - a link, unless it has class cactiPostAction, a click handler of the same
	 *   source sends it by POST, or ajaxAnchors() captures it (a local link with
	 *   one of its classes and no target="_blank") and the loader POSTs that action.
	 *
	 * @param array<string, array<int, string>> $posted cactiIsPostActionUrl() actions.
	 *
	 * @return array<int, string> "line script?action=name" for each request, in line order.
	 */
	function post_only_get_requests(string $src, array $posted) : array {
		$offences = [];
		$record   = function (int $offset, string $script, string $action) use ($src, &$offences) : void {
			if (post_only_action_is_refused($script, $action)) {
				$offences[] = (substr_count($src, "\n", 0, $offset) + 1) . ' ' . $script . '?action=' . $action;
			}
		};

		preg_match_all('/(?<![\w.])(loadUrl|loadPage|loadPageNoHeader|loadTopTab|\$\.get|\$\.getJSON)\s*\(/', $src, $calls, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

		foreach ($calls as $call) {
			$open = $call[0][1] + strlen($call[0][0]) - 1;

			foreach (post_only_urls(post_only_call_text($src, $open)) as [$script, $action]) {
				if ($call[1][0][0] === '$' || !in_array($action, $posted[$script] ?? [], true)) {
					$record($call[0][1], $script, $action);
				}
			}
		}

		preg_match_all('/\blocation(?:\.href)?\s*=(?!=)[^\n]*/', $src, $assignments, PREG_OFFSET_CAPTURE);

		foreach ($assignments[0] as [$text, $offset]) {
			foreach (post_only_urls($text) as [$script, $action]) {
				$record($offset, $script, $action);
			}
		}

		$handlers = post_only_link_handlers($src);

		preg_match_all('/\bhref=[^\n]*/', $src, $links, PREG_OFFSET_CAPTURE);

		foreach ($links[0] as [$value, $offset]) {
			$urls = post_only_urls($value);

			// A placeholder href navigates nowhere; its handlers are scanned above.
			if (preg_match('/^href=\\\\?[\'"]#/', $value) || !cacti_sizeof($urls)) {
				continue;
			}

			[$script, $action] = $urls[0];

			$start   = strrpos(substr($src, 0, $offset), "\n");
			$line    = substr($src, $start === false ? 0 : $start + 1, $offset - ($start === false ? 0 : $start + 1));
			$tag     = substr($line, (int) strrpos($line, '<a')) . $value;
			$classes = preg_match('/class=\\\\?[\'"]([^\'"]*)/', $tag, $class) ? preg_split('/\s+/', $class[1]) : [];
			$loader  = in_array($action, $posted[$script] ?? [], true);
			$posts   = in_array('cactiPostAction', $classes, true);

			foreach ($classes as $name) {
				$posts = $posts || ($handlers[$name] ?? false) || (isset($handlers[$name]) && $loader);
			}

			$posts = $posts || ($loader && !preg_match('/^href=\\\\?[\'"]?https?:/', $value) && !preg_match('/target=\\\\?[\'"]_blank/', $tag)
				&& array_intersect($classes, ['pic', 'linkOverDark', 'linkEditMain', 'console', 'hyperLink', 'tab']) !== []);

			if (!$posts) {
				$record($offset, $script, $action);
			}
		}

		usort($offences, fn ($a, $b) => (int) $a <=> (int) $b);

		return $offences;
	}
	/**
	 * Non-test PHP sources, relative to the repository root.
	 *
	 * @return array<int, string>
	 */
	function post_only_source_files() : array {
		$root  = dirname(__DIR__, 4);
		$files = [];
		$it    = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

		foreach ($it as $file) {
			$path = substr($file->getPathname(), strlen($root) + 1);

			if (substr($path, -4) === '.php' && !preg_match('#^(tests|include/vendor|plugins|cache|log|node_modules)/#', $path)) {
				$files[] = $path;
			}
		}

		sort($files);

		return $files;
	}

	test('the POST-only map is read from the guards', function () {
		$map = post_only_actions();

		expect($map['host.php'] ?? [])->toContain('reindex', 'query_reload')
			->and($map['tree.php'] ?? [])->toContain('lock')
			->and($map['graph_view.php'] ?? [])->toContain('ajax_reports')
			->and($map['host.php'])->not->toContain('edit')
			->and($map['*'])->toContain('save', 'item_remove');
	});

	test('a dispatcher is read at either indentation', function () {
		$guarded = ['report_guard'];
		$flat    = "switch (\$action) {\ncase 'ajax_reports':\n    report_guard();\n\n    break;\ncase 'tree':\n    show_tree();\n\n    break;\n}\n";
		$nested  = "switch (\$action) {\n    case 'lock':\n    case 'unlock':\n        csrf_require_post();\n        break;\n    case 'edit':\n        edit();\n        break;\n}\n";

		expect(post_only_dispatched_actions($flat, $guarded))->toBe(['ajax_reports'])
			->and(post_only_dispatched_actions($nested, $guarded))->toBe(['lock', 'unlock']);
	});

	test('the scanner finds every GET of a POST-only action', function () {
		$posted = ['host.php' => ['reindex'], 'reports.php' => ['remove_history']];
		$src    = implode("\n", [
			'<a href=\'#\' onclick="loadPage(\'host.php?action=reindex&id=1\')">',
			'<a href=\'#\' onclick="loadPage(\'host.php?action=query_reload&id=1\')">',
			'loadUrl({',
			'    url: \'reports.php?action=remove_history&id=1\'',
			'});',
			'loadUrl({',
			'    url: \'host.php?action=query_reload&id=1\'',
			'});',
			'$.get(\'host.php?action=reindex&id=1\');',
			'document.location = \'host.php?action=reindex&id=1\';',
			'<a class=\'linkEditMain\' href=\'host.php?action=reindex&id=1\'>',
			'<a href=\'host.php?action=reindex&id=1\'>',
			'<a class=\'linkEditMain\' target=\'_blank\' href=\'host.php?action=reindex&id=1\'>',
			'<a class=\'cactiPostAction\' href=\'host.php?action=query_reload&id=1\'>',
			'<a class=\'linkEditMain\' href=\'host.php?action=edit&id=1\'>',
			'$(\'.deleteMarker\').click(function(event) { loadUrl({url: $(this).attr(\'href\')}); });',
			'<a class=\'deleteMarker\' href=\'host.php?action=reindex&id=1\'>',
			'<a class=\'deleteMarker\' href=\'host.php?action=query_reload&id=1\'>',
			'$(\'.piuninstall\').rebind(\'click\', function(event) { displayDialog($(this).attr(\'href\')); });',
			'<a class=\'piuninstall\' href=\'host.php?action=query_reload&id=1\'>',
		]);

		expect(post_only_get_requests($src, $posted))->toBe([
			'2 host.php?action=query_reload',
			'6 host.php?action=query_reload',
			'9 host.php?action=reindex',
			'10 host.php?action=reindex',
			'12 host.php?action=reindex',
			'13 host.php?action=reindex',
			'18 host.php?action=query_reload',
		])->and(post_only_get_requests($src, ['host.php' => ['reindex']]))->toContain('3 reports.php?action=remove_history');
	});

	test('no redirect sends the browser to a POST-only action by GET', function () {
		$root     = dirname(__DIR__, 4);
		$offences = [];

		foreach (post_only_source_files() as $file) {
			foreach (explode("\n", file_get_contents($root . '/' . $file)) as $number => $line) {
				if (preg_match('/header\s*\(\s*[\'"]Location:\s*(?:[\w\/]*\/)?([\w]+\.php)\?[^\'"]*?\baction=([\w-]+)/', $line, $match)
					&& post_only_action_is_refused($match[1], $match[2])) {
					$offences[] = $file . ':' . ($number + 1) . ' ' . $match[1] . '?action=' . $match[2];
				}
			}
		}

		expect($offences)->toBe([]);
	});

	test('no link or page load requests a POST-only action by GET', function () {
		$root     = dirname(__DIR__, 4);
		$posted   = post_only_loader_actions();
		$offences = [];

		expect($posted)->not->toBe([]);

		foreach (post_only_source_files() as $file) {
			foreach (post_only_get_requests(file_get_contents($root . '/' . $file), $posted) as $offence) {
				$offences[] = $file . ':' . $offence;
			}
		}

		expect($offences)->toBe([]);
	});

	test('the debug mode link of an empty data query is sent through the POST loader', function () {
		ob_start();
		cacti_fixture_source_block(dirname(__DIR__, 4) . '/graphs_new.php', 'CactiPostOnlyReplay', '/^\t{6}if \(!cacti_sizeof\(\$snmp_query_indexes\)\) \{\n(\t{7}print [^\n]*\n)/m', [
			'snmp_query' => ['id' => 4],
			'host'       => ['id' => 9],
		]);
		$row = ob_get_clean();

		expect($row)->toContain("<a class='linkEditMain' href='host.php?action=query_verbose&amp;id=4&amp;host_id=9'>")
			->and(post_only_get_requests($row, post_only_loader_actions()))->toBe([]);
	});

	test('the graph view actions the page loader keeps in history answer a GET', function () {
		$js = file_get_contents(dirname(__DIR__, 4) . '/include/layout.js');

		expect(preg_match('/function cactiIsViewAction\(.*?var views = \[([^\]]*)\]/s', $js, $match))->toBe(1);

		preg_match_all("/'([\w-]+)'/", $match[1], $views);

		expect($views[1])->toContain('preview', 'tree', 'list');

		foreach (['graph.php', 'graph_view.php'] as $script) {
			foreach ($views[1] as $view) {
				expect(post_only_action_is_refused($script, $view))->toBeFalse();
			}
		}
	});

	test('a CSRF timeout replays a POST without its action', function () {
		$_SERVER['REQUEST_METHOD'] = 'POST';

		$_SERVER['REQUEST_URI'] = '/cacti/host.php?action=query_reload&id=3&host_id=9';
		expect(CactiPostOnlyReplay\csrf_timeout_redirect_url())->toBe('/cacti/host.php?id=3&host_id=9');

		$_SERVER['REQUEST_URI'] = '/cacti/tree.php?action=lock';
		expect(CactiPostOnlyReplay\csrf_timeout_redirect_url())->toBe('/cacti/tree.php');

		$_SERVER['REQUEST_URI'] = '/cacti/graphs.php?header=false&%61ction=save&rows=5';
		expect(CactiPostOnlyReplay\csrf_timeout_redirect_url())->toBe('/cacti/graphs.php?header=false&rows=5');

		$_SERVER['REQUEST_URI'] = '/cacti/host.php?action=reindex&action=query_reload&host_id=9';
		expect(CactiPostOnlyReplay\csrf_timeout_redirect_url())->toBe('/cacti/host.php?host_id=9');

		$_SERVER['REQUEST_URI'] = '/cacti/host.php';
		expect(CactiPostOnlyReplay\csrf_timeout_redirect_url())->toBe('/cacti/host.php');
	});

	test('a CSRF timeout of a GET keeps the whole URL', function () {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI']    = '/cacti/host.php?action=edit&id=3';

		expect(CactiPostOnlyReplay\csrf_timeout_redirect_url())->toBe('/cacti/host.php?action=edit&id=3');
	});

	test('a failed CSRF check of a POST redirects without the POST-only action', function () {
		$root    = dirname(__DIR__, 4);
		$process = proc_open([PHP_BINARY, $root . '/tests/Fixtures/Core/CsrfTimeoutRedirectProbe.php', '/cacti/host.php?action=query_reload&id=3&host_id=9'],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);

		expect(is_resource($process))->toBeTrue();

		$stdout = stream_get_contents($pipes[1]);
		$stderr = stream_get_contents($pipes[2]);

		fclose($pipes[1]);
		fclose($pipes[2]);

		expect(proc_close($process))->toBe(0)
			->and($stdout)->toBe('')
			->and($stderr)->toContain('csrf_error_callback(): Timeout, redirecting to /cacti/host.php?id=3&host_id=9')
			->not->toContain('csrf_check() returned');
	});
}
