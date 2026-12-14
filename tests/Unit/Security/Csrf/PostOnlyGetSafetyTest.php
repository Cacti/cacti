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
	function validate_redirect_url($url = '', $default = 'index.php') {
		return $url === '' ? $default : $url;
	}

	function cacti_sizeof($value) {
		return is_array($value) ? count($value) : 0;
	}
}

namespace {
	require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

	if (!function_exists('CactiPostOnlyReplay\\csrf_timeout_redirect_url')) {
		cacti_fixture_source_function(dirname(__DIR__, 4) . '/include/csrf.php', 'csrf_timeout_redirect_url', 'CactiPostOnlyReplay');
	}

	/**
	 * Top-level page scripts, relative to the repository root.
	 *
	 * @return array<int, string>
	 */
	function post_only_page_scripts() {
		$root = dirname(__DIR__, 4);

		return array_map('basename', glob($root . '/*.php'));
	}

	/**
	 * The actions each page script refuses without POST: a top-level case that
	 * guards itself or calls a function that guards its whole body.
	 *
	 * @return array<string, array<int, string>> Script name to action names.
	 */
	function post_only_actions() {
		static $map = null;

		if ($map !== null) {
			return $map;
		}

		$root  = dirname(__DIR__, 4);
		$guard = '/csrf_require_post\(\)|REQUEST_METHOD\'\][^\n]*!==\s*\'POST\'/';
		$map   = array();

		foreach (post_only_page_scripts() as $script) {
			$src = str_replace("\t", '    ', file_get_contents($root . '/' . $script));

			$guarded = array();

			if (preg_match_all('/^function\s+(\w+)\s*\([^\n]*\n(.*?)^\}/ms', $src, $functions, PREG_SET_ORDER)) {
				foreach ($functions as $function) {
					if (preg_match('/^ {4}(?:csrf_require_post\(\)|if \(.*REQUEST_METHOD)/m', $function[2])) {
						$guarded[] = $function[1];
					}
				}
			}

			$lines = explode("\n", $src);
			$count = count($lines);

			/* dispatchers are written both indented inside switch and flush with it */
			for ($i = 0; $i < $count; $i++) {
				if (!preg_match("/^( {4}|)case\s+'([\w-]+)'\s*:/", $lines[$i], $match)) {
					continue;
				}

				$indent = $match[1];
				$labels = array($match[2]);
				$label  = '/^' . $indent . "case\s+'([\w-]+)'\s*:/";
				$end    = '/^(' . $indent . '(case\s|default\s*:)|\})/';

				while ($i + 1 < $count && preg_match($label, $lines[$i + 1], $match)) {
					$labels[] = $match[1];
					$i++;
				}

				$block = '';

				for ($j = $i + 1; $j < $count && !preg_match($end, $lines[$j]); $j++) {
					$block .= $lines[$j] . "\n";
				}

				$post_only = preg_match($guard, $block) === 1;

				foreach ($guarded as $function) {
					if (preg_match('/\b' . preg_quote($function, '/') . '\s*\(/', $block)) {
						$post_only = true;
					}
				}

				if ($post_only) {
					foreach ($labels as $label) {
						$map[$script][] = $label;
					}
				}
			}
		}

		$global = file_get_contents($root . '/include/global.php');
		$start  = strpos($global, '$bad_actions = array(');

		preg_match_all("/'([^']+)'/", substr($global, $start, strpos($global, ');', $start) - $start), $bad);

		$map['*'] = $bad[1];

		return $map;
	}

	function post_only_action_is_refused($script, $action) {
		$map = post_only_actions();

		return in_array($action, $map['*'], true) || in_array($action, $map[$script] ?? array(), true);
	}

	/**
	 * Non-test PHP sources, relative to the repository root.
	 *
	 * @return array<int, string>
	 */
	function post_only_source_files() {
		$root  = dirname(__DIR__, 4);
		$files = array();
		$it    = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

		foreach ($it as $file) {
			$path = substr($file->getPathname(), strlen($root) + 1);

			if (substr($path, -4) === '.php' && !preg_match('#^(tests|include/vendor|plugins|cache|log)/#', $path)) {
				$files[] = $path;
			}
		}

		sort($files);

		return $files;
	}

	/**
	 * The GET requests a source makes to a POST-only action: links, explicit GET
	 * loaders, including calls whose URL is on a later line, and page loads. A
	 * placeholder href='#' or a data-url read by a POST handler is not a GET, but a
	 * GET loader in the same anchor's handler still is.
	 *
	 * @return array<int, string> "line script?action=name" for each offence.
	 */
	function post_only_get_offences($src) {
		$regions  = array();
		$offences = array();

		if (preg_match_all('/(?<![\w.$])(?:loadPage|loadPageNoHeader|loadTopTab|loadUrl|\$\.get|\$\.getJSON)\s*\(/', $src, $calls, PREG_OFFSET_CAPTURE)) {
			foreach ($calls[0] as $call) {
				$start = $call[1];
				$depth = 0;
				$end   = min(strlen($src), $start + 4000);

				for ($k = $start + strlen($call[0]) - 1; $k < $end; $k++) {
					if ($src[$k] === '(') {
						$depth++;
					} elseif ($src[$k] === ')' && --$depth === 0) {
						$end = $k + 1;

						break;
					}
				}

				$regions[] = array($start, substr($src, $start, $end - $start));
			}
		}

		if (preg_match_all('/(?:document|window)\.location(?:\.href)?\s*=(?!=)[^;\n]*/', $src, $loads, PREG_OFFSET_CAPTURE)) {
			foreach ($loads[0] as $load) {
				$regions[] = array($load[1], $load[0]);
			}
		}

		if (preg_match_all('/href=(?!\\\\?[\'"]#\\\\?[\'"])[^\n]*/', $src, $links, PREG_OFFSET_CAPTURE)) {
			foreach ($links[0] as $link) {
				$value = preg_split('/\s[\w-]+=\\\\?[\'"]/', $link[0], 2)[0];

				$regions[] = array($link[1], $value);
			}
		}

		foreach ($regions as $region) {
			if (preg_match_all('/([\w]+\.php)\?[^\'"\s]*?\baction=([\w-]+)/', $region[1], $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
				foreach ($matches as $match) {
					if (post_only_action_is_refused($match[1][0], $match[2][0])) {
						$line = substr_count($src, "\n", 0, $region[0] + $match[0][1]) + 1;

						$offences[$line . ' ' . $match[1][0] . '?action=' . $match[2][0]] = true;
					}
				}
			}
		}

		return array_keys($offences);
	}

	test('the POST-only map is read from the guards', function () {
		$map = post_only_actions();

		expect($map['host.php'] ?? array())->toContain('reindex', 'query_reload', 'save')
			->and($map['tree.php'] ?? array())->toContain('lock')
			->and($map['graph_view.php'] ?? array())->toContain('ajax_reports')
			->and($map['host.php'])->not->toContain('edit')
			->and($map['*'])->toContain('save', 'item_remove');
	});

	test('no redirect sends the browser to a POST-only action by GET', function () {
		$root     = dirname(__DIR__, 4);
		$offences = array();

		foreach (post_only_source_files() as $file) {
			foreach (explode("\n", file_get_contents($root . '/' . $file)) as $number => $line) {
				if (preg_match('/header\s*\(\s*[\'"]Location:\s*(?:[\w\/]*\/)?([\w]+\.php)\?[^\'"]*?\baction=([\w-]+)/', $line, $match)
					&& post_only_action_is_refused($match[1], $match[2])) {
					$offences[] = $file . ':' . ($number + 1) . ' ' . $match[1] . '?action=' . $match[2];
				}
			}
		}

		expect($offences)->toBe(array());
	});

	test('no link or page load requests a POST-only action by GET', function () {
		$root     = dirname(__DIR__, 4);
		$offences = array();

		foreach (post_only_source_files() as $file) {
			foreach (post_only_get_offences(file_get_contents($root . '/' . $file)) as $offence) {
				$offences[] = $file . ':' . $offence;
			}
		}

		expect($offences)->toBe(array());
	});

	test('the GET scanner sees loaders behind a placeholder href and on later lines', function () {
		expect(post_only_get_offences("<a href='#' onclick=\"loadPage('host.php?action=reindex&host_id=1')\">"))
			->toBe(array('1 host.php?action=reindex'))
			->and(post_only_get_offences("loadPageNoHeader(\n\turlPath + 'host.php?action=query_reload&host_id=1'\n);"))
			->toBe(array('2 host.php?action=query_reload'))
			->and(post_only_get_offences("<a href='host.php?action=reindex&host_id=1'>"))
			->toBe(array('1 host.php?action=reindex'))
			->and(post_only_get_offences("<a class='cactiPostAction' href='#' data-url='host.php?action=reindex&host_id=1'>"))
			->toBe(array())
			->and(post_only_get_offences("<a href='host.php?action=edit&id=1' data-url='host.php?action=reindex&host_id=1'>"))
			->toBe(array());
	});

	test('a CSRF timeout replays a POST without its action', function () {
		$_SERVER['REQUEST_METHOD'] = 'POST';

		$_SERVER['REQUEST_URI'] = '/cacti/host.php?action=query_reload&id=3&host_id=9';
		expect(CactiPostOnlyReplay\csrf_timeout_redirect_url())->toBe('/cacti/host.php?id=3&host_id=9');

		$_SERVER['REQUEST_URI'] = '/cacti/tree.php?action=lock';
		expect(CactiPostOnlyReplay\csrf_timeout_redirect_url())->toBe('/cacti/tree.php');

		$_SERVER['REQUEST_URI'] = '/cacti/graphs.php?header=false&%61ction=save&rows=5';
		expect(CactiPostOnlyReplay\csrf_timeout_redirect_url())->toBe('/cacti/graphs.php?header=false&rows=5');

		$_SERVER['REQUEST_URI'] = '/cacti/host.php';
		expect(CactiPostOnlyReplay\csrf_timeout_redirect_url())->toBe('/cacti/host.php');
	});

	test('a CSRF timeout of a GET keeps the whole URL', function () {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI']    = '/cacti/host.php?action=edit&id=3';

		expect(CactiPostOnlyReplay\csrf_timeout_redirect_url())->toBe('/cacti/host.php?action=edit&id=3');
	});
}
